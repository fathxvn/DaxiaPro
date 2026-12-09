<?php

namespace App\Services;

use App\Models\Deposit;
use App\Models\Transaction;
use App\Support\DepositCheckout;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use LogicException;

final class DepositReconciliation
{
    /** Report completed fixture deposits by their explicit posting reference. */
    public function report(): iterable
    {
        if (!app()->environment('testing') || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new LogicException('Deposit reconciliation requires the in-memory test database.');
        }

        foreach (Deposit::completed()->with('paymentMethod')->lazyById() as $deposit) {
            yield $deposit->id => $this->classify($deposit);
        }
    }

    private function classify(Deposit $deposit): string
    {
        $reference = $deposit->postingReference();
        $postings = Transaction::where('reference', $reference)->limit(2)->get();
        if ($postings->count() > 1) {
            return 'duplicated';
        }

        $snapshot = json_decode($deposit->structured_data ?? '', true);
        $method = $deposit->paymentMethod;
        $amount = $this->positiveDecimal($deposit->getRawOriginal('amount'));
        $converted = $this->positiveDecimal($deposit->getRawOriginal('converted_amount'));
        $rate = $this->positiveDecimal($deposit->getRawOriginal('exchange_rate'));
        if ($method?->class !== 'manual' || $method->pay !== 'manual' || $deposit->auto_res_dump !== null
            || trim((string) $deposit->transaction_reference) === ''
            || ($method->type === 'crypto' && trim((string) $deposit->transaction_hash) === '')
            || !DepositCheckout::currency($snapshot['base_currency'] ?? null)
            || !DepositCheckout::currency($deposit->currency) || ($snapshot['currency'] ?? null) !== $deposit->currency
            || !is_string($snapshot['method_version'] ?? null)
            || !preg_match('/\A[0-9a-f]{64}\z/', $snapshot['method_version'])
            || $amount === null || $converted === null || $rate === null) {
            return 'insufficiently_documented';
        }

        $posting = $postings->first();
        if ($posting === null) {
            return 'missing';
        }

        $postedAmount = $this->positiveDecimal($posting->getRawOriginal('amount'));
        $postedConverted = $this->positiveDecimal($posting->getRawOriginal('converted_amount'));
        $postedRate = $this->positiveDecimal($posting->getRawOriginal('rate'));

        $matches = $posting->reference === $reference && (int) $posting->user_id === (int) $deposit->user_id
            && $posting->type === 'credit' && $posting->status === 'completed'
            && $posting->currency === $snapshot['base_currency'] && $posting->converted_currency === $deposit->currency
            && $postedAmount?->isEqualTo($amount) && $postedConverted?->isEqualTo($converted)
            && $postedRate?->isEqualTo($rate);

        return $matches ? 'matched' : 'insufficiently_documented';
    }

    private function positiveDecimal(mixed $value): ?BigDecimal
    {
        if (!is_scalar($value) || !preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', (string) $value)) {
            return null;
        }

        $decimal = BigDecimal::of((string) $value);

        return $decimal->isPositive() ? $decimal : null;
    }
}
