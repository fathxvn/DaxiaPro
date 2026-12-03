<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Deposit;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class LegacyRouteProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_maintenance_endpoints_cannot_dispatch_commands(): void
    {
        config(['app.offline_development' => false]);
        Artisan::shouldReceive('call')->never();

        foreach (['cronjob', 'clear-cache', 'create-storage-link'] as $path) {
            $this->get("/utils/$path")->assertNotFound();
            $this->postJson("/utils/$path")->assertNotFound();
        }
    }

    public function test_deposit_detail_is_available_only_to_its_owner(): void
    {
        config(['app.offline_development' => false]);
        app('website_settings');
        updateSetting('decimal_places', 4);
        $this->app->forgetInstance('website_settings');
        $owner = $this->user('deposit_owner');
        $other = $this->user('other_user');
        $method = DB::table('payment_methods')->insertGetId([
            'name' => 'Dummy method',
            'logo' => 'dummy.png',
            'type' => 'crypto',
            'class' => 'manual',
            'pay' => 'manual',
            'payment_information' => '{}',
            'status' => 'disabled',
        ]);
        DB::table('deposits')->insert([
            'user_id' => $owner->id,
            'payment_method_id' => $method,
            'amount' => '0',
            'converted_amount' => '0',
            'fee_percent' => '0',
            'fee_amount' => '0',
            'total_amount' => '0',
            'exchange_rate' => '1',
            'transaction_reference' => 'fixture-deposit-reference',
            'expires_at' => '0',
            'currency' => 'USD',
            'structured_data' => '{}',
            'status' => 'failed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertSame(4, Deposit::decimalPlaces());
        $detail = route('user.deposits.view', 'fixture-deposit-reference');
        $pay = route('user.deposits.pay', ['manual', 'fixture-deposit-reference']);
        $receipt = route('user.deposits.receipt', 'fixture-deposit-reference');
        $proof = route('user.deposits.proof', 'fixture-deposit-reference');
        $id = DB::table('deposits')->value('id');
        $adminProof = route('admin.deposits.proof', $id);
        $png = UploadedFile::fake()->image('fixture.png')->getContent();
        Storage::fake('local')->put('deposit-proofs/fixture.png', $png);
        Storage::fake('public')->put('deposits/legacy.png', $png);
        DB::table('deposits')->where('id', $id)->update(['payment_proof' => 'deposit-proofs/fixture.png']);

        foreach ([$pay, $receipt, $proof] as $url) {
            $this->get($url)->assertRedirect(route('user.login'));
        }
        $this->get($adminProof)->assertRedirect(route('admin.login'));

        $this->get($detail)->assertRedirect(route('user.login'));
        $this->actingAs($other)->get($detail)->assertNotFound();
        $this->get($pay)->assertRedirect(route('user.deposits.index'));
        $this->get($receipt)->assertRedirect(route('user.deposits.index'));
        $this->get($proof)->assertNotFound();
        $this->get($adminProof)->assertRedirect(route('admin.login'));
        $this->actingAs($owner)->get($detail)->assertOk()->assertSee('fixture-deposit-reference');
        $this->get(route('user.deposits.view', 'missing-fixture'))->assertNotFound();
        DB::table('payment_methods')->where('id', $method)->update(['status' => 'enabled']);
        DB::table('deposits')->where('id', $id)->update([
            'status' => 'pending',
            'expires_at' => now()->addHour()->timestamp,
            'structured_data' => '{"network":"Dummy","currency":"USD","wallet_address":""}',
            'amount' => '1',
            'total_amount' => '1',
            'converted_amount' => '1',
        ]);
        $this->get($pay)->assertOk();
        DB::table('deposits')->where('id', $id)->update(['status' => 'completed']);
        $this->get($receipt)->assertOk()->assertDownload('receipt-fixture-deposit-reference.pdf');
        $this->get($proof)->assertOk()->assertHeader('Content-Type', 'image/png');

        DB::table('deposits')->where('id', $id)->update(['payment_proof' => 'deposits/legacy.png']);
        $this->get($proof)->assertOk();
        $admin = Admin::create([
            'name' => 'Fixture Admin', 'username' => 'proof_admin',
            'email' => 'proof-admin@example.test', 'password' => 'fixture-only-password',
        ]);
        $this->actingAs($admin, 'admin')->get($adminProof)->assertOk();

        Storage::disk('local')->put('deposit-proofs/bogus.png', 'plain text');
        Storage::disk('local')->put('deposit-proofs/oversized.png', str_pad($png, 5120 * 1024 + 1));
        foreach (['deposit-proofs/../private.png', 'deposit-proofs/bogus.png', 'deposit-proofs/oversized.png'] as $path) {
            DB::table('deposits')->where('id', $id)->update(['payment_proof' => $path]);
            $this->get($adminProof)->assertNotFound();
        }
        Storage::disk('public')->assertExists('deposits/legacy.png');
    }


    public function test_deposit_decimal_scale_handles_missing_and_invalid_settings(): void
    {
        foreach ([null, '', 'invalid', '-1', '9', '1.5', '0', '8'] as $value) {
            $this->app->instance('website_settings', (object) ['decimal_places' => $value]);
            $scale = in_array($value, ['0', '8'], true) ? (int) $value : 2;
            $deposit = new Deposit(['amount' => '1.123456789']);
            $expected = [0 => '1', 2 => '1.12', 8 => '1.12345679'];

            $this->assertSame($scale, Deposit::decimalPlaces());
            $this->assertSame($expected[$scale], $deposit->amount);
        }
    }

    public function test_deposit_history_validates_sorting_parameters(): void
    {
    config(['app.offline_development' => false]);

    Setting::create([
        'key' => 'decimal_places',
        'value' => '2',
    ]);

    Cache::forget('core_site_settings');

    $this->app->forgetInstance('website_settings');

    $this->assertSame('2', (string) getSetting('decimal_places'));

    $owner = $this->user('sorting_owner');
    $other = $this->user('sorting_other');

        $method = DB::table('payment_methods')->insertGetId([
            'name' => 'Dummy method',
            'logo' => 'dummy.png',
            'type' => 'crypto',
            'class' => 'manual',
            'pay' => 'manual',
            'payment_information' => '{}',
            'status' => 'disabled',
        ]);

        $fixtures = [
            [$owner->id, 'deposit-a', '100', '2026-01-01 10:00:00'],
            [$owner->id, 'deposit-b', '2', '2026-01-02 10:00:00'],
            [$owner->id, 'deposit-c', '10', '2026-01-03 10:00:00'],
            [$other->id, 'other-deposit', '99', '2026-01-04 10:00:00'],
        ];

        foreach ($fixtures as [$userId, $reference, $amount, $date]) {
            DB::table('deposits')->insert([
                'user_id' => $userId,
                'payment_method_id' => $method,
                'amount' => $amount,
                'converted_amount' => $amount,
                'fee_percent' => '0',
                'fee_amount' => '0',
                'total_amount' => $amount,
                'exchange_rate' => '1',
                'transaction_reference' => $reference,
                'expires_at' => '0',
                'currency' => 'USD',
                'structured_data' => '{}',
                'status' => 'pending',
                'created_at' => $date,
                'updated_at' => $date,
            ]);
        }

        $this->actingAs($owner);

        $cases = [
            [
                ['sort' => 'create d_at', 'direction' => 'desc'],
                ['deposit-c', 'deposit-b', 'deposit-a'],
            ],
            [
                ['sort' => 'created_at', 'direction' => 'asc'],
                ['deposit-a', 'deposit-b', 'deposit-c'],
            ],
            [
                ['sort' => 'created_at', 'direction' => 'desc'],
                ['deposit-c', 'deposit-b', 'deposit-a'],
            ],
            [
                ['sort' => 'amount', 'direction' => 'asc'],
                ['deposit-b', 'deposit-c', 'deposit-a'],
            ],
            [
                ['sort' => 'amount', 'direction' => 'desc'],
                ['deposit-a', 'deposit-c', 'deposit-b'],
            ],
            [
                ['sort' => 'invalid_column', 'direction' => 'desc'],
                ['deposit-c', 'deposit-b', 'deposit-a'],
            ],
            [
                ['sort' => 'created_at', 'direction' => 'invalid'],
                ['deposit-c', 'deposit-b', 'deposit-a'],
            ],
            [
                ['sort' => ['created_at'], 'direction' => ['asc']],
                ['deposit-c', 'deposit-b', 'deposit-a'],
            ],
            [
                ['sort' => 'created_at', 'direction' => 'ASC'],
                ['deposit-a', 'deposit-b', 'deposit-c'],
            ],
            [
                [],
                ['deposit-c', 'deposit-b', 'deposit-a'],
            ],
        ];

        foreach ($cases as [$parameters, $expected]) {
            $this->get(route('user.deposits.pending', $parameters))
                ->assertOk()
                ->assertViewHas('deposits', function ($deposits) use ($expected) {
                    return $deposits->getCollection()
                        ->pluck('transaction_reference')
                        ->all() === $expected;
                })
                ->assertDontSee('other-deposit');
        }
    }


    public function test_deposit_rejects_invalid_input(): void
    {
        config(['app.offline_development' => false]);

        Setting::create([
            'key' => 'min_deposit',
            'value' => '1',
        ]);

        Setting::create([
            'key' => 'max_deposit',
            'value' => '6000',
        ]);

        Cache::forget('core_site_settings');
        $this->app->forgetInstance('website_settings');

        $user = $this->user('deposit_validation_user');

        $methodId = DB::table('payment_methods')->insertGetId([
            'name' => 'Dummy validation method',
            'logo' => 'dummy.png',
            'type' => 'crypto',
            'class' => 'manual',
            'pay' => 'manual',
            'payment_information' => '{}',
            'status' => 'enabled',
        ]);

        $this->actingAs($user);

        foreach ([
            -100,
            -1,
            0,
            0.5,
            6001,
            1000000,
            'invalid',
            null,
            ['invalid'],
        ] as $amount) {
            $this->postJson(
                route('user.deposits.new-validate'),
                [
                    'payment_method_id' => $methodId,
                    'amount' => $amount,
                ]
            )
                ->assertUnprocessable()
                ->assertJsonValidationErrors('amount')
                ->assertSessionMissing('user_payment_details');
        }

        DB::table('payment_methods')
            ->where('id', $methodId)
            ->update(['status' => 'disabled']);

        $this->postJson(
            route('user.deposits.new-validate'),
            [
                'payment_method_id' => $methodId,
                'amount' => 10,
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method_id')
            ->assertSessionMissing('user_payment_details');

        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_disabled_payment_method_cannot_display_payment_instructions(): void
    {
        config(['app.offline_development' => false]);

        $user = $this->user('disabled_method_user');

        $methodId = DB::table('payment_methods')->insertGetId([
            'name' => 'Dummy disabled method',
            'logo' => 'dummy.png',
            'type' => 'crypto',
            'class' => 'manual',
            'pay' => 'manual',
            'payment_information' => '{}',
            'status' => 'disabled',
        ]);

        $this->actingAs($user)
            ->withSession([
                'user_payment_details' => [
                    'amount' => 100,
                    'payment_method_id' => $methodId,
                ],
            ])
            ->get(route('user.deposits.new.manual'))
            ->assertRedirect(route('user.deposits.index'))
            ->assertSessionHas('error')
            ->assertSessionHas(
                'user_payment_details.payment_method_id',
                $methodId
            );

        $this->assertDatabaseCount('deposits', 0);
    }

    public function test_payment_method_with_deposit_history_cannot_be_deleted(): void
    {
        $user = $this->user('deposit_history_user');

        $methodId = DB::table('payment_methods')->insertGetId([
            'name' => 'Dummy history method',
            'logo' => 'dummy.png',
            'type' => 'crypto',
            'class' => 'manual',
            'pay' => 'manual',
            'payment_information' => '{}',
            'status' => 'enabled',
        ]);

        $depositId = DB::table('deposits')->insertGetId([
            'user_id' => $user->id,
            'payment_method_id' => $methodId,
            'amount' => '100',
            'converted_amount' => '100',
            'fee_percent' => '0',
            'fee_amount' => '0',
            'total_amount' => '100',
            'exchange_rate' => '1',
            'transaction_reference' => 'dummy-history-reference',
            'transaction_hash' => 'dummy-history-hash',
            'expires_at' => (string) now()->addHour()->timestamp,
            'currency' => 'USD',
            'structured_data' => '{}',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $controller = app(
            \App\Http\Controllers\Admin\Settings\DepositController::class
        );

        $response = $controller->delete($methodId);

        $this->assertSame(409, $response->getStatusCode());

        $this->assertDatabaseHas('payment_methods', [
            'id' => $methodId,
        ]);

        $this->assertDatabaseHas('deposits', [
            'id' => $depositId,
            'payment_method_id' => $methodId,
            'status' => 'completed',
        ]);
    }


    private function user(string $username): User
    {
        return User::create([
            'first_name' => 'Dummy',
            'last_name' => 'User',
            'username' => $username,
            'email' => $username.'@example.test',
            'password' => 'fixture-only-password',
        ])->refresh();
    }
}
