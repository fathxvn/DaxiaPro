<?php

namespace Tests\Smoke;

use App\Http\Controllers\User\Payments\NowpaymentController;
use App\Mail\EmailVerification;
use App\Mail\OtpVerificationEmail;
use App\Models\Admin;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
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
            ->assertSee('name="username"', false);
        $this->get(route('user.login'))->assertOk()
            ->assertSee('action="'.route('user.login.validate').'"', false)
            ->assertSee('name="username"', false);
        $this->get(route('user.account.profile'))->assertRedirect(route('user.login'));

        $registration = [
            'first_name' => 'Fixture',
            'last_name' => 'Member',
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ];
        $this->postJson(route('user.register-validate'), $registration)
            ->assertUnprocessable()->assertJsonValidationErrors('username');
        $this->postJson(route('user.register-validate'), $registration + ['username' => $username])
            ->assertOk()->assertJsonPath('status', 'success')->assertSessionHas('register_info.otp_id');
        $this->assertDatabaseMissing('users', ['username' => $username]);
        Mail::assertSent(EmailVerification::class, fn ($mail) => $mail->hasTo($email));

        $this->postJson(route('user.email-verification'), [
            'email' => $email,
            'otp_code' => cache()->get('otp_'.session('register_info.otp_id')),
        ])->assertOk()->assertJsonPath('status', 'success');
        $this->assertDatabaseHas('users', ['username' => $username, 'email' => $email, 'balance' => '0']);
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
        $this->get('/')->assertOk();
        $this->get(route('user.dashboard'))->assertOk()->assertSee('Exchange rates are temporarily unavailable.');
        $this->get(route('user.account.profile'))->assertOk()->assertSee($username);
        $this->get(route('user.transactions'))->assertOk();
        $this->get(route('admin.account.profile'))->assertRedirect(route('admin.login'));

        $this->postJson(route('user.logout'))->assertOk()->assertJsonPath('status', 'success');
        $this->assertGuest('web');
        $this->get(route('user.account.profile'))->assertRedirect(route('user.login'));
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
}
