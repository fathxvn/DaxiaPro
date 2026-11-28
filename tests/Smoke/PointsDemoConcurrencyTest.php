<?php

namespace Tests\Smoke;

use App\Models\Admin;
use App\Models\User;
use App\Services\PointsDemoLedger;
use App\Support\PointsDemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PointsDemoConcurrencyTest extends TestCase
{
    public function test_concurrent_debits_and_retries_serialize_on_mysql(): void
    {
        $this->assertTrue(app()->environment('testing'));
        PointsDemo::verifyDatabase();
        config(['dxp.demo_enabled' => true]);
        [$userId, $accountId, $operators] = $this->fixtures();

        try {
            app(PointsDemoLedger::class)->adjust($operators[0], $accountId, (string) Str::uuid(), 10, 'scenario');
            $debits = $this->race($accountId, [
                [$operators[0], (string) Str::uuid(), -7],
                [$operators[1], (string) Str::uuid(), -7],
            ]);
            $this->assertEqualsCanonicalizing(['applied', 'rejected'], $debits);
            $this->assertDatabaseHas('dxp_demo_accounts', ['id' => $accountId, 'balance' => 3]);

            $duplicate = [$operators[0], (string) Str::uuid(), 3];
            $this->assertSame(['applied', 'applied'], $this->race($accountId, [$duplicate, $duplicate]));
            $this->assertDatabaseHas('dxp_demo_accounts', ['id' => $accountId, 'balance' => 6]);

            $entries = DB::table('dxp_demo_entries')->where('account_id', $accountId)->orderBy('id')->get();
            $this->assertSame([10, -7, 3], $entries->pluck('delta')->all());
            $this->assertSame([10, 3, 6], $entries->pluck('balance_after')->all());
            $this->assertSame(6, $entries->sum('delta'));
        } finally {
            DB::transaction(function () use ($userId, $accountId, $operators) {
                DB::table('dxp_demo_entries')->where('account_id', $accountId)->delete();
                DB::table('dxp_demo_accounts')->where('id', $accountId)->delete();
                DB::table('dxp_demo_operators')->whereIn('admin_id', $operators)->delete();
                DB::table('admins')->whereIn('id', $operators)->delete();
                DB::table('users')->where('id', $userId)->delete();
            });
        }
    }

    private function fixtures(): array
    {
        return DB::transaction(function () {
            $suffix = Str::lower(Str::random(12));
            $member = PointsDemo::MEMBER_PREFIX.$suffix;
            $user = User::create([
                'first_name' => 'Dummy', 'last_name' => 'Concurrency', 'username' => $member,
                'email' => $member.'@'.PointsDemo::DOMAIN, 'password' => Str::random(32),
            ]);
            $accountId = DB::table('dxp_demo_accounts')->insertGetId(['user_id' => $user->id]);
            $operators = [];
            foreach (['a', 'b'] as $label) {
                $username = PointsDemo::OPERATOR_PREFIX.$label.'_'.$suffix;
                $admin = Admin::create([
                    'name' => 'Dummy Operator', 'username' => $username,
                    'email' => $username.'@'.PointsDemo::DOMAIN, 'password' => Str::random(32),
                ]);
                DB::table('dxp_demo_operators')->insert(['admin_id' => $admin->id]);
                $operators[] = $admin->id;
            }

            return [$user->id, $accountId, $operators];
        });
    }

    private function race(int $accountId, array $requests): array
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (!$app->environment('testing')) {
                exit(2);
            }
            App\Support\PointsDemo::verifyDatabase();
            config(['dxp.demo_enabled' => true]);
            echo "ready\n";
            try {
                app(App\Services\PointsDemoLedger::class)->adjust((int) $argv[1], (int) $argv[2], $argv[3], (int) $argv[4], 'scenario');
                echo "applied\n";
            } catch (Illuminate\Validation\ValidationException) {
                echo "rejected\n";
            }
            PHP;

        $workers = [];
        try {
            DB::beginTransaction();
            try {
                DB::table('dxp_demo_accounts')->where('id', $accountId)->lockForUpdate()->first();
                foreach ($requests as [$operator, $request, $delta]) {
                    $worker = new Process(
                        [PHP_BINARY, '-r', $code, '--', (string) $operator, (string) $accountId, $request, (string) $delta],
                        base_path(),
                        timeout: 12,
                    );
                    $workers[] = $worker;
                    $worker->start();
                }
                $deadline = microtime(true) + 8;
                foreach ($workers as $worker) {
                    // Read accumulated output so an early ready message cannot be missed.
                    while (!str_contains($worker->getOutput(), "ready\n") && $worker->isRunning() && microtime(true) < $deadline) {
                        usleep(10_000);
                    }
                    $this->assertStringContainsString("ready\n", $worker->getOutput(), $worker->getErrorOutput());
                    $this->assertTrue($worker->isRunning());
                }
            } finally {
                DB::rollBack();
            }

            return array_map(function (Process $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());

                return trim(str_replace("ready\n", '', $worker->getOutput()));
            }, $workers);
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(0.5);
            }
        }
    }
}
