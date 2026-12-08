<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.name' => 'DaxiaPro Test',
            'app.offline_development' => false,
            'services.binso.base_url' => 'https://market.example.test',
        ]);
        Http::preventStrayRequests();
        Setting::create(['key' => 'name', 'value' => 'DaxiaPro Test']);
    }

    public function test_guests_go_directly_to_member_login_from_home(): void
    {
        updateSetting('login_methods', ['email' => ['status' => 'enabled', 'name' => 'Email', 'icon' => '']]);
        $this->app->forgetInstance('website_settings');

        $this->get('/')->assertRedirect(route('user.login'));
        $this->head('/')->assertRedirect(route('user.login'));
        $this->get(route('user.login'))->assertOk();
        Http::assertNothingSent();
    }

    public function test_homepage_displays_the_fallback_for_a_signed_in_member(): void
    {
        Http::fake(['https://market.example.test/stocks' => Http::response([], 503)]);
        $response = $this->actingAs(new User(['lang' => 'en']), 'web')->get('/');

        $response->assertStatus(200)
            ->assertViewIs('templates.bento.blades.pages.home-unavailable')
            ->assertSee('DaxiaPro Test')
            ->assertSee('Market data is temporarily unavailable.')
            ->assertDontSee('LIVE NODE');
        Http::assertSentCount(1);
    }

    public function test_homepage_displays_a_valid_market_snapshot_without_fabricated_figures(): void
    {
        Http::fake([
            'https://market.example.test/stocks' => Http::response(['data' => [
                ['ticker' => 'LOCALFIX', 'current_price' => '73.25', 'change_1d_percentage' => '1.5'],
                ['ticker' => 'INVALIDFIX', 'current_price' => null],
            ]]),
            'https://market.example.test/stocks/AAPL' => Http::response(['data' => ['change_1d_percentage' => '1.5']]),
            'https://market.example.test/futures/BTCUSDT' => Http::response(['data' => [
                'current_price' => '73.25', 'change_1d_percentage' => '1.5',
            ]]),
        ]);

        $this->actingAs(new Admin(['lang' => 'en']), 'admin');
        Auth::shouldUse('web');

        $this->get('/')->assertOk()
            ->assertSee('LOCALFIX')
            ->assertSee('73.25')
            ->assertDontSee('INVALIDFIX')
            ->assertDontSee('Guaranteed Returns')
            ->assertDontSee('Market data is temporarily unavailable.');
        Http::assertSentCount(3);
    }
}
