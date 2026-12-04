@extends('dxp.layout')

@section('title', 'Simulasi transfer DXP')

@section('content')
    <h1>Simulasi transfer DXP</h1>

    @if ($preview)
        <section aria-labelledby="preview-heading">
            <h2 id="preview-heading">Konfirmasi simulasi</h2>
            <dl>
                <dt>Penerima</dt>
                <dd>{{ $recipients[$preview['recipient_id']] }} · {{ $preview['recipient_id'] }}</dd>
                <dt>Jumlah</dt>
                <dd>{{ number_format($preview['amount'], 0, ',', '.') }} DXP</dd>
            </dl>
            <p class="muted">Simulasi selesai pada tahap konfirmasi. Saldo dan riwayat tetap sama.</p>
        </section>
    @endif

    <section aria-labelledby="form-heading">
        <h2 id="form-heading">{{ $preview ? 'Ubah simulasi' : 'Data penerima dan jumlah' }}</h2>
        <p class="muted" id="recipient-help">User ID khusus simulasi: {{ implode(', ', array_keys($recipients)) }}.</p>

        @php
            $recipientId = old('recipient_id', $preview['recipient_id'] ?? '');
            $amount = old('amount', $preview['amount'] ?? '');
        @endphp
        <form method="post" action="{{ route('dxp.user.p2p') }}">
            @csrf
            <label>
                User ID penerima
                <input name="recipient_id" required maxlength="8" value="{{ is_scalar($recipientId) ? $recipientId : '' }}"
                    aria-describedby="recipient-help{{ $errors->has('recipient_id') ? ' recipient-error' : '' }}"
                    @error('recipient_id') aria-invalid="true" @enderror>
                @error('recipient_id') <span id="recipient-error" role="alert">{{ $message }}</span> @enderror
            </label>
            <label>
                Jumlah DXP
                <input name="amount" inputmode="numeric" required value="{{ is_scalar($amount) ? $amount : '' }}"
                    aria-describedby="amount-help{{ $errors->has('amount') ? ' amount-error' : '' }}"
                    @error('amount') aria-invalid="true" @enderror>
                <small id="amount-help" class="muted">Poin bulat, 1–{{ number_format(\App\Support\PointsDemo::MAX_BALANCE, 0, ',', '.') }} DXP.</small>
                @error('amount') <span id="amount-error" role="alert">{{ $message }}</span> @enderror
            </label>
            <button type="submit">Tinjau simulasi</button>
        </form>
    </section>

    <section aria-labelledby="history-heading">
        <h2 id="history-heading">Contoh riwayat simulasi</h2>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Waktu (UTC)</th>
                        <th scope="col">Arah</th>
                        <th scope="col">Pengirim atau penerima</th>
                        <th scope="col">Jumlah</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($history as $entry)
                        <tr>
                            <td>{{ $entry['date'] }}</td>
                            <td>{{ $entry['delta'] < 0 ? 'Keluar' : 'Masuk' }}</td>
                            <td>{{ $recipients[$entry['recipient_id']] }} · {{ $entry['recipient_id'] }}</td>
                            <td>{{ $entry['delta'] > 0 ? '+' : '' }}{{ number_format($entry['delta'], 0, ',', '.') }} DXP</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
    <a href="{{ route('dxp.user.index') }}">Kembali ke saldo DXP</a>
@endsection
