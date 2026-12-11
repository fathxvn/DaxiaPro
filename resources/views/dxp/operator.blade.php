@extends('dxp.layout')

@section('title', 'Panel operator')

@section('content')
    <h1>Panel operator</h1>
    <section aria-labelledby="adjust-heading">
        <h2 id="adjust-heading">Penyesuaian poin dummy</h2>
        @if (session('dxp_status'))
            <p role="status">{{ session('dxp_status') }}</p>
        @endif
        @if ($errors->any())
            <ul id="dxp-adjust-errors" role="alert" tabindex="-1">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
            <script>
                document.getElementById('dxp-adjust-errors').focus();
            </script>
        @endif
        @if ($accounts->isEmpty())
            <p class="muted">Tidak ada akun dummy yang dapat disesuaikan.</p>
        @else
            @php($selectedAccount = old('account_id'))
            <form id="dxp-adjustment" method="post" action="{{ route('dxp.operator.adjust') }}">
                @csrf
                <input type="hidden" name="request_id" value="{{ $requestId }}">
                <label>Akun demo DXP
                    <select name="account_id" @error('account_id') aria-invalid="true" aria-describedby="dxp-adjust-errors" @enderror required>
                        <option value="">Pilih akun</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}" @selected((is_string($selectedAccount) || is_int($selectedAccount)) && (string) $selectedAccount === (string) $account->id)>
                                {{ $account->username }} · #{{ $account->id }} · {{ number_format($account->balance, 0, ',', '.') }} DXP
                            </option>
                        @endforeach
                    </select>
                </label>
                <label>Tindakan
                    <select name="action" @error('action') aria-invalid="true" aria-describedby="dxp-adjust-errors" @enderror required>
                        <option value="">Pilih tindakan</option>
                        <option value="credit" @selected(old('action') === 'credit')>Tambah</option>
                        <option value="debit" @selected(old('action') === 'debit')>Kurangi</option>
                    </select>
                </label>
                <label>Jumlah DXP
                    <input type="number" name="amount" min="1" max="{{ \App\Support\PointsDemo::MAX_BALANCE }}" step="1"
                        value="{{ is_scalar(old('amount')) ? old('amount') : '' }}"
                        aria-describedby="dxp-amount-help{{ $errors->has('amount') ? ' dxp-adjust-errors' : '' }}" @error('amount') aria-invalid="true" @enderror required>
                    <small id="dxp-amount-help" class="muted">Poin bulat, 1–{{ number_format(\App\Support\PointsDemo::MAX_BALANCE, 0, ',', '.') }} DXP.</small>
                </label>
                <label>Alasan
                    <select name="reason" @error('reason') aria-invalid="true" aria-describedby="dxp-adjust-errors" @enderror required>
                        <option value="">Pilih alasan</option>
                        @foreach (\App\Support\PointsDemo::REASONS as $value => $label)
                            <option value="{{ $value }}" @selected(old('reason') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit">Simpan penyesuaian</button>
            </form>
            <p id="dxp-pending" role="status" hidden>Menyimpan penyesuaian…</p>
            <script>
                const form = document.getElementById('dxp-adjustment');
                const submitButton = form.querySelector('button');
                const pending = document.getElementById('dxp-pending');
                form.addEventListener('submit', () => {
                    submitButton.disabled = true;
                    pending.hidden = false;
                });
                window.addEventListener('pageshow', () => {
                    submitButton.disabled = false;
                    pending.hidden = true;
                });
            </script>
        @endif
    </section>
    @include('dxp.history', ['operatorView' => true])
    <a href="{{ route('admin.dashboard') }}">Kembali ke dashboard admin</a>
@endsection
