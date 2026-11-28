<?php

namespace App\Support;

final class OfflineDevelopment
{
    public static function active(): bool
    {
        return app()->environment('local', 'testing') && config('app.offline_development') === true;
    }
}
