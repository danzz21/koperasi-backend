<x-filament-panels::page>
    @php($rp = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.'))
    <style>
        .pg-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.85rem}
        .pg-card,.pg-panel{background:#fff;border:1px solid #e5e7eb;border-radius:.9rem;box-shadow:0 2px 8px rgba(15,23,42,.04)}
        .pg-card{padding:1rem}.pg-card p{margin:0}.pg-label{color:#64748b;font-size:.68rem;font-weight:800;text-transform:uppercase}.pg-value{margin-top:.45rem!important;font-size:1.25rem;font-weight:850;color:#17211d}
        .pg-panel{overflow:hidden}.pg-head{padding:1rem;border-bottom:1px solid #edf1ef}.pg-title{margin:0;font-size:.95rem;font-weight:850;color:#17211d}.pg-copy{margin:.25rem 0 0;color:#64748b;font-size:.72rem}
        .pg-fields{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.85rem;padding:1rem}.pg-field{padding:.85rem;border:1px solid #e5e7eb;border-radius:.75rem;background:#f8faf9}.pg-field label{display:block;margin-bottom:.45rem;color:#334155;font-size:.72rem;font-weight:800}.pg-input{display:flex;align-items:center;gap:.5rem}.pg-input span{color:#64748b;font-size:.72rem}.pg-input input{width:100%;padding:.55rem .65rem;border:1px solid #cbd5e1;border-radius:.55rem;background:#fff;color:#17211d}.pg-hint{margin:.35rem 0 0;color:#94a3b8;font-size:.65rem}.pg-note{padding:.85rem 1rem;background:#fffbeb;color:#92400e;font-size:.72rem}
        .pg-table-wrap{overflow-x:auto}.pg-table{width:100%;border-collapse:collapse;font-size:.75rem}.pg-table th{padding:.7rem .85rem;background:#f8faf9;color:#64748b;text-align:left;text-transform:uppercase;font-size:.64rem}.pg-table td{padding:.72rem .85rem;border-top:1px solid #f1f5f3;color:#475569}
        @media(max-width:1050px){.pg-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.pg-fields{grid-template-columns:repeat(2,minmax(0,1fr))}}
        @media(max-width:600px){.pg-grid,.pg-fields{grid-template-columns:1fr}}
    </style>
    <div style="display:grid;gap:1.25rem">
        <section class="pg-grid">
            <article class="pg-card"><p class="pg-label">Total Transaksi</p><p class="pg-value">{{ number_format($stats['total']) }}</p></article>
            <article class="pg-card"><p class="pg-label">Berhasil Dibayar</p><p class="pg-value">{{ number_format($stats['paid']) }}</p></article>
            <article class="pg-card"><p class="pg-label">Volume Berhasil</p><p class="pg-value">{{ $rp($stats['volume']) }}</p></article>
            <article class="pg-card"><p class="pg-label">Biaya Admin Terkumpul</p><p class="pg-value">{{ $rp($stats['fees']) }}</p></article>
        </section>

        <section class="pg-panel">
            <form wire:submit="savePaymentFees">
                <header class="pg-head" style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap">
                    <div><h2 class="pg-title">Biaya per Metode Pembayaran</h2><p class="pg-copy">Biaya bawaan Xendit adalah batas minimum. Admin dapat menaikkan, tetapi tidak dapat menurunkan.</p></div>
                    <x-filament::button type="submit" icon="heroicon-o-check">Simpan Biaya</x-filament::button>
                </header>
                <div class="pg-fields">
                    @foreach($paymentFeeMethods as $method => $meta)
                        <div class="pg-field">
                            <label for="fee-{{ $method }}">{{ $meta['label'] }}</label>
                            <div class="pg-input">
                                @if($meta['unit'] !== '%')<span>Rp</span>@endif
                                <input id="fee-{{ $method }}" type="number"
                                    wire:model="paymentFees.{{ $method }}"
                                    min="{{ $meta['minimum'] }}"
                                    step="{{ $meta['type'] === 'percent' ? '0.01' : '1' }}">
                                @if($meta['unit'] === '%')<span>%</span>@endif
                            </div>
                            <p class="pg-hint">Minimum {{ $meta['type'] === 'percent' ? number_format($meta['minimum'], 2, ',', '.') . '%' : $rp($meta['minimum']) }}</p>
                            @error('paymentFees.'.$method)<p class="pg-hint" style="color:#be123c">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                </div>
                <div class="pg-note">Virtual Account: biaya tetap Rp4.000. QRIS: persentase 0,70% dihitung dari nominal transaksi.</div>
            </form>
        </section>

        <section class="pg-panel">
            <header class="pg-head"><h2 class="pg-title">Transaksi Terakhir</h2><p class="pg-copy">Status dan biaya admin payment gateway.</p></header>
            <div class="pg-table-wrap">
                <table class="pg-table">
                    <thead><tr><th>Order</th><th>Jenis</th><th>Metode</th><th style="text-align:right">Nominal</th><th style="text-align:right">Biaya Admin</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse($recentTransactions as $trx)
                            <tr><td>{{ $trx->order_id }}</td><td>{{ ucfirst($trx->jenis_pembayaran) }}</td><td>{{ strtoupper(str_replace('_', ' ', $trx->payment_method)) }}</td><td style="text-align:right">{{ $rp($trx->nominal) }}</td><td style="text-align:right">{{ $rp($trx->biaya_admin) }}</td><td>{{ ucfirst($trx->status) }}</td></tr>
                        @empty
                            <tr><td colspan="6" style="text-align:center;padding:1.5rem;color:#94a3b8">Belum ada transaksi payment gateway.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
