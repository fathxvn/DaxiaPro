<?php

namespace App\Services;

use App\Support\OfflineDevelopment;

final class DashboardExchangeRate
{
    public function get(): ?float
    {
        $currency = getSetting('currency');
        if (OfflineDevelopment::active() || !is_string($currency) || $currency === '') {
            return null;
        }

        $amount = rateConverter(1, 'USD', $currency, 'gen')['converted_amount'] ?? null;
        if (!is_numeric($amount) || !is_finite((float) $amount) || (float) $amount <= 0) {
            return null;
        }

        return (float) $amount;
    }
}
