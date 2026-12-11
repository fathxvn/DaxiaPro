@extends('dxp.layout')

@section('title', 'Poin saya')

@section('content')
    <h1>Poin saya</h1>
    <section aria-labelledby="balance-heading">
        <h2 id="balance-heading">Saldo DXP</h2>
        <p class="balance">{{ number_format($account->balance, 0, ',', '.') }} DXP</p>
    </section>
    @include('dxp.history', ['operatorView' => false])
    <nav class="navigation" aria-label="Navigasi DXP">
        <a href="{{ route('dxp.user.p2p') }}">Simulasi transfer DXP</a>
        <a href="{{ route('user.dashboard') }}">Kembali ke dashboard</a>
    </nav>
@endsection
