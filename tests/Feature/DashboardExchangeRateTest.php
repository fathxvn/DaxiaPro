<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\DashboardExchangeRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DashboardExchangeRateTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_or_malformed_conversion_is_unavailable(): void
    {
        config(['app.offline_development' => false]);
        Setting::create(['key' => 'currency', 'value' => 'IDR']);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::sequence()
            ->push([], 503)
            ->push(['data' => ['converted_amount' => -5, 'exchange_rate' => -5]])
            ->push(['data' => ['converted_amount' => '2.5', 'exchange_rate' => '2.5']])]);

        $exchange = app(DashboardExchangeRate::class);
        $this->assertNull($exchange->get());
        $this->assertNull($exchange->get());
        $this->assertSame(2.5, $exchange->get());
        Http::assertSentCount(3);
    }
}
