@extends('templates.bento.blades.layouts.auth')

@section('content')
    <div class="space-y-6">
        {{-- Header --}}
        <div>
            <h3 class="text-2xl font-display font-bold text-white tracking-tight">
                {{ __('Welcome Back') }}
            </h3>
            <p class="text-text-secondary text-sm mt-1 mb-6">
                {{ __('Sign in to access your dashboard.') }}</p>
        </div>

        <div class="space-y-6">
            <form action="{{ route('user.login.validate') }}" method="POST" class="ajax-form space-y-4"
                data-action="redirect">
                @csrf

                {{-- Username --}}
                <div class="space-y-1.5">
                    <label for="username"
                        class="block text-xs font-mono font-medium text-text-secondary uppercase tracking-wider">{{ __('Username') }}</label>
                    <input type="text" name="username" id="username" autocomplete="username" maxlength="191"
                        class="w-full bg-primary-dark/50 border border-white/5 rounded-xl px-4 py-3 text-white placeholder-white/20 focus:outline-none focus:border-accent-primary focus:ring-1 focus:ring-accent-primary transition-all font-sans text-base"
                        placeholder="{{ __('Enter your username') }}" value="{{ old('username') }}" required autofocus>
                </div>

                {{-- Password --}}
                <div class="space-y-1.5">
                    <div class="flex items-center justify-between">
                        <label for="password"
                            class="block text-xs font-mono font-medium text-text-secondary uppercase tracking-wider">{{ __('Password') }}</label>
                        <a href="{{ route('user.forgot-password') }}"
                            class="text-xs text-accent-primary hover:text-accent-glow transition-colors font-medium">
                            {{ __('Forgot password?') }}
                        </a>
                    </div>
                    <input type="password" name="password" id="password"
                        class="w-full bg-primary-dark/50 border border-white/5 rounded-xl px-4 py-3 text-white placeholder-white/20 focus:outline-none focus:border-accent-primary focus:ring-1 focus:ring-accent-primary transition-all font-sans text-base"
                        placeholder="••••••••" autocomplete="current-password" required>
                </div>

                {{-- Remember Me --}}
                <div class="flex items-center">
                    <input id="remember" name="remember" type="checkbox"
                        class="h-4 w-4 bg-primary-dark border-white/10 rounded text-accent-primary focus:ring-accent-primary focus:ring-offset-0 transition-colors">
                    <label for="remember" class="ml-2 block text-sm text-text-secondary">
                        {{ __('Remember me') }}
                    </label>
                </div>

                {{-- Google Captcha --}}
                @if (getSetting('google_recaptcha') == 'enabled')
                    <div class="pt-2">
                        {!! NoCaptcha::display(['data-theme' => 'dark']) !!}
                        @error('g-recaptcha-response')
                            <span class="text-red-500 text-xs mt-1 block">{{ $message }}</span>
                        @enderror
                    </div>
                @endif

                {{-- Submit Button --}}
                <button type="submit"
                    class="w-full bg-gradient-to-r from-accent-primary to-accent-glow hover:from-accent-glow hover:to-accent-primary text-white font-bold py-3.5 px-4 rounded-xl shadow-lg shadow-accent-primary/20 transition-all duration-300 transform hover:-translate-y-0.5 relative overflow-hidden group cursor-pointer">
                    <span class="relative z-10">{{ __('Sign In') }}</span>
                    <div class="absolute inset-0 h-full w-full bg-white/20 group-hover:bg-transparent transition-colors">
                    </div>
                </button>
            </form>
        </div>

        {{-- Register Link --}}
        <div class="mt-6 text-center">
            <p class="text-sm text-text-secondary">
                {{ __("Don't have an account?") }}
                <a href="{{ route('user.register') }}"
                    class="font-bold text-white hover:text-accent-primary transition-colors ml-1">
                    {{ __('Sign Up') }}
                </a>
            </p>
        </div>
    </div>
@endsection

@section('scripts')
    {{-- if google Captcha is enabled --}}
    @if (getSetting('google_recaptcha') == 'enabled')
        {!! NoCaptcha::renderJs() !!}
    @endif
@endsection
