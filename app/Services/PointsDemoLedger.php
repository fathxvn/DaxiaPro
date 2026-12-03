<?php

namespace App\Services;

use App\Models\Admin;
use App\Support\PointsDemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PointsDemoLedger
{
    public function adjust(int $operatorId, int $accountId, string $requestId, int $delta, string $reason): bool
    {
        abort_unless(PointsDemo::enabled(), 404);
        if ($delta === 0 || $delta < -PointsDemo::MAX_BALANCE || $delta > PointsDemo::MAX_BALANCE) {
            throw ValidationException::withMessages(['amount' => 'Masukkan jumlah DXP dalam batas yang diizinkan.']);
        }
        if (!array_key_exists($reason, PointsDemo::REASONS)) {
            throw ValidationException::withMessages(['reason' => 'Pilih alasan penyesuaian DXP yang tersedia.']);
        }
        if (!Str::isUuid($requestId)) {
            throw ValidationException::withMessages(['request_id' => 'Permintaan tidak valid. Coba kirim ulang formulir.']);
        }
        $requestId = strtolower($requestId);

        return DB::transaction(function () use ($operatorId, $accountId, $requestId, $delta, $reason) {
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
                    'Permintaan ini sudah digunakan untuk penyesuaian lain. Periksa riwayat sebelum mengirim lagi.',
                );

                return false;
            }

            $account = PointsDemo::members()->where('accounts.id', $accountId)->lockForUpdate()->first();
            abort_unless($account, 404, 'Akun dummy ini tidak tersedia untuk penyesuaian.');

            $balance = (int) $account->balance + $delta;
            if ($balance < 0) {
                throw ValidationException::withMessages(['amount' => 'Saldo DXP tidak cukup untuk pengurangan ini.']);
            }
            if ($balance > PointsDemo::MAX_BALANCE) {
                $limit = number_format(PointsDemo::MAX_BALANCE, 0, ',', '.');
                throw ValidationException::withMessages(['amount' => "Saldo hasil penyesuaian melebihi batas $limit DXP."]);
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

            return true;
        }, 3);
    }
}
