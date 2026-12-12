<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Rental;
use App\Models\RentalSettlement;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MilestoneNineteenConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_competing_settlement_finalizations_post_only_one_invoice_and_balanced_journal(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL row locks and independent committed connections.');
        }
        $this->seed(RolePermissionSeeder::class);
        $company = Company::factory()->create(['vat_rate_pct' => 0]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create();
        $actor->assignRole('finance-manager');
        $actor->companies()->attach($company->id);
        $vehicle = Vehicle::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $customer = Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $reservation = Reservation::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'vehicle_id' => $vehicle->id, 'created_by' => $actor->id, 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay(), 'status' => 'completed']);
        $rental = Rental::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'reservation_id' => $reservation->id, 'vehicle_id' => $vehicle->id, 'status' => 'returned', 'deposit_status' => 'held', 'security_deposit_minor' => 10000]);
        $settlement = RentalSettlement::factory()->forRental($rental)->create(['status' => 'approved', 'damage_repair_estimate_minor' => 15000, 'security_deposit_minor' => 10000, 'total_deductions_minor' => 15000, 'balance_due_minor' => 5000]);
        $approval = ApprovalRequest::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'type' => 'refund_writeoff', 'entity_type' => 'rental_settlement', 'entity_id' => $settlement->id, 'title' => 'Approved settlement fixture', 'requester_id' => $actor->id, 'requested_value' => '15000', 'approved_value' => '15000', 'status' => 'approved', 'reason' => 'Independent worker race']);
        DB::table('approval_request_steps')->where('approval_request_id', $approval->id)->update(['status' => 'approved']);
        $settlement->update(['approval_request_id' => $approval->id]);
        $script = tempnam(sys_get_temp_dir(), 'drivecore-m19-worker-');
        $tag = 'drivecore_m19_'.bin2hex(random_bytes(6));
        file_put_contents($script, <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\DB::select("SELECT set_config('application_name', ?, false)", [$argv[5]]);
$actor = App\Models\User::findOrFail((int) $argv[2]);
$controller = new App\Http\Controllers\Api\V1\RentalSettlementController;
Illuminate\Support\Facades\Auth::guard('web')->setUser($actor);
$request = Illuminate\Http\Request::create('/', 'POST', []);
$request->setUserResolver(fn () => $actor);
if ($argv[4] === 'hold') {
    Illuminate\Support\Facades\DB::beginTransaction();
    $controller->finalize($request, (int) $argv[3], new App\Actions\PostJournal);
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    fgets(STDIN);
    Illuminate\Support\Facades\DB::commit();
} else {
    try {
        $controller->finalize($request, (int) $argv[3], new App\Actions\PostJournal);
        echo "UNEXPECTED_SUCCESS\n";
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
        echo $exception->getStatusCode() === 422 ? "REVALIDATED\n" : "WRONG_VALIDATION\n";
    }
}
WORKER);
        $config = config('database.connections.pgsql');
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => (string) $config['host'], 'DB_PORT' => (string) $config['port'], 'DB_DATABASE' => $config['database'], 'DB_USERNAME' => $config['username'], 'DB_PASSWORD' => $config['password'], 'CACHE_STORE' => 'array'];
        $input = new InputStream;
        $first = new Process([PHP_BINARY, $script, base_path(), (string) $actor->id, (string) $rental->id, 'hold', $tag.'_a'], base_path(), $env, $input, 15);
        $second = new Process([PHP_BINARY, $script, base_path(), (string) $actor->id, (string) $rental->id, 'compete', $tag.'_b'], base_path(), $env, null, 15);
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
            $this->assertTrue($blocked, 'The competing finalization must wait for the rental lock. '.$second->getErrorOutput());
            $input->write("release\n");
            $input->close();
            $this->assertSame(0, $first->wait(), $first->getErrorOutput());
            $this->assertSame(0, $second->wait(), $second->getErrorOutput());
            $this->assertStringContainsString('REVALIDATED', $second->getOutput());
            $this->assertDatabaseCount('invoices', 1);
            $this->assertDatabaseCount('journal_entries', 1);
            $this->assertSame('issued', Invoice::sole()->status);
            $this->assertSame(5000, Invoice::sole()->total_minor);
            $this->assertSame('finalized', $settlement->fresh()->status);
            $this->assertSame(15000, (int) JournalEntry::sole()->lines->sum('debit_minor'));
            $this->assertSame(15000, (int) JournalEntry::sole()->lines->sum('credit_minor'));
        } finally {
            $input->close();
            $first->stop();
            $second->stop();
            unlink($script);
        }
    }
}
