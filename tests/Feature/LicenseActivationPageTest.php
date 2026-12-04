<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LicenseActivationPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_page_requires_vendor_confirmation_each_time_and_masks_credentials(): void
    {
        $host = 'licensed.example.test';
        $url = 'https://'.$host.'/admin/settings/activation';
        $key = '00000000-0000-4000-8000-000000000001';
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        config([
            'site.product_key' => encrypt($key),
            'services.binso.base_url' => 'https://market.example.test',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://lozand.com/*' => Http::sequence()
                ->push(['data' => ['domain' => $host, 'license_key' => $key]])
                ->push(['code' => 'LZ-LICENSE-ABUSE'], 403),
            'https://market.example.test/ip' => Http::response(['data' => ['ip' => '192.0.2.1']]),
        ]);
        $admin = Admin::create(['name' => 'Test', 'username' => 'test', 'email' => 'admin@example.test', 'password' => 'test-password']);
        $this->actingAs($admin, 'admin')->get($url)
            ->assertOk()->assertSee('System Activated')->assertDontSee($key);
        $this->get($url)->assertOk()
            ->assertSee('LZ-LICENSE-ABUSE')->assertDontSee('System Activated')->assertDontSee($key);
    }
}
