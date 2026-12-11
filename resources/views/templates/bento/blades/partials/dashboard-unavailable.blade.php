@extends($layout)

@section('content')
    <section class="rounded-2xl border border-white/10 bg-secondary p-6 md:p-8" aria-labelledby="dashboard-title">
        <h1 id="dashboard-title" class="text-2xl font-bold text-white">{{ $page_title }}</h1>
        <p class="mt-3 text-text-secondary" role="status">{{ __('Exchange rates are temporarily unavailable. Dashboard metrics will be available when exchange rates return.') }}</p>
        @isset($balance)
            <dl class="mt-5">
                <dt class="text-text-secondary">{{ __('Wallet Balance') }}</dt>
                <dd class="text-xl font-bold text-white">{{ showAmount($balance) }}</dd>
            </dl>
        @endisset
        @isset($historyRoute)
            <a class="mt-5 inline-block font-semibold text-accent-primary" href="{{ route($historyRoute) }}">{{ __('View transaction history') }}</a>
        @endisset
    </section>
@endsection
