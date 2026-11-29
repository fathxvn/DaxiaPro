<?php

namespace App\Services;

use App\Models\Admin;
use App\Support\PointsDemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PointsDemoLedger
{
    public function adjust(int $operatorId, int $accountId, string $requestId, int $delta, string $reason): void
    {
        abort_unless(PointsDemo::enabled(), 404);
        if (!array_key_exists($reason, PointsDemo::REASONS)){
            throw ValidationException::withMessages([
                'reason' => 'Alasan penyesuain DXP tidak valid.',
            ]);
        }

        DB::transaction(function () use ($operatorId, $accountId, $requestId, $delta, $reason) {
            // Serialize requests by operator before checking the replay key.
            $operator = DB::table('dxp_demo_operators')->where('admin_id', $operatorId)->lockForUpdate()->first();
            abort_unless($operator, 403);
            $actor = Admin::query()->lockForUpdate()->find($operatorId);
            abort_unless($actor && PointsDemo::accepts($actor), 403);

            $previous = DB::table('dxp_demo_entries')
                ->where('operator_admin_id', $operatorId)
                ->where('request_id', $requestId)
                ->first();
            if ($previous) {
                abort_unless(
                    (int) $previous->account_id === $accountId && (int) $previous->delta === $delta && $previous->reason === $reason,
                    409,
                    'Permintaan ini sudah digunakan untuk penyesuaian lain.',
                );

                return;
            }

            $account = PointsDemo::members()->where('accounts.id', $accountId)->lockForUpdate()->first();
            abort_unless($account, 404);

            $balance = (int) $account->balance + $delta;
            if ($balance < 0 || $balance > PointsDemo::MAX_BALANCE) {
                throw ValidationException::withMessages(['amount' => 'Saldo hasil penyesuaian harus antara 0 dan 10.000 DXP.']);
            }

            DB::table('dxp_demo_entries')->insert([
                'account_id' => $accountId,
                'operator_admin_id' => $operatorId,
                'request_id' => $requestId,
                'delta' => $delta,
                'balance_after' => $balance,
                'reason' => $reason,
                'created_at' => now('UTC'),
            ]);

            DB::table('dxp_demo_accounts')->where('id', $accountId)->update(['balance' => $balance]);
        }, 3);
    }
}
