<?php

namespace Tests\Feature;

use App\Console\Commands\UpdateExpiredDepositDeposit;
use App\Models\Admin;
use App\Models\Deposit;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use App\Services\DepositReconciliation;
use App\Support\DepositCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DepositConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        Http::fake([]);
        Storage::fake('local')->put('deposit-proofs/accounting.png', UploadedFile::fake()->image('proof.png')->getContent());
        foreach (['decimal_places' => 2, 'currency' => 'USD', 'login_otp' => 'enabled',
            'email_notification' => ['notifications' => [
                'deposit' => ['status' => 'disabled'],
                'transaction' => ['status' => 'disabled'],
            ]],
        ] as $key => $value) {
            updateSetting($key, $value);
        }
        $this->app->forgetInstance('website_settings');
    }

    public function test_reconciliation_classifies_completed_deposits_without_writing(): void
    {
        $matched = $this->fixture();
        $this->signInAdmin();
        $this->approve($matched)->assertOk();
        $matched->refresh();
        $posting = Transaction::sole();
        $fixtures = [];
        foreach (['missing', 'duplicated', 'legacy', 'mismatch', 'pending'] as $case) {
            $fixtures[$case] = $matched->replicate()->fill([
                'transaction_reference' => $case,
                'transaction_hash' => $case,
            ]);
            $fixtures[$case]->save();
        }
        $fixtures['legacy']->update(['structured_data' => '{}']);
        $fixtures['pending']->update(['status' => 'pending']);
        foreach (['duplicated', 'duplicated', 'mismatch'] as $case) {
            $copy = $posting->replicate()->fill(['reference' => $fixtures[$case]->postingReference()]);
            if ($case === 'mismatch') {
                $copy->amount = '10.21';
            }
            $copy->save();
        }

        $snapshot = fn () => array_map(
            fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(),
            ['users', 'transactions', 'deposits'],
        );
        $before = $snapshot();
        DB::enableQueryLog();
        try {
            $report = iterator_to_array(app(DepositReconciliation::class)->report());
            $this->assertNotEmpty(DB::getQueryLog());
            foreach (DB::getQueryLog() as $query) {
                $this->assertStringStartsWith('select ', strtolower($query['query']));
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame([
            $matched->id => 'matched',
            $fixtures['missing']->id => 'missing',
            $fixtures['duplicated']->id => 'duplicated',
            $fixtures['legacy']->id => 'insufficiently_documented',
            $fixtures['mismatch']->id => 'insufficiently_documented',
        ], $report);
        $this->assertSame($before, $snapshot());
        Http::assertNothingSent();
    }

    public function test_reconciliation_rejects_non_fixture_environment(): void
    {
        $this->app->instance('env', 'production');

        $this->expectException(\LogicException::class);
        iterator_to_array(app(DepositReconciliation::class)->report());
    }

    public function test_failed_posting_rolls_back_balance_status_and_history_then_retry_posts_once(): void
    {
        $deposit = $this->fixture();
        $this->signInAdmin();
        DB::unprepared("CREATE TEMP TRIGGER fail_fixture_posting BEFORE INSERT ON transactions
            BEGIN SELECT RAISE(ABORT, 'fixture ledger write failure'); END");

        try {
            $this->approve($deposit)->assertServerError();
            $this->assertPending($deposit);
        } finally {
            DB::unprepared('DROP TRIGGER fail_fixture_posting');
        }

        $this->approve($deposit)->assertOk();
        $this->approve($deposit)->assertConflict();
        $this->assertSame('completed', $deposit->refresh()->status);
        $this->assertSame('15.30', $deposit->user->getRawOriginal('balance'));
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseHas('transactions', [
            'reference' => 'deposit:'.$deposit->id, 'amount' => '10.20', 'new_balance' => '15.30',
        ]);
    }

    public function test_expiry_and_ambiguous_evidence_cannot_credit_or_reopen_deposits(): void
    {
        $deposit = $this->fixture();
        $this->signInAdmin();
        $snapshot = $deposit->structured_data;

        foreach ([
            ['structured_data' => '{}'],
            ['payment_proof' => 'deposit-proofs/missing.png'],
            ['total_amount' => '1'],
            ['transaction_hash' => null],
            ['auto_res_dump' => '{}'],
            ['expires_at' => now()->timestamp],
            ['status' => 'partial_payment'],
        ] as $invalid) {
            $original = array_intersect_key($deposit->getAttributes(), $invalid);
            $deposit->update($invalid);
            $expectedStatus = $deposit->status;
            $this->approve($deposit)->assertConflict();
            $this->assertSame($expectedStatus, $deposit->refresh()->status);
            $this->assertSame('5.10', $deposit->user->getRawOriginal('balance'));
            $this->assertDatabaseCount('transactions', 0);
            $deposit->update($original);
        }

        $deposit->update(['expires_at' => now()->subMinute()->timestamp]);
        $this->approve($deposit)->assertConflict();
        $this->assertPending($deposit);
        $this->assertSame(0, app(UpdateExpiredDepositDeposit::class)->handle());
        $this->approve($deposit)->assertConflict();
        $this->assertSame('failed', $deposit->refresh()->status);
        $this->assertSame($snapshot, $deposit->structured_data);
        $this->assertSame('5.10', $deposit->user->getRawOriginal('balance'));
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_duplicate_evidence_and_sandbox_approvals_are_blocked(): void
    {
        $deposit = $this->fixture();
        $deposit->replicate()->fill(['transaction_reference' => 'another-dummy-posting'])->save();
        $this->signInAdmin();
        $this->approve($deposit)->assertConflict();
        $this->assertPending($deposit);

        config(['app.env' => 'sandbox']);
        $this->approve($deposit)->assertBadRequest();
        $this->assertPending($deposit);
    }

    public function test_expiry_job_leaves_completed_deposits_and_postings_intact(): void
    {
        $deposit = $this->fixture();
        $this->signInAdmin();
        $this->approve($deposit)->assertOk();

        $this->travel(2)->hours();
        $this->assertSame(0, app(UpdateExpiredDepositDeposit::class)->handle());
        $this->assertSame('completed', $deposit->refresh()->status);
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_guest_member_impersonation_inactive_admin_and_missing_otp_cannot_write(): void
    {
        $deposit = $this->fixture();
        $delete = route('admin.deposits.delete', $deposit->id);
        $this->approve($deposit)->assertUnauthorized();
        $this->postJson($delete)->assertUnauthorized();
        $this->postJson(route('admin.transactions.delete', 1))->assertUnauthorized();
        $this->postJson(route('admin.transactions.bulk-delete'), ['ids' => [1]])->assertUnauthorized();

        $this->actingAs($deposit->user, 'web');
        $this->approve($deposit)->assertUnauthorized();
        $this->postJson($delete)->assertUnauthorized();
        $this->postJson(route('admin.transactions.delete', 1))->assertUnauthorized();
        $this->postJson(route('admin.transactions.bulk-delete'), ['ids' => [1]])->assertUnauthorized();

        $admin = $this->admin();
        $this->actingAs($admin, 'admin')->withSession(['admin_login_otp_code' => 'fixture']);
        $this->approve($deposit)->assertForbidden();
        $this->postJson($delete)->assertForbidden();
        $this->withSession(['admin_otp_verified' => true, 'admin_impersonation' => true]);
        $this->approve($deposit)->assertForbidden();
        $this->app['session']->forget('admin_impersonation');
        $admin->update(['status' => 'inactive']);
        $this->approve($deposit)->assertForbidden();

        $this->assertPending($deposit);
    }

    public function test_direct_and_cascading_history_deletion_are_blocked(): void
    {
        $deposit = $this->fixture();
        $this->signInAdmin();
        $this->approve($deposit)->assertOk();
        $transaction = Transaction::sole();

        $this->postJson(route('admin.transactions.delete', $transaction))->assertConflict();
        $this->postJson(route('admin.transactions.bulk-delete'), ['ids' => [$transaction->id]])->assertConflict();
        $this->postJson(route('admin.deposits.delete', $deposit))->assertConflict();
        $this->postJson(route('admin.users.bulk-action'), ['action' => 'delete', 'ids' => [$deposit->user_id]])
            ->assertConflict();
        $this->postJson(route('admin.settings.deposit.delete', $deposit->payment_method_id))->assertConflict();

        $this->assertSame('completed', $deposit->refresh()->status);
        $this->assertSame('15.30', $deposit->user->getRawOriginal('balance'));
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'reference' => $transaction->reference]);
        $this->getJson(route('admin.deposits.view', $deposit))->assertOk();
        $this->getJson(route('admin.transactions.index'))->assertOk();
    }

    public function test_standalone_adjustment_stays_on_hold_and_preserves_transaction_history(): void
    {
        $deposit = $this->fixture();
        $member = $deposit->user;
        $adjustment = route('admin.users.credit-debit', $member);
        $history = route('admin.transactions.index', ['user_id' => $member->id]);
        $credit = ['type' => 'credit', 'amount' => '1.00'];

        $this->postJson($adjustment, $credit)->assertUnauthorized();
        $this->getJson($history)->assertUnauthorized();
        $this->actingAs($member, 'web');
        $this->postJson($adjustment, $credit)->assertUnauthorized();
        $this->getJson($history)->assertUnauthorized();

        $this->actingAs($this->admin(), 'admin')->withSession(['admin_login_otp_code' => 'fixture']);
        $this->postJson($adjustment, $credit)->assertForbidden();
        $this->getJson($history)->assertForbidden();
        $this->assertPending($deposit);

        $this->withSession(['admin_otp_verified' => true]);
        $this->approve($deposit)->assertOk();
        $posting = Transaction::sole()->getRawOriginal();
        $balance = $member->refresh()->getRawOriginal('balance');

        foreach ([
            $credit,
            $credit,
            ['type' => 'debit', 'amount' => '1.00'],
            ['type' => 'credit', 'amount' => '-1.00'],
            ['type' => 'invalid', 'amount' => '1.00'],
        ] as $payload) {
            $this->postJson($adjustment, $payload)->assertConflict();
        }

        $this->getJson($history)->assertOk()->assertSee($posting['reference']);
        $this->assertSame($posting, Transaction::sole()->getRawOriginal());
        $this->assertSame($balance, $member->refresh()->getRawOriginal('balance'));
        Http::assertNothingSent();
    }

    public function test_repeated_callbacks_and_admin_approval_leave_automatic_deposits_on_hold(): void
    {
        $deposit = $this->fixture();
        $deposit->paymentMethod->update(['class' => 'automatic', 'pay' => 'nowpayments']);
        $url = route('api.v1.webhooks.nowpayments.deposit', $deposit->transaction_reference);

        $this->postJson($url, ['payment_status' => 'finished'])->assertServiceUnavailable();
        $this->postJson($url, ['payment_status' => 'finished'])->assertServiceUnavailable();
        $this->signInAdmin();
        $this->approve($deposit)->assertConflict();

        Http::assertNothingSent();
        $this->assertPending($deposit);
    }

    private function assertPending(Deposit $deposit): void
    {
        $this->assertSame('pending', $deposit->refresh()->status);
        $this->assertSame('5.10', $deposit->user->getRawOriginal('balance'));
        $this->assertDatabaseCount('transactions', 0);
    }

    private function approve(Deposit $deposit)
    {
        return $this->postJson(route('admin.deposits.update', $deposit), ['status' => 'completed']);
    }

    private function signInAdmin(): void
    {
        $this->actingAs($this->admin(), 'admin')->withSession(['admin_otp_verified' => true]);
    }

    private function admin(): Admin
    {
        return Admin::create([
            'name' => 'Dummy Admin', 'username' => 'approval_admin', 'email' => 'approval-admin@example.test',
            'status' => 'active', 'password' => 'fixture-password',
        ]);
    }

    private function fixture(): Deposit
    {
        $member = User::create([
            'first_name' => 'Dummy', 'last_name' => 'Member', 'username' => 'posting_fixture',
            'email' => 'posting@example.test', 'password' => 'dummy-password', 'balance' => '5.10',
        ]);
        $method = PaymentMethod::create([
            'name' => 'Dummy method', 'logo' => 'dummy.png', 'type' => 'crypto',
            'class' => 'manual', 'pay' => 'manual', 'payment_information' => '{}', 'status' => 'enabled',
        ]);

        return Deposit::create([
            'user_id' => $member->id, 'payment_method_id' => $method->id, 'amount' => '10.20',
            'converted_amount' => '10.20', 'fee_percent' => 0, 'fee_amount' => 0, 'total_amount' => '10.20',
            'exchange_rate' => 1, 'transaction_reference' => 'dummy-posting', 'currency' => 'USD',
            'transaction_hash' => 'dummy-hash', 'payment_proof' => 'deposit-proofs/accounting.png',
            'expires_at' => now()->addHour()->timestamp, 'structured_data' => json_encode([
                'currency' => 'USD', 'base_currency' => 'USD', 'method_version' => DepositCheckout::methodVersion($method),
            ]), 'status' => 'pending',
        ]);
    }
}
