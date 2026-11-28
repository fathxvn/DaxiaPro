<?php

namespace Database\Seeders;

use App\Models\MenuItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LocalBaselineSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment('local')
            || !config('app.offline_development')
            || config('database.default') !== 'mysql'
            || config('database.connections.mysql.host') !== 'mysql'
            || config('database.connections.mysql.username') !== 'daxiapro'
            || config('database.connections.mysql.url')
            || config('database.connections.mysql.unix_socket')
            || config('database.connections.mysql.database') !== 'daxiapro_dev'
            || DB::scalar('SELECT DATABASE()') !== 'daxiapro_dev') {
            throw new RuntimeException('The baseline fixture is only for the offline DaxiaPro development database.');
        }

        $notifications = config('site.settings_defaults.email_notification');
        foreach (array_keys($notifications['notifications']) as $name) {
            $notifications['notifications'][$name]['status'] = in_array($name, ['email_verification', 'otp_verification'], true)
                ? 'enabled' : 'disabled';
        }
        $notifications['email_queue'] = 'disabled';

        DB::transaction(function () use ($notifications) {
            foreach ([
                'name' => 'DaxiaPro Local',
                'site_name' => 'DaxiaPro Local',
                'email' => 'daxiapro@example.test',
                'favicon' => 'favicon.png',
                'email_verification' => 'enabled',
                'login_otp' => 'enabled',
                'google_recaptcha' => 'disabled',
                'require_strong_password' => 'disabled',
                'email_notification' => $notifications,
                'email_queue' => 'disabled',
                'login_methods' => ['email' => ['status' => 'enabled', 'name' => 'Email', 'icon' => '']],
                'welcome_bonus' => 0,
                'referral_bonus' => [],
                'currency' => 'USD',
                'currency_symbol' => '$',
                'decimal_places' => 2,
                'pagination' => 10,
                'regulatory_compliance' => ['regulators' => [], 'pdf_certificates' => []],
                'modules' => [],
            ] as $key => $value) {
                updateSetting($key, $value);
            }

            foreach ([
                ['user', 'Dashboard', 'user.dashboard'],
                ['user', 'Transactions', 'user.transactions'],
                ['user', 'Profile', 'user.account.profile'],
                ['admin', 'Profile', 'admin.account.profile'],
            ] as $order => [$type, $label, $route]) {
                MenuItem::updateOrCreate(
                    ['type' => $type, 'route_name' => $route, 'parent_id' => null],
                    ['label' => $label, 'sort_order' => $order, 'is_active' => true],
                );
            }
            MenuItem::where('route_name', 'admin.update.index')->update(['is_active' => false]);
        });

        Cache::forget('core_site_settings');
        Cache::forget('user_menu_items');
        Cache::forget('admin_menu_items');
    }
}
