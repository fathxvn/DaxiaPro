<?php

namespace App\Support;

use App\Models\PaymentMethod;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class DepositCheckout
{
    public const SESSION = 'user_payment_details';

    public static function number(mixed $value, bool $allowZero = false): bool
    {
        return is_numeric($value) && is_finite((float) $value)
            && ($allowZero ? (float) $value >= 0 : (float) $value > 0);
    }

    public static function sameAmount(mixed $left, mixed $right): bool
    {
        return self::number($left) && self::number($right)
            && BigDecimal::of(trim((string) $left))->isEqualTo(trim((string) $right));
    }

    public static function currency(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Z0-9]{2,24}\z/i', $value) === 1;
    }

    public static function limits(): array
    {
        $min = getSetting('min_deposit');
        $max = getSetting('max_deposit');
        abort_unless(self::number($min, true) && self::number($max) && $max >= $min, 503,
            __('Deposit configuration is unavailable.'));

        return [$min, $max];
    }

    public static function expiry(): int
    {
        $hours = filter_var(getSetting('deposit_expires_at', 7), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        abort_if($hours === false, 503, __('Deposit configuration is unavailable.'));

        return now()->addHours($hours)->timestamp;
    }

    public static function method(mixed $id, string $pay): ?PaymentMethod
    {
        if (filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return null;
        }

        return PaymentMethod::query()->whereKey($id)->where('status', 'enabled')->where('pay', $pay)
            ->where('class', $pay === 'manual' ? 'manual' : 'automatic')->first();
    }

    public static function selection(Request $request, PaymentMethod $method): array
    {
        $selection = $request->session()->get(self::SESSION);
        [$min, $max] = self::limits();
        $amount = $selection['amount'] ?? null;

        if (($selection['user_id'] ?? null) !== $request->user()->id
            || ($selection['payment_method_id'] ?? null) !== $method->id
            || ($selection['method_version'] ?? null) !== self::methodVersion($method)
            || !is_int($selection['expires_at'] ?? null) || $selection['expires_at'] <= now()->timestamp
            || !self::number($amount) || $amount < $min || $amount > $max) {
            throw ValidationException::withMessages(['deposit' => __('Select a payment method and start a new deposit.')]);
        }

        return $selection;
    }

    public static function enabledGatewayCurrencies(PaymentMethod $method): array
    {
        $currencies = json_decode($method->payment_information, true);
        if (!is_array($currencies)) {
            return [];
        }

        return array_filter($currencies, static fn ($currency) => is_array($currency)
            && ($currency['status'] ?? null) === 'enabled'
            && self::currency($currency['code'] ?? null));
    }

    public static function methodVersion(PaymentMethod $method): string
    {
        return hash('sha256', (string) $method->payment_information);
    }

    public static function terms(array $selection): array
    {
        $currency = getSetting('currency');
        $fee = getSetting('deposit_fee');
        abort_unless(self::currency($currency) && self::number($fee, true), 503,
            __('Deposit configuration is unavailable.'));

        $feeAmount = $selection['amount'] * ($fee / 100);
        $total = $selection['amount'] + $feeAmount;
        abort_unless(self::number($total), 503, __('Deposit configuration is unavailable.'));

        return ['base_currency' => $currency, 'fee_percent' => $fee, 'fee_amount' => $feeAmount, 'total_amount' => $total];
    }

    public static function conversion(mixed $amount, string $from, string $to): array
    {
        if (strcasecmp($from, $to) === 0) {
            return ['converted_amount' => $amount, 'exchange_rate' => 1];
        }

        $quote = rateConverter($amount, $from, $to, 'deposit');
        abort_unless(self::number($quote['converted_amount'] ?? null) && self::number($quote['exchange_rate'] ?? null),
            503, __('A deposit quote is temporarily unavailable.'));

        return ['converted_amount' => $quote['converted_amount'], 'exchange_rate' => $quote['exchange_rate']];
    }
}
