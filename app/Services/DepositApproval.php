<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\Deposit;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use App\Support\DepositCheckout;
use App\Support\DepositProof;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

final class DepositApproval
{
    public function update(int $id, string $status, Admin $admin): void
    {
        DB::transaction(function () use ($id, $status, $admin) {
            $operator = Admin::query()->lockForUpdate()->find($admin->id);
            abort_unless($operator && in_array((string) $operator->getRawOriginal('status'), ['1', 'active'], true), 403);

            $deposit = Deposit::query()->lockForUpdate()->findOrFail($id);
            $method = PaymentMethod::query()->lockForUpdate()->find($deposit->payment_method_id);
            abort_unless($method && $method->class === 'manual' && $method->pay === 'manual'
                && $deposit->status === 'pending' && in_array($status, ['completed', 'failed'], true), 409,
                __('This deposit requires review.'));

            $expiresAt = filter_var($deposit->getRawOriginal('expires_at'), FILTER_VALIDATE_INT);
            abort_unless($expiresAt !== false && $expiresAt > now()->timestamp, 409,
                __('This deposit has expired and requires review.'));

            $posting = null;
            if ($status === 'completed') {
                $posting = $this->credit($deposit, $method);
            }

            // Recheck the deadline after taking the locks and validating the evidence.
            abort_unless($expiresAt > now()->timestamp, 409, __('This deposit has expired and requires review.'));
            $deposit->status = $status;
            abort_unless($deposit->save(), 500);

            DB::afterCommit(function () use ($deposit, $posting) {
                try {
                    if ($posting) {
                        sendNewTransactionEmail($posting);
                    }
                    $subject = __('Deposit :status', ['status' => __($deposit->status)]);
                    sendDepositEmail($subject, $subject, $deposit);
                    recordNotificationMessage($deposit->user, $subject, $subject);
                } catch (\Throwable $error) {
                    report($error);
                }
            });
        }, 3);
    }

    private function credit(Deposit $deposit, PaymentMethod $method): Transaction
    {
        $snapshot = json_decode($deposit->structured_data, true);
        $currency = getSetting('currency');
        abort_unless($method->status === 'enabled' && $deposit->auto_res_dump === null
            && DepositCheckout::currency($currency) && DepositCheckout::currency($deposit->currency)
            && ($snapshot['base_currency'] ?? null) === $currency
            && ($snapshot['currency'] ?? null) === $deposit->currency
            && ($snapshot['method_version'] ?? null) === DepositCheckout::methodVersion($method)
            && DepositProof::verifiedFile($deposit->payment_proof) !== null, 409,
            __('The deposit evidence is incomplete or has changed.'));

        $reference = $deposit->postingReference();
        $duplicate = Deposit::query()->whereKeyNot($deposit->id);
        $duplicate->where(function ($query) use ($deposit, $method) {
            $query->where('transaction_reference', $deposit->transaction_reference);
            if ($method->type === 'crypto') {
                $query->orWhere('transaction_hash', $deposit->transaction_hash);
            }
        });
        abort_if(trim((string) $deposit->transaction_reference) === ''
            || ($method->type === 'crypto' && trim((string) $deposit->transaction_hash) === '')
            || $duplicate->exists() || Transaction::where('reference', $reference)->exists(), 409,
            __('The deposit reference is ambiguous or already recorded.'));

        $user = User::query()->lockForUpdate()->findOrFail($deposit->user_id);
        $amount = $this->decimal($deposit->getRawOriginal('amount'));
        $converted = $this->decimal($deposit->getRawOriginal('converted_amount'));
        $rate = $this->decimal($deposit->getRawOriginal('exchange_rate'));
        $fee = $this->decimal($deposit->getRawOriginal('fee_amount'));
        $total = $this->decimal($deposit->getRawOriginal('total_amount'));
        abort_unless($amount->isPositive() && $converted->isPositive() && $rate->isPositive()
            && !$fee->isNegative() && $total->isEqualTo($amount->plus($fee)), 409,
            __('The stored deposit amounts are inconsistent.'));

        $balance = $this->decimal($user->getRawOriginal('balance'))->plus($amount);
        $user->balance = (string) $balance;
        abort_unless($user->save(), 500);

        $posting = $user->transactions()->create([
            'amount' => (string) $amount,
            'currency' => $currency,
            'converted_amount' => (string) $converted,
            'converted_currency' => $deposit->currency,
            'rate' => (string) $rate,
            'type' => 'credit',
            'status' => 'completed',
            'reference' => $reference,
            'description' => 'Deposit via '.$method->name,
            'new_balance' => (string) $balance,
        ]);
        abort_unless($posting->exists, 500);

        return $posting;
    }

    private function decimal(mixed $value): BigDecimal
    {
        abort_unless(is_scalar($value) && preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/', (string) $value), 409,
            __('The stored deposit amount requires review.'));

        return BigDecimal::of((string) $value);
    }
}
