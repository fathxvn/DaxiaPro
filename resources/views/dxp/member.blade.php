@extends('dxp.layout')

@section('title', 'Poin saya')

@section('content')
    <h1>Poin saya</h1>
    <section aria-labelledby="balance-heading">
        <h2 id="balance-heading">Saldo poin</h2>
        <p class="balance">{{ number_format($account->balance, 0, ',', '.') }} DXP</p>
    </section>
    @include('dxp.history', ['operatorView' => false])
    <a href="{{ route('user.dashboard') }}">Kembali ke dashboard</a>
@endsection
