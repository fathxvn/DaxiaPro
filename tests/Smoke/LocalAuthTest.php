<?php

namespace Tests\Smoke;

use App\Http\Controllers\Front\HomeController;
use App\Http\Controllers\User\Payments\NowpaymentController;
use App\Mail\EmailVerification;
use App\Mail\OtpVerificationEmail;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

class LocalAuthTest extends LocalMysqlTestCase
{
    public function test_user_registration_username_login_and_logout(): void
    {
        Mail::fake();
        $username = 'local_user_'.Str::lower(Str::random(10));
        $email = $username.'@example.test';
        $password = Str::random(32);

        $this->get('/')->assertRedirect(route('user.login'));
        $this->head('/')->assertRedirect(route('user.login'));
        $this->get(route('user.register'))->assertOk()
            ->assertSee('action="'.route('user.register-validate').'"', false)
            ->assertSee('name="username"', false)
            ->assertDontSee('name="first_name"', false)
            ->assertDontSee('name="last_name"', false);
        $this->get(route('user.login'))->assertOk()
            ->assertSee('action="'.route('user.login.validate').'"', false)
            ->assertSee('name="username"', false);
        $this->get(route('user.account.profile'))->assertRedirect(route('user.login'));

        $registration = [
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ];
        $this->postJson(route('user.register-validate'), $registration)
            ->assertUnprocessable()->assertJsonValidationErrors('username');
        $this->postJson(route('user.register-validate'), [
            ...$registration, 'username' => $username, 'email' => null,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson(route('user.register-validate'), $registration + ['username' => $username])
            ->assertOk()->assertJsonPath('status', 'success')->assertSessionHas('register_info.otp_id');
        $this->assertDatabaseMissing('users', ['username' => $username]);
        Mail::assertSent(EmailVerification::class, fn ($mail) => $mail->hasTo($email));

        $otpKey = 'otp_'.session('register_info.otp_id');
        $otpCode = cache()->get($otpKey);
        $this->postJson(route('user.email-verification'), [
            'email' => 'other-'.$email,
            'otp_code' => $otpCode,
        ])->assertUnprocessable();
        $this->assertGuest('web');
        $this->postJson(route('user.email-verification'), [
            'email' => $email,
            'otp_code' => $otpCode,
        ])->assertOk()->assertJsonPath('status', 'success');
        $this->assertNull(cache()->get($otpKey));
        $this->assertDatabaseHas('users', [
            'username' => $username, 'email' => $email, 'first_name' => $username, 'last_name' => '', 'balance' => '0',
        ]);
        $this->assertAuthenticated('web');

        $this->postJson(route('user.logout'))->assertOk();
        $this->assertGuest('web');
        $this->postJson(route('user.register-validate'), [
            ...$registration, 'username' => $username, 'email' => 'duplicate-'.$email,
        ])->assertUnprocessable()->assertJsonValidationErrors('username');
        $this->postJson(route('user.login.validate'), ['password' => $password])
            ->assertUnprocessable()->assertJsonValidationErrors('username');
        $this->postJson(route('user.login.validate'), ['username' => $username, 'password' => 'invalid'])
            ->assertUnprocessable();
        $this->assertGuest('web');
        $guestSession = session()->getId();
        $this->postJson(route('user.login.validate'), ['username' => $username, 'password' => $password])
            ->assertOk()->assertJsonPath('redirect', route('user.login.otp'));
        $this->assertNotSame($guestSession, session()->getId());
        Mail::assertSent(OtpVerificationEmail::class, fn ($mail) => $mail->hasTo($email));
        $this->get(route('user.account.profile'))->assertRedirect(route('user.login.otp'));

        $this->postJson(route('user.login.otp.validate'), ['otp_code' => session('login_otp_code')])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->mock(HomeController::class)->shouldReceive('index')->once()->andReturn(response('Member homepage'));
        $this->get('/')->assertOk()->assertSee('Member homepage');
        $this->get(route('user.dashboard'))->assertOk()->assertSee('Exchange rates are temporarily unavailable.');
        $this->get(route('user.account.profile'))->assertOk()->assertSee($username);
        $this->get(route('user.transactions'))->assertOk();
        $this->get(route('admin.account.profile'))->assertRedirect(route('admin.login'));

        $this->postJson(route('user.logout'))->assertOk()->assertJsonPath('status', 'success');
        $this->assertGuest('web');
        $this->get(route('user.account.profile'))->assertRedirect(route('user.login'));
    }

    public function test_member_login_rejects_email_for_accounts_with_or_without_a_username(): void
    {
        Mail::fake();
        $password = Str::random(32);

        foreach ([null, '', 'named_member_'.Str::lower(Str::random(8))] as $username) {
            $member = $this->member($username, $password);

            $this->postJson(route('user.login.validate'), ['email' => $member->email, 'password' => $password])
                ->assertUnprocessable()->assertJsonValidationErrors('username');
            $this->postJson(route('user.login.validate'), ['username' => $member->email, 'password' => $password])
                ->assertUnprocessable()->assertJsonValidationErrors('username');
            $this->assertGuest('web');
            $this->assertDatabaseHas('users', ['id' => $member->id, 'username' => $username]);
        }

        Mail::assertNothingSent();
    }

    public function test_member_forms_and_routes_offer_only_password_authentication(): void
    {
        updateSetting('login_methods', [
            'google' => ['status' => 'enabled', 'name' => 'Google', 'icon' => ''],
        ]);
        $this->app->forgetInstance('website_settings');

        $this->get(route('user.login'))->assertOk()
            ->assertSee('name="username"', false)
            ->assertSee('name="password"', false)
            ->assertDontSee('name="email"', false)
            ->assertDontSee('Continue with Google');
        $this->get(route('user.register'))->assertOk()
            ->assertSee('name="email"', false)
            ->assertDontSee('Continue with Google');
        $this->assertFalse(Route::has('user.login.social'));
        $this->assertFalse(Route::has('user.login.social.callback'));
        $this->get('/login/google')->assertNotFound();
        $this->get('/login/google/callback')->assertNotFound();
    }

    public function test_password_recovery_still_uses_email_and_requires_the_reset_code(): void
    {
        Mail::fake();
        $password = Str::random(32);
        $nextPassword = Str::random(32);
        $member = $this->member('recover_'.Str::lower(Str::random(8)), $password);

        $this->get(route('user.forgot-password'))->assertOk()->assertSee('name="email"', false);
        $this->postJson(route('user.forgot-password.send'), ['email' => $member->email])
            ->assertOk()->assertJsonPath('redirect', route('user.forgot-password.otp'));
        $this->get(route('user.reset-password'))->assertRedirect(route('user.forgot-password'));
        $passwordUpdate = ['password' => $nextPassword, 'password_confirmation' => $nextPassword];
        $this->postJson(route('user.reset-password.update'), $passwordUpdate)->assertForbidden();
        $this->postJson(route('user.forgot-password.otp.validate'), ['otp_code' => 0])->assertUnprocessable();
        $this->postJson(route('user.forgot-password.otp.validate'), [
            'otp_code' => session('user_password_reset_otp_code'),
        ])->assertOk()->assertJsonPath('redirect', route('user.reset-password'));
        $this->postJson(route('user.reset-password.update'), $passwordUpdate)
            ->assertOk()->assertJsonPath('redirect', route('user.login'));
        $this->assertGuest('web');
        $this->postJson(route('user.login.validate'), ['username' => $member->username, 'password' => $password])
            ->assertUnprocessable();
        $this->postJson(route('user.login.validate'), ['username' => $member->username, 'password' => $nextPassword])
            ->assertOk()->assertJsonPath('redirect', route('user.login.otp'));
    }

    public function test_registration_handles_disabled_verification_and_legacy_pending_sessions(): void
    {
        Mail::fake();
        $email = 'register_'.Str::lower(Str::random(10)).'@example.test';
        $this->withSession(['register_info' => ['email' => $email, 'otp_id' => 'legacy-attempt']]);
        $this->postJson(route('user.email-verification'), ['email' => $email, 'otp_code' => 123456])
            ->assertUnprocessable();
        $this->get(route('user.register'))->assertOk()->assertSessionMissing('register_info');
        $this->assertDatabaseMissing('users', ['email' => $email]);

        updateSetting('email_verification', 'disabled');
        $this->app->forgetInstance('website_settings');
        $password = Str::random(32);
        $username = 'direct_'.Str::lower(Str::random(10));
        $this->postJson(route('user.register-validate'), [
            'username' => $username, 'email' => $email, 'password' => $password, 'password_confirmation' => $password,
        ])->assertOk()->assertJsonPath('redirect', route('user.dashboard'));
        $this->assertDatabaseHas('users', ['username' => $username, 'email' => $email]);
        $this->assertAuthenticated('web');
        Mail::assertNotSent(EmailVerification::class);
        $this->get(route('user.account.profile'))->assertRedirect(route('user.login.otp'));
    }

    public function test_admin_login_requires_the_admin_guard_and_otp(): void
    {
        Mail::fake();
        $username = 'local_admin_'.Str::lower(Str::random(10));
        $email = $username.'@example.test';
        $password = Str::random(32);
        Admin::create(['name' => 'Local Admin', 'username' => $username, 'email' => $email, 'password' => $password]);

        $this->get(route('admin.login'))->assertOk();
        $this->get(route('admin.account.profile'))->assertRedirect(route('admin.login'));
        $this->postJson(route('admin.login.validate'), ['login' => $username, 'password' => $password])
            ->assertOk()->assertJsonPath('redirect', route('admin.login.otp'));
        $this->assertGuest('web');
        $this->get(route('user.account.profile'))->assertRedirect(route('user.login'));
        $this->get(route('admin.account.profile'))->assertRedirect(route('admin.login.otp'));
        Mail::assertSent(OtpVerificationEmail::class, fn ($mail) => $mail->hasTo($email));

        $this->postJson(route('admin.login.otp.validate'), ['otp_code' => session('admin_login_otp_code')])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->mock(HomeController::class)->shouldReceive('index')->once()->andReturn(response('Admin homepage'));
        $this->get('/')->assertOk()->assertSee('Admin homepage');
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Exchange rates are temporarily unavailable.');
        $this->get(route('admin.account.profile'))->assertOk()->assertSee($username);

        $this->postJson(route('admin.logout'))->assertOk()->assertJsonPath('status', 'success');
        $this->assertGuest('admin');
        $this->get(route('admin.account.profile'))->assertRedirect(route('admin.login'));
    }

    public function test_offline_routes_stop_before_dispatching_workers_or_payments(): void
    {
        config(['dxp.demo_enabled' => false]);
        Artisan::shouldReceive('call')->never();
        $this->mock(NowpaymentController::class)->shouldReceive('onHold')->never();
        Http::fake([]);

        $this->get('/')->assertRedirect(route('user.login'));
        $this->get('/user/dxp')->assertNotFound();
        $this->get('/utils/cronjob')->assertNotFound();
        $this->get(route('user.trading.futures'))->assertNotFound();
        $this->postJson(route('api.v1.webhooks.nowpayments.deposit', ['transaction_reference' => 'local-test']))
            ->assertNotFound();
        Http::assertNothingSent();
    }

    private function member(?string $username, string $password): User
    {
        return User::create([
            'username' => $username,
            'email' => 'fixture_'.Str::lower(Str::random(10)).'@example.test',
            'first_name' => 'Fixture',
            'last_name' => 'Member',
            'password' => $password,
        ]);
    }
}
