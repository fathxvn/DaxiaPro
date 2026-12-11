<?php

namespace App\Http\Controllers;

use App\Services\PointsDemoLedger;
use App\Support\PointsDemo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PointsDemoController extends Controller
{
    public function member(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $account = PointsDemo::members()->where('accounts.user_id', $request->user('web')->id)->first();
            abort_unless($account, 403);

            $entries = DB::table('dxp_demo_entries')->where('account_id', $account->id)->orderByDesc('id')->simplePaginate(15);

            return view('dxp.member', compact('account', 'entries'));
        });
    }

    public function p2p(Request $request)
    {
        $recipients = [
            'DEMO-001' => 'Rani Demo',
            'DEMO-002' => 'Bima Demo',
        ];
        $preview = null;

        if ($request->isMethod('POST')) {
            $preview = $request->validate([
                'recipient_id' => ['bail', 'required', 'string', Rule::in(array_keys($recipients))],
                'amount' => ['bail', 'required', 'integer', 'regex:/\A[1-9][0-9]*\z/', 'max:'.PointsDemo::MAX_BALANCE],
            ], [
                'recipient_id.*' => 'Gunakan User ID dummy yang tersedia di formulir.',
                'amount.*' => 'Masukkan jumlah simulasi sebagai bilangan bulat antara 1 dan '.number_format(PointsDemo::MAX_BALANCE, 0, ',', '.').' DXP.',
            ]);
        }

        return view('dxp.p2p', [
            'recipients' => $recipients,
            'preview' => $preview,
            'history' => [
                ['date' => '2026-11-29 10:30:00', 'recipient_id' => 'DEMO-001', 'delta' => -25],
                ['date' => '2026-11-28 09:15:00', 'recipient_id' => 'DEMO-002', 'delta' => 40],
            ],
        ]);
    }

    public function operator()
    {
        return DB::transaction(function () {
            $accounts = PointsDemo::members()->orderBy('users.username')->get();
            $entries = DB::table('dxp_demo_entries as entries')
                ->join('dxp_demo_accounts as accounts', 'accounts.id', '=', 'entries.account_id')
                ->join('users', 'users.id', '=', 'accounts.user_id')
                ->select('entries.*', 'users.username')
                ->orderByDesc('entries.id')
                ->simplePaginate(15);

            return view('dxp.operator', [
                'accounts' => $accounts,
                'entries' => $entries,
                'requestId' => (string) Str::uuid(),
            ]);
        });
    }

    public function adjust(Request $request, PointsDemoLedger $ledger)
    {
        $input = $request->validate([
            'account_id' => ['bail', 'required', 'integer', 'regex:/\A[1-9][0-9]*\z/'],
            'action' => ['bail', 'required', 'string', Rule::in(['credit', 'debit'])],
            'amount' => ['bail', 'required', 'integer', 'regex:/\A[1-9][0-9]*\z/', 'max:'.PointsDemo::MAX_BALANCE],
            'reason' => ['bail', 'required', 'string', Rule::in(array_keys(PointsDemo::REASONS))],
            'request_id' => ['bail', 'required', 'uuid'],
        ], [
            'account_id.*' => 'Pilih akun dummy yang tersedia.',
            'action.*' => 'Pilih tindakan tambah atau kurangi.',
            'amount.*' => 'Masukkan jumlah DXP sebagai bilangan bulat antara 1 dan '.number_format(PointsDemo::MAX_BALANCE, 0, ',', '.').'.',
            'reason.*' => 'Pilih alasan penyesuaian DXP yang tersedia.',
            'request_id.*' => 'Permintaan tidak valid. Coba kirim ulang formulir.',
        ]);

        $delta = (int) $input['amount'] * ($input['action'] === 'debit' ? -1 : 1);
        try {
            $applied = $ledger->adjust($request->user('admin')->id, (int) $input['account_id'], $input['request_id'], $delta, $input['reason']);
        } catch (HttpException $error) {
            if ($request->expectsJson() || !in_array($error->getStatusCode(), [404, 409], true)) {
                throw $error;
            }

            return to_route('dxp.operator.index')->withErrors(['adjustment' => $error->getMessage()])
                ->withInput($request->only('account_id', 'action', 'amount', 'reason'));
        }

        return to_route('dxp.operator.index')->with('dxp_status', $applied
            ? 'Penyesuaian DXP telah tercatat.'
            : 'Permintaan ini sudah tercatat. Saldo DXP tidak berubah lagi.');
    }
}
