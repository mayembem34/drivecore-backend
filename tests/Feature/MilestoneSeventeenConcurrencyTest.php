<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MilestoneSeventeenConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_competing_bookings_serialize_customer_exposure_across_different_vehicles(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL row locks and independent committed connections.');
        }
        $this->seed(RolePermissionSeeder::class);
        $company = Company::factory()->create(['vat_rate_pct' => 0]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create();
        $actor->assignRole('operations-manager');
        $actor->companies()->attach($company->id);
        $customer = Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'credit_limit_minor' => 150, 'payment_terms_days' => 30]);
        $vehicles = Vehicle::factory()->count(2)->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'daily_rate_minor' => 100]);
        $script = tempnam(sys_get_temp_dir(), 'drivecore-m17-worker-');
        $tag = 'drivecore_m17_'.bin2hex(random_bytes(6));
        file_put_contents($script, <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\DB::select("SELECT set_config('application_name', ?, false)", [$argv[5]]);
$actor = App\Models\User::findOrFail((int) $argv[2]);
$data = json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR);
if ($argv[4] === 'hold') {
    Illuminate\Support\Facades\DB::beginTransaction();
    (new App\Actions\AllocateReservation)->handle($actor, $data);
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    fgets(STDIN);
    Illuminate\Support\Facades\DB::commit();
} else {
    try {
        (new App\Actions\AllocateReservation)->handle($actor, $data);
        echo "UNEXPECTED_SUCCESS\n";
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
        echo $exception->getStatusCode() === 409 ? "REVALIDATED\n" : "WRONG_VALIDATION\n";
    }
}
WORKER);
        $config = config('database.connections.pgsql');
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => (string) $config['host'], 'DB_PORT' => (string) $config['port'], 'DB_DATABASE' => $config['database'], 'DB_USERNAME' => $config['username'], 'DB_PASSWORD' => $config['password'], 'CACHE_STORE' => 'array'];
        $start = now()->addHour();
        $data = ['company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'vehicle_id' => $vehicles[0]->id, 'starts_at' => $start->toISOString(), 'ends_at' => $start->copy()->addDay()->toISOString()];
        $input = new InputStream;
        $first = new Process([PHP_BINARY, $script, base_path(), (string) $actor->id, json_encode($data), 'hold', $tag.'_a'], base_path(), $env, $input, 15);
        $data['vehicle_id'] = $vehicles[1]->id;
        $second = new Process([PHP_BINARY, $script, base_path(), (string) $actor->id, json_encode($data), 'compete', $tag.'_b'], base_path(), $env, null, 15);
        try {
            $first->start();
            $this->assertTrue($first->waitUntil(fn ($type, $output) => str_contains($output, 'READY')), $first->getErrorOutput());
            $second->start();
            $blocked = false;
            $deadline = microtime(true) + 5;
            do {
                $state = DB::selectOne('SELECT wait_event_type FROM pg_stat_activity WHERE application_name = ?', [$tag.'_b']);
                $blocked = $state?->wait_event_type === 'Lock';
                if (! $blocked) {
                    usleep(20000);
                }
            } while (! $blocked && $second->isRunning() && microtime(true) < $deadline);
            $this->assertTrue($blocked, 'The competing booking must wait for the customer exposure lock. '.$second->getErrorOutput());
            $input->write("release\n");
            $input->close();
            $this->assertSame(0, $first->wait(), $first->getErrorOutput());
            $this->assertSame(0, $second->wait(), $second->getErrorOutput());
            $this->assertStringContainsString('REVALIDATED', $second->getOutput());
            $this->assertSame(100, (int) Reservation::sum('reservation_value_minor'));
            $this->assertDatabaseCount('reservations', 1);
        } finally {
            $input->close();
            $first->stop();
            $second->stop();
            unlink($script);
        }
    }
}
