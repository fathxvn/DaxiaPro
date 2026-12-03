<?php

namespace App\Http\Controllers;

use App\Services\PointsDemoLedger;
use App\Support\PointsDemo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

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
            'account_id' => ['required', 'integer', 'min:1'],
            'action' => ['required', Rule::in(['credit', 'debit'])],
            'amount' => ['bail', 'required', 'integer', 'regex:/\A[1-9][0-9]*\z/', 'max:'.PointsDemo::MAX_BALANCE],
            'reason' => ['required', Rule::in(array_keys(PointsDemo::REASONS))],
            'request_id' => ['required', 'uuid'],
        ]);

        $delta = (int) $input['amount'] * ($input['action'] === 'debit' ? -1 : 1);
        $ledger->adjust($request->user('admin')->id, (int) $input['account_id'], strtolower($input['request_id']), $delta, $input['reason']);

        return to_route('dxp.operator.index')->with('dxp_status', 'Penyesuaian DXP telah tercatat.');
    }
}
