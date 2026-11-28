<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.offline_development' => false, 'services.binso.base_url' => 'https://market.example.test']);
        Http::preventStrayRequests();
        Setting::create(['key' => 'name', 'value' => 'DaxiaPro Test']);
    }

    public function test_the_application_returns_a_successful_response(): void
    {
        Http::fake(['https://market.example.test/stocks' => Http::response([], 503)]);
        $response = $this->get('/');

        $response->assertStatus(200)
            ->assertSee('DaxiaPro Test')
            ->assertSee('Market data is temporarily unavailable.')
            ->assertSee(route('user.login'))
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

        $this->get('/')->assertOk()
            ->assertSee('LOCALFIX')
            ->assertSee('73.25')
            ->assertDontSee('INVALIDFIX')
            ->assertDontSee('Guaranteed Returns')
            ->assertDontSee('Market data is temporarily unavailable.');
        Http::assertSentCount(3);
    }
}
