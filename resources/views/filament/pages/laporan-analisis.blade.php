<x-filament-panels::page>
    @php($rp = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.'))

    <style>
        .ks-report-shell { display: grid; gap: 1.25rem; color: #17211d; }
        .ks-report-header { display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap; }
        .ks-report-heading { margin: 0; color: #064e3b; font-size: 1.45rem; line-height: 1.3; font-weight: 850; }
        .ks-report-description { margin: .35rem 0 0; color: #64748b; font-size: .82rem; }
        .ks-report-action { display: inline-flex; align-items: center; gap: .5rem; padding: .65rem .95rem; border-radius: .7rem; background: #047857; color: #fff !important; text-decoration: none; font-size: .78rem; font-weight: 750; box-shadow: 0 3px 9px rgba(4,120,87,.18); transition: background .2s, transform .2s; }
        .ks-report-action:hover { background: #065f46; transform: translateY(-1px); }
        .ks-report-alert { display: flex; align-items: flex-start; gap: .75rem; padding: 1rem 1.1rem; border: 1px solid #fcd34d; border-radius: .85rem; background: #fffbeb; color: #92400e; font-size: .8rem; line-height: 1.55; }
        .ks-report-alert strong { display: block; margin-bottom: .15rem; }
        .ks-report-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .85rem; }
        .ks-report-stat { min-width: 0; padding: 1rem; border: 1px solid #e8eeeb; border-radius: .9rem; background: #fff; box-shadow: 0 2px 8px rgba(15, 23, 42, .035); }
        .ks-report-stat-label { margin: 0; color: #64748b; font-size: .68rem; font-weight: 800; letter-spacing: .045em; text-transform: uppercase; }
        .ks-report-stat-value { margin: .55rem 0 0; color: #17211d; font-size: clamp(1.05rem, 1.5vw, 1.4rem); line-height: 1.25; font-weight: 850; overflow-wrap: anywhere; }
        .ks-report-stat-note { margin: .35rem 0 0; color: #94a3b8; font-size: .68rem; }
        .ks-report-balance { display: flex; align-items: center; justify-content: space-between; gap: .8rem; flex-wrap: wrap; padding: .85rem 1rem; border: 1px solid; border-radius: .8rem; font-size: .8rem; }
        .ks-report-balance-title { display: flex; align-items: center; gap: .55rem; font-weight: 800; }
        .ks-report-balance-ok { border-color: #a7f3d0; background: #ecfdf5; color: #047857; }
        .ks-report-balance-error { border-color: #fecaca; background: #fef2f2; color: #b91c1c; }
        .ks-report-columns { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: start; gap: 1rem; }
        .ks-report-stack { display: grid; gap: 1rem; }
        .ks-report-panel { min-width: 0; overflow: hidden; border: 1px solid #e7ece9; border-radius: .9rem; background: #fff; box-shadow: 0 2px 8px rgba(15, 23, 42, .035); }
        .ks-report-panel-head { display: flex; align-items: center; justify-content: space-between; gap: .75rem; padding: .9rem 1rem; border-bottom: 1px solid #edf1ef; }
        .ks-report-panel-title { margin: 0; color: #1f2937; font-size: .9rem; font-weight: 850; }
        .ks-report-panel-caption { margin: .2rem 0 0; color: #94a3b8; font-size: .68rem; }
        .ks-report-panel-total { color: #047857; font-size: .7rem; font-weight: 800; white-space: nowrap; }
        .ks-report-rows { padding: .15rem 1rem; }
        .ks-report-row { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; padding: .68rem 0; border-bottom: 1px solid #f1f5f3; font-size: .77rem; }
        .ks-report-row:last-child { border-bottom: 0; }
        .ks-report-account { min-width: 0; color: #475569; }
        .ks-report-code { display: inline-block; margin-right: .4rem; color: #94a3b8; font-size: .68rem; font-weight: 750; }
        .ks-report-amount { color: #1f2937; font-weight: 750; text-align: right; white-space: nowrap; }
        .ks-report-empty { margin: 0; padding: 1.2rem 1rem; color: #94a3b8; font-size: .76rem; text-align: center; }
        .ks-report-total-row { display: flex; justify-content: space-between; gap: .75rem; padding: .8rem 1rem; border-top: 1px solid #e7ece9; background: #f8faf9; color: #1f2937; font-size: .78rem; font-weight: 850; }
        .ks-report-subhead { padding: .55rem 1rem; background: #f8faf9; color: #64748b; font-size: .65rem; font-weight: 850; letter-spacing: .06em; text-transform: uppercase; }
        .ks-report-shu-total { background: #ecfdf5; color: #065f46; }
        .ks-report-table-wrap { overflow-x: auto; }
        .ks-report-table { width: 100%; border-collapse: collapse; text-align: left; font-size: .75rem; }
        .ks-report-table th { padding: .7rem .9rem; background: #f8faf9; color: #64748b; font-size: .64rem; font-weight: 850; letter-spacing: .05em; text-transform: uppercase; white-space: nowrap; }
        .ks-report-table td { padding: .72rem .9rem; border-top: 1px solid #f1f5f3; color: #475569; white-space: nowrap; }
        .ks-report-table tbody tr:hover { background: #f8fffb; }
        .ks-report-table .ks-report-amount { display: block; }
        @media (max-width: 1050px) {
            .ks-report-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 760px) {
            .ks-report-columns { grid-template-columns: 1fr; }
        }
        @media (max-width: 480px) {
            .ks-report-stats { grid-template-columns: 1fr; }
            .ks-report-stat { padding: .85rem; }
            .ks-report-row { font-size: .72rem; }
        }
    </style>

    <div class="ks-report-shell">
        <header class="ks-report-header">
            <div>
                <h2 class="ks-report-heading">Laporan Akuntansi {{ $year }}</h2>
                <p class="ks-report-description">Ringkasan posisi keuangan, hasil usaha, dan jurnal koperasi.</p>
            </div>
            <a href="{{ \App\Filament\Pages\AccountingJournal::getUrl() }}" class="ks-report-action">
                <span aria-hidden="true">＋</span>
                Buka Jurnal Akuntansi
            </a>
        </header>

        @unless ($report['saldo_awal_lengkap'])
            <div class="ks-report-alert">
                <span aria-hidden="true">⚠</span>
                <div>
                    <strong>Saldo awal belum dicatat</strong>
                    Angka laporan hanya mencakup transaksi yang sudah dijurnal. Catat saldo awal atau koreksi melalui Jurnal Akuntansi agar neraca mencakup saldo lama.
                </div>
            </div>
        @endunless

        <section class="ks-report-stats" aria-label="Ringkasan laporan">
            <article class="ks-report-stat">
                <p class="ks-report-stat-label">Total Aktiva</p>
                <p class="ks-report-stat-value">{{ $rp($report['total_aktiva']) }}</p>
                <p class="ks-report-stat-note">Aset koperasi</p>
            </article>
            <article class="ks-report-stat">
                <p class="ks-report-stat-label">Pasiva + Ekuitas</p>
                <p class="ks-report-stat-value">{{ $rp($report['total_pasiva_ekuitas']) }}</p>
                <p class="ks-report-stat-note">Kewajiban dan modal</p>
            </article>
            <article class="ks-report-stat">
                <p class="ks-report-stat-label">SHU Tahun {{ $year }}</p>
                <p class="ks-report-stat-value">{{ $rp($report['shu']) }}</p>
                <p class="ks-report-stat-note">Pendapatan dikurangi beban</p>
            </article>
            <article class="ks-report-stat">
                <p class="ks-report-stat-label">Jumlah Jurnal</p>
                <p class="ks-report-stat-value">{{ number_format($report['jurnal_count']) }}</p>
                <p class="ks-report-stat-note">Entri yang tercatat</p>
            </article>
        </section>

        <div class="ks-report-balance {{ abs($report['selisih_neraca']) < 0.01 ? 'ks-report-balance-ok' : 'ks-report-balance-error' }}">
            <span class="ks-report-balance-title">
                <span aria-hidden="true">{{ abs($report['selisih_neraca']) < 0.01 ? '✓' : '!' }}</span>
                Neraca {{ abs($report['selisih_neraca']) < 0.01 ? 'Seimbang' : 'Belum Seimbang' }}
            </span>
            <span>Selisih {{ $rp($report['selisih_neraca']) }}</span>
        </div>

        <section class="ks-report-columns" aria-label="Neraca">
            <article class="ks-report-panel">
                <header class="ks-report-panel-head">
                    <div>
                        <h3 class="ks-report-panel-title">Aktiva</h3>
                        <p class="ks-report-panel-caption">Aset yang dimiliki koperasi</p>
                    </div>
                    <span class="ks-report-panel-total">{{ $rp($report['total_aktiva']) }}</span>
                </header>
                <div class="ks-report-rows">
                    @forelse ($report['aktiva'] as $account)
                        <div class="ks-report-row">
                            <span class="ks-report-account"><span class="ks-report-code">{{ $account['kode'] }}</span>{{ $account['nama'] }}</span>
                            <span class="ks-report-amount">{{ $rp($account['saldo']) }}</span>
                        </div>
                    @empty
                        <p class="ks-report-empty">Belum ada saldo pada kelompok akun aktiva.</p>
                    @endforelse
                </div>
            </article>

            <div class="ks-report-stack">
                @foreach (['pasiva' => ['Pasiva', 'Kewajiban koperasi'], 'ekuitas' => ['Ekuitas', 'Modal dan hasil usaha kumulatif']] as $key => [$title, $caption])
                    <article class="ks-report-panel">
                        <header class="ks-report-panel-head">
                            <div>
                                <h3 class="ks-report-panel-title">{{ $title }}</h3>
                                <p class="ks-report-panel-caption">{{ $caption }}</p>
                            </div>
                        </header>
                        <div class="ks-report-rows">
                            @forelse ($report[$key] as $account)
                                <div class="ks-report-row">
                                    <span class="ks-report-account"><span class="ks-report-code">{{ $account['kode'] }}</span>{{ $account['nama'] }}</span>
                                    <span class="ks-report-amount">{{ $rp($account['saldo']) }}</span>
                                </div>
                            @empty
                                <p class="ks-report-empty">Belum ada saldo pada kelompok akun ini.</p>
                            @endforelse
                            @if ($key === 'ekuitas' && $report['laba_ditahan'] != 0)
                                <div class="ks-report-row">
                                    <span class="ks-report-account">Saldo hasil usaha kumulatif</span>
                                    <span class="ks-report-amount">{{ $rp($report['laba_ditahan']) }}</span>
                                </div>
                            @endif
                        </div>
                    </article>
                @endforeach

                <div class="ks-report-total-row">
                    <span>Total Pasiva + Ekuitas</span>
                    <span>{{ $rp($report['total_pasiva_ekuitas']) }}</span>
                </div>
            </div>
        </section>

        <section class="ks-report-panel">
            <header class="ks-report-panel-head">
                <div>
                    <h3 class="ks-report-panel-title">Perhitungan SHU {{ $year }}</h3>
                    <p class="ks-report-panel-caption">Rincian pendapatan dan beban tahun berjalan</p>
                </div>
                <span class="ks-report-panel-total">{{ $rp($report['shu']) }}</span>
            </header>
            @foreach (['pendapatan' => 'Pendapatan', 'beban' => 'Beban'] as $key => $title)
                <div class="ks-report-subhead">{{ $title }}</div>
                <div class="ks-report-rows">
                    @forelse ($report[$key] as $account)
                        <div class="ks-report-row">
                            <span class="ks-report-account"><span class="ks-report-code">{{ $account['kode'] }}</span>{{ $account['nama'] }}</span>
                            <span class="ks-report-amount">{{ $rp($account['saldo']) }}</span>
                        </div>
                    @empty
                        <p class="ks-report-empty">Belum ada jurnal {{ strtolower($title) }}.</p>
                    @endforelse
                </div>
            @endforeach
            <div class="ks-report-total-row ks-report-shu-total">
                <span>SHU Tahun {{ $year }}</span>
                <span>{{ $rp($report['shu']) }}</span>
            </div>
        </section>

        <section class="ks-report-panel">
            <header class="ks-report-panel-head">
                <div>
                    <h3 class="ks-report-panel-title">Ringkasan Bulanan</h3>
                    <p class="ks-report-panel-caption">Pemasukan dan pengeluaran berdasarkan jurnal pada periode berjalan</p>
                </div>
            </header>
            <div class="ks-report-table-wrap">
                <table class="ks-report-table">
                    <thead>
                        <tr>
                            <th>Bulan</th>
                            <th style="text-align:right;">Pemasukan</th>
                            <th style="text-align:right;">Pengeluaran</th>
                            <th style="text-align:right;">SHU</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['monthly'] as $month)
                            <tr>
                                <td>{{ $month['label'] }}</td>
                                <td><span class="ks-report-amount">{{ $rp($month['pemasukan']) }}</span></td>
                                <td><span class="ks-report-amount">{{ $rp($month['pengeluaran']) }}</span></td>
                                <td><span class="ks-report-amount">{{ $rp($month['pemasukan'] - $month['pengeluaran']) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
