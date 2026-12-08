<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RedirectHomeGuests
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard('web')->guest() && Auth::guard('admin')->guest()) {
            return redirect()->route('user.login');
        }

        return $next($request);
    }
}
