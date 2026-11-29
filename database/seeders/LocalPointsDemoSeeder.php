<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\User;
use App\Support\PointsDemo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class LocalPointsDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment('local') || !PointsDemo::enabled()) {
            throw new RuntimeException('Enable the points demo in the isolated local environment first.');
        }
        PointsDemo::verifyDatabase();

        $memberPassword = getenv('DXP_DEMO_MEMBER_PASSWORD');
        $operatorPassword = getenv('DXP_DEMO_OPERATOR_PASSWORD');
        foreach ([$memberPassword, $operatorPassword] as $password) {
            if ($password === false || strlen($password) < 16 || strlen($password) > 72) {
                throw new RuntimeException('Provide separate dummy account passwords of 16–72 bytes.');
            }
        }
        if ($memberPassword === $operatorPassword) {
            throw new RuntimeException('Use different passwords for member and operator fixtures.');
        }

        $suffix = Str::lower(Str::random(12));
        $member = PointsDemo::MEMBER_PREFIX.$suffix;
        $operator = PointsDemo::OPERATOR_PREFIX.$suffix;

        DB::transaction(function () use ($member, $operator, $memberPassword, $operatorPassword) {
            $user = User::create([
                'first_name' => 'DXP',
                'last_name' => 'Demo',
                'username' => $member,
                'email' => $member.'@'.PointsDemo::DOMAIN,
                'password' => $memberPassword,
            ]);
            $admin = Admin::create([
                'name' => 'DXP Demo Operator',
                'username' => $operator,
                'email' => $operator.'@'.PointsDemo::DOMAIN,
                'password' => $operatorPassword,
            ]);

            DB::table('dxp_demo_accounts')->insert(['user_id' => $user->id]);
            DB::table('dxp_demo_operators')->insert(['admin_id' => $admin->id]);
        });

        $this->command?->info("Member username: $member");
        $this->command?->info("Operator username: $operator");
    }
}
