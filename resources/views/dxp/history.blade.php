<section aria-labelledby="history-heading">
    <h2 id="history-heading">{{ $operatorView ? 'Riwayat audit' : 'Riwayat poin' }}</h2>
    @if ($entries->isEmpty())
        <p class="muted">{{ $entries->onFirstPage() ? 'Belum ada perubahan poin.' : 'Tidak ada catatan pada halaman ini.' }}</p>
    @else
        <div class="table-scroll" tabindex="0" role="region"
            aria-label="{{ $operatorView ? 'Tabel riwayat audit' : 'Tabel riwayat poin' }}">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Waktu (UTC)</th>
                        @if ($operatorView)
                            <th scope="col">Akun</th><th scope="col">ID operator</th>
                        @endif
                        <th scope="col">Arah</th>
                        <th scope="col">Perubahan</th><th scope="col">Saldo sesudah</th><th scope="col">Alasan</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($entries as $entry)
                        <tr>
                            <td>{{ $entry->created_at }}</td>
                            @if ($operatorView)
                                <td>{{ $entry->username ?: 'Akun demo' }} · #{{ $entry->account_id }}</td>
                                <td>{{ $entry->operator_admin_id }}</td>
                            @endif
                            <td>{{ $entry->delta < 0 ? 'Keluar' : 'Masuk' }}</td>
                            <td>{{ $entry->delta > 0 ? '+' : '' }}{{ number_format($entry->delta, 0, ',', '.') }} DXP</td>
                            <td>{{ number_format($entry->balance_after, 0, ',', '.') }} DXP</td>
                            <td>{{ \App\Support\PointsDemo::REASONS[$entry->reason] ?? $entry->reason }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if ($entries->hasPages())
        <nav class="navigation" aria-label="Halaman riwayat">
            @if ($entries->previousPageUrl())
                <a href="{{ $entries->previousPageUrl() }}">Sebelumnya</a>
            @endif
            @if ($entries->nextPageUrl())
                <a href="{{ $entries->nextPageUrl() }}">Berikutnya</a>
            @endif
        </nav>
    @endif
</section>
