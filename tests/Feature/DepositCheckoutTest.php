<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\PaymentMethod;
use App\Models\User;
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
        $snapshot = json_decode($deposit->structured_data, true);
        $this->assertSame('USD', $snapshot['base_currency']);
        $this->assertSame(\App\Support\DepositCheckout::methodVersion($method), $snapshot['method_version']);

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

    public function test_automatic_deposits_do_not_accept_new_payments_while_on_hold(): void
    {
        Http::fake([]);
        $method = $this->method('nowpayments', [['code' => 'dummy', 'status' => 'enabled']]);
        $this->get(route('user.deposits.new'))->assertOk()->assertViewHas('payment_methods', fn ($methods) => $methods->isEmpty());
        $this->postJson(route('user.deposits.new-validate'), ['payment_method_id' => $method->id, 'amount' => 10])
            ->assertUnprocessable();
        $this->getJson(route('user.deposits.new.nowpayments'))->assertServiceUnavailable();
        $this->postJson(route('user.deposits.new.nowpayments-validate'), ['payment_currency' => 'dummy'])
            ->assertServiceUnavailable();

        Http::assertNothingSent();
        $this->assertUnchanged();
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
