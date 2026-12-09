<?php

namespace App\Http\Middleware;

use App\Support\OfflineDevelopment;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LimitOfflineDevelopmentRoutes
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!OfflineDevelopment::active()) {
            return $next($request);
        }

        abort_unless($request->routeIs(
            'home',
            'user.register',
            'user.register-validate',
            'user.email-verification',
            'user.resend-verification',
            'user.register-cancel',
            'user.login',
            'user.login.validate',
            'user.login.otp',
            'user.login.otp.validate',
            'user.login.resend-otp',
            'user.forgot-password',
            'user.forgot-password.send',
            'user.forgot-password.otp',
            'user.forgot-password.otp.validate',
            'user.reset-password',
            'user.reset-password.update',
            'user.logout',
            'user.dashboard',
            'user.account.profile',
            'user.transactions',
            'admin.login',
            'admin.login.validate',
            'admin.login.otp',
            'admin.login.otp.validate',
            'admin.login.otp.resend',
            'admin.logout',
            'admin.dashboard',
            'admin.account.profile',
            'admin.account.security',
            'dxp.user.index',
            'dxp.user.p2p',
            'dxp.operator.index',
            'dxp.operator.adjust',
        ), 404);

        return $next($request);
    }
}
