<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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
        Setting::create(['key' => 'decimal_places', 'value' => '2']);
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
        $detail = route('user.deposits.view', 'fixture-deposit-reference');

        $this->get($detail)->assertRedirect(route('user.login'));
        $this->actingAs($other)->get($detail)->assertNotFound();
        $this->actingAs($owner)->get($detail)->assertOk()->assertSee('fixture-deposit-reference');
        $this->get(route('user.deposits.view', 'missing-fixture'))->assertNotFound();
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
