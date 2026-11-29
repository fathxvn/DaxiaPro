<?php

namespace App\Http\Middleware;

use App\Support\PointsDemo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePointsDemoAvailable
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(PointsDemo::enabled(), 404);

        return $next($request);
    }
}
