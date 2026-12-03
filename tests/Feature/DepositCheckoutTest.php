<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\NowpaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DepositCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.offline_development' => false]);
        Http::preventStrayRequests();
        foreach (['min_deposit' => 1, 'max_deposit' => 100, 'deposit_fee' => 5,
            'deposit_expires_at' => 2, 'currency' => 'USD', 'decimal_places' => 2] as $key => $value) {
            updateSetting($key, $value);
        }
        updateSetting('email_notification', ['notifications' => ['deposit' => ['status' => 'disabled']]]);
        $this->app->forgetInstance('website_settings');
        $this->member = User::create([
            'first_name' => 'Dummy', 'last_name' => 'Member', 'username' => 'checkout_member',
            'email' => 'checkout-member@example.test', 'password' => 'fixture-password', 'balance' => 25,
        ])->refresh();
        $this->actingAs($this->member);
    }

    public function test_manual_deposit_rechecks_quote_expiry_and_method_before_storing_proof(): void
    {
        Storage::fake('local');
        $method = $this->method('manual', ['currency' => 'USD', 'wallet_address' => 'dummy', 'network' => 'test']);
        $this->select($method);

        $post = route('user.deposits.new.manual-validate');
        $this->postJson($post)->assertUnprocessable();
        $this->get(route('user.deposits.new.manual'))->assertOk();
        $quote = session('user_payment_details.quote');

        $this->withSession(['user_payment_details.quote' => [...$quote, 'fee_amount' => 2]])
            ->postJson($post)->assertUnprocessable();
        $this->withSession(['user_payment_details.quote' => $quote]);
        $method->update(['status' => 'disabled']);
        $this->postJson($post)->assertUnprocessable();
        $method->update(['status' => 'enabled']);
        $this->travel(3)->hours();
        $this->postJson($post)->assertUnprocessable();
        $this->assertUnchanged();
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->select($method);
        $this->get(route('user.deposits.new.manual'))->assertOk();
        $fields = ['transaction_hash' => 'dummy-fixture'];
        foreach ([UploadedFile::fake()->create('wrong.txt', 1), UploadedFile::fake()->image('large.png')->size(5121)] as $proof) {
            $this->postJson($post, $fields + ['proof' => $proof])->assertUnprocessable()->assertJsonValidationErrors('proof');
        }
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->postJson($post, $fields + ['proof' => UploadedFile::fake()->image('valid.png')])->assertOk();
        $deposit = Deposit::sole();
        Storage::disk('local')->assertExists($deposit->payment_proof);
        $this->assertSame('pending', $deposit->status);

        $pay = route('user.deposits.pay', ['manual', $deposit->transaction_reference]);
        $method->update(['status' => 'disabled']);
        $this->get($pay)->assertRedirect(route('user.deposits.index'));
        $method->update(['status' => 'enabled']);
        $this->get(route('user.deposits.pay', ['nowpayments', $deposit->transaction_reference]))
            ->assertRedirect(route('user.deposits.index'));
        $this->travel(3)->hours();
        $this->get($pay)->assertRedirect(route('user.deposits.index'));
        $this->assertSame('pending', $deposit->refresh()->status);
        $this->assertUnchanged(1);
    }

    public function test_failed_manual_conversion_does_not_create_a_deposit(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $method = $this->method('manual', ['currency' => 'USDT', 'wallet_address' => 'dummy', 'network' => 'test']);

        $this->select($method);
        $this->get(route('user.deposits.new.manual'))->assertServiceUnavailable();
        $this->assertUnchanged();
    }

    public function test_gateway_rejects_invalid_selection_currency_and_estimate_without_persisting(): void
    {
        $method = $this->method('nowpayments', [
            ['code' => 'dummy', 'status' => 'enabled'],
            ['code' => 'disabled', 'status' => 'disabled'],
        ]);
        $post = route('user.deposits.new.nowpayments-validate');
        $gateway = $this->mock(NowpaymentService::class);
        $gateway->shouldReceive('FiatToNowpayment')->once()->with(10.5, 'USD', 'dummy')->andReturn([
            'status' => true, 'data' => ['estimated_amount' => 3, 'currency_from' => 'USD', 'currency_to' => 'wrong'],
        ]);
        $gateway->shouldNotReceive('createPayment');

        $this->postJson($post, ['payment_currency' => 'dummy'])->assertUnprocessable();
        $this->select($method);
        foreach (['disabled', 'unknown', ['dummy']] as $currency) {
            $this->postJson($post, ['payment_currency' => $currency])->assertUnprocessable();
        }
        $this->postJson($post, ['payment_currency' => 'dummy'])->assertServiceUnavailable();
        $this->travel(3)->hours();
        $this->postJson($post, ['payment_currency' => 'dummy'])->assertUnprocessable();
        $this->assertUnchanged();
    }

    public function test_gateway_requires_consistent_unexpired_payment_details(): void
    {
        $method = $this->method('nowpayments', [['code' => 'dummy', 'status' => 'enabled']]);
        $this->select($method);

        $gateway = $this->mock(NowpaymentService::class);
        $gateway->shouldReceive('FiatToNowpayment')->times(3)->andReturn([
            'status' => true, 'data' => ['estimated_amount' => 3, 'currency_from' => 'usd', 'currency_to' => 'dummy'],
        ]);
        foreach ([
            ['pay_amount' => 4], ['expiration_estimate_date' => now()->subMinute()->toIso8601String()], [],
        ] as $override) {
            $gateway->shouldReceive('createPayment')->once()->andReturnUsing(
                fn ($price, $currency, $amount, $payCurrency, $callback, $reference) => [
                    'status' => true, 'data' => $override + [
                        'order_id' => (string) $reference, 'pay_address' => 'dummy-address',
                        'pay_currency' => $payCurrency, 'pay_amount' => $amount,
                        'expiration_estimate_date' => now()->addHour()->toIso8601String(),
                    ],
                ],
            );
        }

        $post = route('user.deposits.new.nowpayments-validate');
        $this->postJson($post, ['payment_currency' => 'dummy'])->assertServiceUnavailable();
        $this->postJson($post, ['payment_currency' => 'dummy'])->assertServiceUnavailable();
        $this->assertUnchanged();
        $this->postJson($post, ['payment_currency' => 'dummy'])->assertOk();
        $this->assertDatabaseHas('deposits', ['status' => 'pending', 'currency' => 'dummy']);
        $this->assertUnchanged(1);
    }

    private function method(string $pay, array $details): PaymentMethod
    {
        return PaymentMethod::create([
            'name' => 'Dummy method', 'logo' => 'dummy.png', 'type' => 'crypto',
            'class' => $pay === 'manual' ? 'manual' : 'automatic',
            'pay' => $pay, 'status' => 'enabled', 'payment_information' => json_encode($details),
        ]);
    }

    private function select(PaymentMethod $method): void
    {
        $this->postJson(route('user.deposits.new-validate'), ['payment_method_id' => $method->id, 'amount' => 10])
            ->assertOk();
    }

    private function assertUnchanged(int $deposits = 0): void
    {
        $this->assertDatabaseCount('deposits', $deposits);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertEquals(25, $this->member->refresh()->balance);
    }
}
