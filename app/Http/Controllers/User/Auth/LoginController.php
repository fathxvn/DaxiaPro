<?php

namespace App\Http\Controllers\User\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use App\Models\User;

class LoginController extends Controller
{
    //index
    public function index()
    {
        $page_title = "Sign In";
        $template = config('site.template');

        return view("templates.$template.blades.user.auth.login", compact('page_title', 'template'));
    }

    //login validate
    public function loginValidate(Request $request)
    {
        if (config('app.env') == 'sandbox') {
            return response()->json([
                'status' => 'error',
                'message' => __('Password login is disabled in sandbox mode.'),

            ], 401);
        }
        $google_recaptcha = getSetting('google_recaptcha');

        $rules = [
            'username' => ['required', 'string', 'min:3', 'max:191', 'regex:/\A[A-Za-z0-9_]+\z/'],
            'password' => 'required|string',
        ];
        if ($google_recaptcha === 'enabled') {
            $rules['g-recaptcha-response'] = 'required|captcha';
        }

        $validated = $request->validate($rules);
        $remember = $request->has('remember');

        // Attempt login
        if (Auth::attempt([
            'username' => $validated['username'],
            'password' => $validated['password'],
        ], $remember)) {

            // Prevent session fixation
            $user = Auth::user();
            $provider = $user->provider_name ?? 'email';
            $provider = strtolower($provider);

            // Password login is limited to password accounts.
            if ($provider !== 'email') {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json([
                    'status' => 'error',
                    'message' => __('This account is unavailable for password login.'),
                ], 422);
            }

            // Block banned / suspended accounts before going any further
            if ($user->status !== 'active') {
                $message = match ($user->status) {
                    'banned' => __('Your account has been banned. Please contact support.'),
                    'suspended' => __('Your account has been suspended. Please contact support.'),
                    default => __('Your account is not active. Please contact support.'),
                };

                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json([
                    'status' => 'error',
                    'message' => $message,
                ], 403);
            }

            $requiresOtp = getSetting('login_otp') === 'enabled';
            if ($requiresOtp && !$user->email) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json([
                    'status' => 'error',
                    'message' => __('This account has no email address for OTP verification. Please contact support.'),
                ], 403);
            }

            $request->session()->regenerate();
            $request->session()->forget(['user_otp_verified', 'login_otp_code', 'login_otp_expires_at']);

            if ($requiresOtp) {
                $otp_code = mt_rand(100000, 999999);
                session()->put('login_otp_code', $otp_code);
                session()->put('login_otp_expires_at', now()->addMinutes(15));

                $message = __('We detected a secure login attempt on your :site account. To continue, please use the verification code below:', ['site' => getSetting('site_name')]);
                $subject = __('Login verification OTP');
                sendOtpVerificationEmail($user->first_name, $user->email, $otp_code, $request->ip(), $request->userAgent(), $message, $subject);

                return response()->json([
                    'status' => 'success',
                    'message' => __('OTP sent to your email'),
                    'redirect' => route('user.login.otp')
                ]);
            }

            return response()->json([
                'status' => 'success',
                'message' => __('Login successful'),
                'redirect' => route('user.dashboard')
            ]);
        }

        // Login failed
        return response()->json([
            'status' => 'error',
            'message' => __('Invalid credentials')
        ], 422);
    }

    // OTP Page
    public function otp()
    {
        if (session()->has('user_otp_verified')) {
            return redirect()->route('user.dashboard');
        }

        $page_title = __('Login OTP');
        $template = config('site.template');
        $throttle = false;

        if (auth()->check()) {
            if (cache()->has('resend_throttle_' . auth()->id())) {
                $throttle = true;
            }
        }

        return view('templates.' . $template . '.blades.user.auth.otp', compact(
            'page_title',
            'template',
            'throttle'
        ));
    }

    // validate otp
    public function validateOtp(Request $request)
    {
        if (!Auth::user()?->email) {
            return response()->json([
                'status' => 'error',
                'message' => __('This account has no email address for OTP verification.'),
            ], 422);
        }

        $request->validate([
            'otp_code' => 'required|numeric',
        ]);

        if (!session()->has('login_otp_code')) {
            return response()->json([
                'status' => 'error',
                'message' => __('Session expired. Please login again.'),
                'redirect' => route('user.login')
            ], 422);
        }

        if (now()->greaterThan(session('login_otp_expires_at'))) {
            return response()->json([
                'status' => 'error',
                'message' => __('OTP has expired. Please resend.')
            ], 422);
        }

        $otp_code = (int) $request->otp_code;

        if ($otp_code == session('login_otp_code')) {
            session()->forget('login_otp_code');
            session()->forget('login_otp_expires_at');
            session()->put('user_otp_verified', true);
            session()->save();
            //redirect url
            $redirectUrl = session('user_redirect_url') ?? route('user.dashboard');
            session()->forget('user_redirect_url');
            return response()->json([
                'status' => 'success',
                'message' => __('Login successful.'),
                'redirect' => $redirectUrl
            ], 200);
        }

        return response()->json([
            'status' => 'error',
            'message' => __('Invalid OTP code.')
        ], 422);
    }

    // resend otp
    public function resendOtp(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => __('User not found.')
            ], 404);
        }

        if (!$user->email) {
            return response()->json([
                'status' => 'error',
                'message' => __('This account has no email address for OTP verification.'),
            ], 422);
        }

        // Throttle check (e.g., 1 minute)
        if (cache()->has('resend_throttle_' . $user->id)) {
            return response()->json([
                'status' => 'error',
                'message' => __('Please wait before requesting a new code')
            ], 422);
        }

        $otp_code = mt_rand(100000, 999999);

        session()->put('login_otp_code', $otp_code);
        session()->put('login_otp_expires_at', now()->addMinutes(15));

        $message = __('We detected a secure login attempt on your :site account. To continue, please use the verification code below:', ['site' => getSetting('site_name')]);
        $subject = __('Login verification OTP');
        sendOtpVerificationEmail($user->first_name, $user->email, $otp_code, $request->ip(), $request->userAgent(), $message, $subject);

        cache()->put('resend_throttle_' . $user->id, true, now()->addSeconds(60));


        return response()->json([
            'status' => 'success',
            'message' => __('Verification code resent successfully.')
        ], 200);
    }

    // logout
    public function logout(Request $request)
    {
        Auth::logout();
        session()->forget('user_otp_verified');
        if (config('app.env') === 'sandbox') {
            session()->forget('sandbox_user');
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->json([
            'status' => 'success',
            'message' => __('Logout successful.')
        ], 200);
    }

    // ─── Forgot Password ──────────────────────────────────────────────────────

    /**
     * Show the forgot password form.
     */
    public function forgotPassword()
    {
        $page_title = __('Forgot Password');
        $template = config('site.template');
        return view("templates.$template.blades.user.auth.passwords.email", compact('page_title', 'template'));
    }

    /**
     * Send OTP reset code to user's email.
     */
    public function sendResetCode(Request $request)
    {
        $google_recaptcha = getSetting('google_recaptcha');

        $rules = [
            'email' => 'required|email|exists:users,email',
        ];

        if ($google_recaptcha === 'enabled') {
            $rules['g-recaptcha-response'] = 'required|captcha';
        }

        $request->validate($rules);

        $user = User::where('email', $request->email)->first();

        $otp_code = mt_rand(100000, 999999);
        session()->put('user_password_reset_otp_code', $otp_code);
        session()->put('user_password_reset_email', $user->email);
        session()->put('user_password_reset_otp_expires_at', now()->addMinutes(15));

        $message = __('We received a request to reset your password. Use the verification code below to proceed:');
        $subject = __('Password Reset OTP');
        sendOtpVerificationEmail($user->first_name, $user->email, $otp_code, $request->ip(), $request->userAgent(), $message, $subject);

        return response()->json([
            'status' => 'success',
            'message' => __('OTP sent to your email'),
            'redirect' => route('user.forgot-password.otp')
        ]);
    }

    /**
     * Show OTP verification form for password reset.
     */
    public function resetOtp()
    {
        if (!session()->has('user_password_reset_otp_code')) {
            return redirect()->route('user.forgot-password');
        }

        $page_title = __('Verify OTP');
        $template = config('site.template');
        $throttle = false;

        return view("templates.$template.blades.user.auth.passwords.otp", compact('page_title', 'template', 'throttle'));
    }

    /**
     * Validate OTP for password reset.
     */
    public function validateResetOtp(Request $request)
    {
        $google_recaptcha = getSetting('google_recaptcha');

        $rules = ['otp_code' => 'required|numeric'];

        if ($google_recaptcha === 'enabled') {
            $rules['g-recaptcha-response'] = 'required|captcha';
        }

        $request->validate($rules);

        if (!session()->has('user_password_reset_otp_code')) {
            return response()->json([
                'status' => 'error',
                'message' => __('Session expired. Please try again.'),
                'redirect' => route('user.forgot-password')
            ], 422);
        }

        if (now()->greaterThan(session('user_password_reset_otp_expires_at'))) {
            return response()->json([
                'status' => 'error',
                'message' => __('OTP has expired. Please try again.')
            ], 422);
        }

        if ($request->otp_code == session('user_password_reset_otp_code')) {
            session()->put('user_password_reset_otp_verified', true);
            return response()->json([
                'status' => 'success',
                'message' => __('OTP verified successfully.'),
                'redirect' => route('user.reset-password')
            ], 200);
        }

        return response()->json([
            'status' => 'error',
            'message' => __('Invalid OTP code.')
        ], 422);
    }

    /**
     * Show the reset password form.
     */
    public function resetPasswordForm()
    {
        if (!session()->has('user_password_reset_otp_verified')) {
            return redirect()->route('user.forgot-password');
        }

        $page_title = __('Reset Password');
        $template = config('site.template');
        return view("templates.$template.blades.user.auth.passwords.reset", compact('page_title', 'template'));
    }

    /**
     * Update user password.
     */
    public function updatePassword(Request $request)
    {
        if (!session()->has('user_password_reset_otp_verified')) {
            return response()->json([
                'status' => 'error',
                'message' => __('Unauthorized. Please verify OTP first.'),
                'redirect' => route('user.forgot-password')
            ], 403);
        }

        $request->validate([
            'password' => 'required|min:8|confirmed',
        ]);

        $user = User::where('email', session('user_password_reset_email'))->first();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => __('User not found.')
            ], 404);
        }

        $user->password = Hash::make($request->password);
        $user->save();

        session()->forget([
            'user_password_reset_otp_code',
            'user_password_reset_email',
            'user_password_reset_otp_expires_at',
            'user_password_reset_otp_verified',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => __('Password updated successfully. You can now login.'),
            'redirect' => route('user.login')
        ], 200);
    }
}
