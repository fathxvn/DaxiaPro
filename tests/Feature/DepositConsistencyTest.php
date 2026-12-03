<?php

namespace Tests\Feature;

use App\Console\Commands\UpdateExpiredDepositDeposit;
use App\Http\Controllers\Admin\DepositController;
use App\Http\Controllers\Admin\TransactionController;
use App\Models\Deposit;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * F2 characterization of existing writes. When completion becomes atomic,
 * replace the observed failure outcomes with the intended invariants.
 */
class DepositConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        updateSetting('decimal_places', 2);
        updateSetting('currency', 'USD');
        updateSetting('email_notification', ['notifications' => [
            'deposit' => ['status' => 'disabled'],
            'transaction' => ['status' => 'disabled'],
        ]]);
        $this->app->forgetInstance('website_settings');
    }

    public function test_transaction_insert_failure_leaves_completed_deposit_and_credited_balance(): void
    {
        $deposit = $this->fixture();
        DB::unprepared("CREATE TEMP TRIGGER fail_fixture_posting BEFORE INSERT ON transactions
            BEGIN SELECT RAISE(ABORT, 'fixture ledger write failure'); END");

        try {
            $this->approve($deposit);
            $this->fail('Expected simulated posting failure.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('fixture ledger write failure', $exception->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER fail_fixture_posting');
        }

        $this->assertSame('completed', $deposit->refresh()->status);
        $this->assertEquals(15, $deposit->user->balance);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame(400, $this->approve($deposit));
    }

    public function test_interleaved_admin_approvals_can_both_post_from_the_same_pending_state(): void
    {
        $deposit = $this->fixture();
        $overlapRan = false;
        $nestedResult = null;

        Deposit::updating(function (Deposit $current) use ($deposit, &$overlapRan, &$nestedResult): void {
            if (!$overlapRan && $current->id === $deposit->id) {
                $overlapRan = true;
                $nestedResult = $this->approve($deposit);
            }
        });

        $this->assertSame(200, $this->approve($deposit));
        $this->assertSame(200, $nestedResult);
        $this->assertEquals(25, $deposit->refresh()->user->balance);
        $this->assertDatabaseCount('transactions', 2);
    }

    public function test_expiry_can_overwrite_an_interleaved_completion(): void
    {
        $deposit = $this->fixture();
        $deposit->update(['expires_at' => now()->subMinute()->timestamp]);
        $approval = null;
        Deposit::updating(function (Deposit $current) use ($deposit, &$approval): void {
            if ($current->id === $deposit->id && $current->status === 'failed') {
                $approval = $this->approve($deposit);
            }
        });

        $this->assertSame(0, app(UpdateExpiredDepositDeposit::class)->handle());

        $this->assertSame(200, $approval);
        $this->assertSame('failed', $deposit->refresh()->status);
        $this->assertEquals(15, $deposit->user->balance);
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_gateway_retries_are_ignored_after_a_dummy_completion_has_been_saved(): void
    {
        $deposit = $this->fixture();
        $callback = $this->dummyCallback($deposit);
        $callback();
        $callback();

        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame('completed', $deposit->refresh()->status);
        $this->assertEquals(15, $deposit->user->balance);
        Http::assertSentCount(1);
    }

    public function test_interleaved_delivery_of_one_gateway_event_can_post_twice(): void
    {
        $deposit = $this->fixture();
        $callback = $this->dummyCallback($deposit);
        $overlapRan = false;

        Deposit::updating(function (Deposit $current) use ($deposit, $callback, &$overlapRan): void {
            if (!$overlapRan && $current->id === $deposit->id) {
                $overlapRan = true;
                $callback();
            }
        });

        $callback();

        $this->assertTrue($overlapRan);
        $this->assertDatabaseCount('transactions', 2);
        $this->assertEquals(25, $deposit->refresh()->user->balance);
        Http::assertSentCount(2);
    }

    public function test_deleting_legacy_history_can_leave_a_balance_without_its_posting(): void
    {
        $deposit = $this->fixture();
        $this->assertSame(200, $this->approve($deposit));
        $transaction = Transaction::sole();

        app(DepositController::class)->delete($deposit->id);
        app(TransactionController::class)->delete($transaction->id);

        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertEquals(15, $deposit->user()->firstOrFail()->balance);
    }

    private function dummyCallback(Deposit $deposit): \Closure
    {
        config(['app.offline_development' => false]);
        $secret = 'dummy-only-callback-fixture';
        config(['site.nowpayment_secret_key' => encrypt($secret)]);
        Http::fake(['*' => Http::response(['payin_hash' => 'dummy-payment-hash'])]);
        $payload = ['order_id' => $deposit->transaction_reference, 'payment_id' => 'fixture-payment',
            'payment_status' => 'finished'];
        $signature = hash_hmac('sha512', json_encode($payload, JSON_UNESCAPED_SLASHES), $secret);
        $url = route('api.v1.webhooks.nowpayments.deposit', $deposit->transaction_reference);

        return fn () => $this->postJson($url, $payload, ['x-nowpayments-sig' => $signature])->assertOk();
    }

    private function approve(Deposit $deposit): int
    {
        $request = Request::create('/fixture-approval', 'POST', ['status' => 'completed']);

        return app(DepositController::class)->update($request, $deposit->id)->getStatusCode();
    }

    private function fixture(): Deposit
    {
        $member = User::create([
            'first_name' => 'Dummy', 'last_name' => 'Member', 'username' => 'posting_fixture',
            'email' => 'posting@example.test', 'password' => 'dummy-password', 'balance' => 5,
        ]);
        $method = PaymentMethod::create([
            'name' => 'Dummy method', 'logo' => 'dummy.png', 'type' => 'crypto',
            'class' => 'manual', 'pay' => 'manual', 'payment_information' => '{}', 'status' => 'disabled',
        ]);

        return Deposit::create([
            'user_id' => $member->id, 'payment_method_id' => $method->id, 'amount' => 10,
            'converted_amount' => 10, 'fee_percent' => 0, 'fee_amount' => 0, 'total_amount' => 10,
            'exchange_rate' => 1, 'transaction_reference' => 'dummy-posting', 'currency' => 'USD',
            'expires_at' => now()->addHour()->timestamp, 'structured_data' => '{}', 'status' => 'pending',
        ]);
    }
}
