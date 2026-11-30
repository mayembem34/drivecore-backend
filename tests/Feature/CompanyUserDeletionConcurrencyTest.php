<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CompanyUserDeletionConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_competing_deletions_preserve_the_last_active_company_administrator(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL row locks and independent committed connections.');
        }
        $this->seed(RolePermissionSeeder::class);
        $company = Company::factory()->create();
        $actor = User::factory()->create(['is_platform_admin' => true]);
        $firstAdmin = User::factory()->create();
        $secondAdmin = User::factory()->create();
        foreach ([$firstAdmin, $secondAdmin] as $admin) {
            $admin->assignRole('company-admin');
            $admin->companies()->attach($company->id);
        }
        $script = tempnam(sys_get_temp_dir(), 'drivecore-user-delete-');
        $tag = 'drivecore_delete_'.bin2hex(random_bytes(6));
        file_put_contents($script, <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app=require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\DB::select("SELECT set_config('application_name', ?, false)",[$argv[6]]);
$actor=App\Models\User::findOrFail((int)$argv[2]);
$request=Illuminate\Http\Request::create('/api/v1/users/'.$argv[3], 'DELETE', ['company_id'=>(int)$argv[4]]);
$request->setUserResolver(fn()=>$actor);
$perform=fn()=>$app->make(App\Http\Controllers\Api\V1\UserController::class)->destroy($request,(int)$argv[3]);
if($argv[5]==='hold') {
 Illuminate\Support\Facades\DB::beginTransaction(); $perform(); fwrite(STDOUT,"READY\n"); fflush(STDOUT); fgets(STDIN); Illuminate\Support\Facades\DB::commit(); echo "COMMITTED\n";
} else {
 try { $perform(); echo "UNEXPECTED_SUCCESS\n"; }
 catch(Symfony\Component\HttpKernel\Exception\HttpException $e) { echo $e->getStatusCode()===409 ? "REVALIDATED\n" : "WRONG_STATUS\n"; }
}
WORKER);
        $config = config('database.connections.pgsql');
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => (string) $config['host'], 'DB_PORT' => (string) $config['port'], 'DB_DATABASE' => $config['database'], 'DB_USERNAME' => $config['username'], 'DB_PASSWORD' => $config['password'], 'CACHE_STORE' => 'array'];
        $input = new InputStream;
        $args = [PHP_BINARY, $script, base_path(), (string) $actor->id, (string) $firstAdmin->id, (string) $company->id];
        $first = new Process(array_merge($args, ['hold', $tag.'_a']), base_path(), $env, $input, 15);
        $second = new Process(array_merge([PHP_BINARY, $script, base_path(), (string) $actor->id, (string) $secondAdmin->id, (string) $company->id], ['compete', $tag.'_b']), base_path(), $env, null, 15);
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
            $this->assertTrue($blocked, 'Competing action must wait on the lock. '.$second->getErrorOutput());
            $input->write("release\n");
            $input->close();
            $this->assertSame(0, $first->wait(), $first->getErrorOutput());
            $this->assertSame(0, $second->wait(), $second->getErrorOutput());
            $this->assertStringContainsString('REVALIDATED', $second->getOutput());
            $this->assertSoftDeleted($firstAdmin);
            $this->assertNotSoftDeleted($secondAdmin);
            $this->assertSame(1, $company->users()->role(['company-admin', 'system-administrator'])->count());
        } finally {
            $input->close();
            $first->stop();
            $second->stop();
            unlink($script);
        }
    }
}
