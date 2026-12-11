<?php

namespace Tests\Smoke;

use App\Models\Admin;
use App\Models\Deposit;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Support\DepositCheckout;
use App\Support\PointsDemo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DepositApprovalConcurrencyTest extends TestCase
{
    public function test_mysql_serializes_approvals_and_revalidates_after_waiting_for_a_lock(): void
    {
        $this->assertTrue(app()->environment('testing'));
        PointsDemo::verifyDatabase();
        $suffix = Str::lower(Str::random(12));
        $proof = "deposit-proofs/test-$suffix.png";
        [$member, $method, $admins, $deposit, $expiring] = $this->fixtures($suffix, $proof);

        try {
            $png = UploadedFile::fake()->image('proof.png')->getContent();
            $this->assertTrue(Storage::disk('local')->put($proof, $png));

            $results = $this->race($deposit, $admins);
            $this->assertEqualsCanonicalizing(['approved', 'blocked:409'], $results);
            $this->assertSame('completed', $deposit->refresh()->status);
            $this->assertSame('0.30', $member->refresh()->getRawOriginal('balance'));

            $this->assertSame(['blocked:409'], $this->race($expiring, [$admins[0]], function () use ($expiring) {
                $expiring->update(['expires_at' => now()->subSecond()->timestamp]);
            }));
            $this->assertSame('pending', $expiring->refresh()->status);
            $this->assertSame('0.30', $member->refresh()->getRawOriginal('balance'));
            $this->assertSame(['deposit:'.$deposit->id], $member->transactions()->pluck('reference')->all());
        } finally {
            Storage::disk('local')->delete($proof);
            DB::transaction(function () use ($member, $method, $admins, $deposit, $expiring) {
                DB::table('notification_messages')->where('user_id', $member->id)->delete();
                DB::table('transactions')->where('user_id', $member->id)->delete();
                DB::table('deposits')->whereIn('id', [$deposit->id, $expiring->id])->delete();
                $member->delete();
                $method->delete();
                Admin::whereKey($admins)->delete();
            });
        }
    }

    private function fixtures(string $suffix, string $proof): array
    {
        return DB::transaction(function () use ($suffix, $proof) {
            $user = User::create([
                'first_name' => 'Dummy', 'last_name' => 'Approval', 'username' => "approval_$suffix",
                'email' => "approval-$suffix@example.test", 'password' => Str::random(32), 'balance' => '0.10',
            ]);
            $method = PaymentMethod::create([
                'name' => 'Dummy approval', 'logo' => 'dummy.png', 'type' => 'crypto', 'class' => 'manual',
                'pay' => 'manual', 'status' => 'enabled', 'payment_information' => '{}',
            ]);
            $admins = [];
            foreach (['a', 'b'] as $label) {
                $admins[] = Admin::create([
                    'name' => 'Dummy Approver', 'username' => "approval_{$label}_$suffix",
                    'email' => "approval-{$label}-$suffix@example.test", 'password' => Str::random(32),
                ])->id;
            }

            $deposits = [];
            foreach (['posting', 'expiring'] as $label) {
                $deposits[] = Deposit::create([
                    'user_id' => $user->id, 'payment_method_id' => $method->id, 'amount' => '0.20',
                    'converted_amount' => '0.20', 'fee_percent' => 0, 'fee_amount' => '0', 'total_amount' => '0.20',
                    'exchange_rate' => '1', 'transaction_reference' => "$label-$suffix", 'currency' => 'USD',
                    'transaction_hash' => "hash-$label-$suffix", 'payment_proof' => $proof,
                    'expires_at' => now()->addHour()->timestamp, 'structured_data' => json_encode([
                        'base_currency' => 'USD', 'currency' => 'USD', 'method_version' => DepositCheckout::methodVersion($method),
                    ]), 'status' => 'pending',
                ]);
            }

            return [$user, $method, $admins, ...$deposits];
        });
    }

    private function race(Deposit $deposit, array $admins, ?\Closure $beforeUnlock = null): array
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (!$app->environment('testing')) {
                exit(2);
            }
            App\Support\PointsDemo::verifyDatabase();
            $admin = App\Models\Admin::findOrFail($argv[2]);
            echo "ready\n";
            try {
                app(App\Services\DepositApproval::class)->update((int) $argv[1], 'completed', $admin);
                echo "approved\n";
            } catch (Symfony\Component\HttpKernel\Exception\HttpException $error) {
                echo 'blocked:'.$error->getStatusCode()."\n";
            }
            PHP;

        $workers = [];
        try {
            DB::beginTransaction();
            try {
                Deposit::query()->lockForUpdate()->findOrFail($deposit->id);
                foreach ($admins as $admin) {
                    $worker = new Process([PHP_BINARY, '-r', $code, '--', (string) $deposit->id, (string) $admin], base_path(), timeout: 15);
                    $worker->start();
                    $workers[] = $worker;
                }

                $deadline = microtime(true) + 8;
                foreach ($workers as $worker) {
                    while (!str_contains($worker->getOutput(), "ready\n") && $worker->isRunning() && microtime(true) < $deadline) {
                        usleep(10_000);
                    }
                    $this->assertStringContainsString("ready\n", $worker->getOutput(), $worker->getErrorOutput());
                    $this->assertTrue($worker->isRunning());
                }

                $beforeUnlock?->__invoke();
                DB::commit();
            } catch (\Throwable $error) {
                DB::rollBack();
                throw $error;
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
