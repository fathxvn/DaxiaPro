<?php

namespace App\Http\Middleware;

use App\Support\PointsDemo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AuthorizePointsDemo
{
    public function handle(Request $request, Closure $next, string $guard): Response
    {
        $operator = $guard === 'admin';
        $account = $request->user($guard);
        $otp = $operator ? 'admin_otp_verified' : 'user_otp_verified';
        $authorized = $account
            && !$request->session()->has('admin_impersonation')
            && $request->session()->get($otp) === true
            && PointsDemo::accepts($account)
            && ($operator
                ? DB::table('dxp_demo_operators')->where('admin_id', $account->id)->exists()
                : DB::table('dxp_demo_accounts')->where('user_id', $account->id)->exists());

        if (!$authorized && !$request->expectsJson()) {
            return response()->view('dxp.unauthorized', [], 403);
        }
        abort_unless($authorized, 403, 'Akses demonstrasi DXP ditolak.');

        return $next($request);
    }
}
