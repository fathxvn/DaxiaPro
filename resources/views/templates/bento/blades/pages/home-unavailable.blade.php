@extends('templates.bento.blades.layouts.front')

@section('content')
    <section class="container mx-auto px-4 pb-20 pt-40" aria-labelledby="home-title">
        <h1 id="home-title" class="text-4xl font-bold text-white">{{ getSetting('name', config('app.name')) }}</h1>
        <p class="mt-4 text-text-secondary" role="status">{{ __('Market data is temporarily unavailable.') }}</p>
        @guest
            <div class="mt-6 flex flex-wrap gap-5">
                <a class="font-semibold text-accent-primary" href="{{ route('user.login') }}">{{ __('Sign in') }}</a>
                <a class="font-semibold text-white" href="{{ route('user.register') }}">{{ __('Register') }}</a>
            </div>
        @endguest
    </section>
@endsection
