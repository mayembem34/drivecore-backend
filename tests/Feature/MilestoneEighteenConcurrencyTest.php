<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\MaintenanceSchedule;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MilestoneEighteenConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_competing_pm_generation_waits_and_creates_only_one_work_order(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL row locks and independent committed connections.');
        }
        $this->seed(RolePermissionSeeder::class);
        $company = Company::factory()->create(['vat_rate_pct' => 0]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create();
        $actor->assignRole('maintenance-planner');
        $actor->companies()->attach($company->id);
        $vehicle = Vehicle::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $schedule = MaintenanceSchedule::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'vehicle_id' => $vehicle->id, 'service_name' => '50h preventive service', 'interval_hours' => 50]);
        $script = tempnam(sys_get_temp_dir(), 'drivecore-m18-worker-');
        $tag = 'drivecore_m18_'.bin2hex(random_bytes(6));
        file_put_contents($script, <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\DB::select("SELECT set_config('application_name', ?, false)", [$argv[5]]);
$actor = App\Models\User::findOrFail((int) $argv[2]);
$controller = new App\Http\Controllers\Api\V1\MaintenanceWorkOrderController;
Illuminate\Support\Facades\Auth::guard('web')->setUser($actor);
$request = Illuminate\Http\Request::create('/', 'POST', []);
$request->setUserResolver(fn () => $actor);
if ($argv[4] === 'hold') {
    Illuminate\Support\Facades\DB::beginTransaction();
    $controller($request, (int) $argv[3]);
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    fgets(STDIN);
    Illuminate\Support\Facades\DB::commit();
} else {
    try {
        $controller($request, (int) $argv[3]);
        echo "UNEXPECTED_SUCCESS\n";
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
        echo $exception->getStatusCode() === 409 ? "REVALIDATED\n" : "WRONG_VALIDATION\n";
    }
}
WORKER);
        $config = config('database.connections.pgsql');
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => (string) $config['host'], 'DB_PORT' => (string) $config['port'], 'DB_DATABASE' => $config['database'], 'DB_USERNAME' => $config['username'], 'DB_PASSWORD' => $config['password'], 'CACHE_STORE' => 'array'];
        $input = new InputStream;
        $first = new Process([PHP_BINARY, $script, base_path(), (string) $actor->id, (string) $schedule->id, 'hold', $tag.'_a'], base_path(), $env, $input, 15);
        $second = new Process([PHP_BINARY, $script, base_path(), (string) $actor->id, (string) $schedule->id, 'compete', $tag.'_b'], base_path(), $env, null, 15);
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
            $this->assertTrue($blocked, 'The competing generation must wait for the asset lock. '.$second->getErrorOutput());
            $input->write("release\n");
            $input->close();
            $this->assertSame(0, $first->wait(), $first->getErrorOutput());
            $this->assertSame(0, $second->wait(), $second->getErrorOutput());
            $this->assertStringContainsString('REVALIDATED', $second->getOutput());
            $this->assertDatabaseCount('work_orders', 1);
            $this->assertSame($schedule->id, WorkOrder::sole()->schedule_id);
        } finally {
            $input->close();
            $first->stop();
            $second->stop();
            unlink($script);
        }
    }
}
