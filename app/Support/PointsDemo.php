<?php

namespace App\Support;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PointsDemo
{
    public const MAX_BALANCE = 10_000;

    public const DOMAIN = 'dxp-demo.example.test';

    public const MEMBER_PREFIX = 'dxp_demo_member_';

    public const OPERATOR_PREFIX = 'dxp_demo_operator_';

    public const REASONS = [
        'scenario' => 'Uji skenario',
        'correction' => 'Koreksi demonstrasi',
    ];

    public static function enabled(): bool
    {
        return config('dxp.demo_enabled') === true && self::isolatedDatabase();
    }

    private static function isolatedDatabase(): bool
    {
        $mysql = config('database.connections.mysql');

        return OfflineDevelopment::active()
            && config('database.default') === 'mysql'
            && $mysql['host'] === 'mysql'
            && $mysql['port'] == 3306
            && $mysql['database'] === 'daxiapro_dev'
            && $mysql['username'] === 'daxiapro'
            && empty($mysql['url'])
            && empty($mysql['unix_socket']);
    }

    public static function verifyDatabase(): void
    {
        if (!self::isolatedDatabase() || DB::scalar('SELECT DATABASE()') !== 'daxiapro_dev') {
            throw new RuntimeException('DXP demo requires the isolated DaxiaPro MySQL database.');
        }
    }

    public static function accepts(User|Admin $account): bool
    {
        $username = $account->getRawOriginal('username');
        $prefix = $account instanceof Admin ? self::OPERATOR_PREFIX : self::MEMBER_PREFIX;
        $active = $account instanceof Admin ? '1' : 'active';

        return is_string($username)
            && str_starts_with($username, $prefix)
            && $account->getRawOriginal('email') === $username.'@'.self::DOMAIN
            && (string) $account->getRawOriginal('status') === $active;
    }

    public static function members(): Builder
    {
        return DB::table('dxp_demo_accounts as accounts')
            ->join('users', 'users.id', '=', 'accounts.user_id')
            ->where('users.status', 'active')
            ->whereRaw("BINARY LEFT(users.username, ?) = BINARY ?", [strlen(self::MEMBER_PREFIX), self::MEMBER_PREFIX])
            ->whereRaw("BINARY users.email = BINARY CONCAT(users.username, ?)", ['@'.self::DOMAIN])
            ->select('accounts.id', 'accounts.balance', 'users.username');
    }
}
