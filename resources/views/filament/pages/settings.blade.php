<x-filament-panels::page>
    <style>
        .st-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:1rem}.st-card{background:#fff;border:1px solid #e5e7eb;border-radius:.9rem;padding:1.1rem;box-shadow:0 2px 8px rgba(15,23,42,.04)}.st-title{margin:0;color:#17211d;font-size:.95rem;font-weight:850}.st-copy{margin:.35rem 0 1rem;color:#64748b;font-size:.76rem;line-height:1.55}.st-actions{display:flex;gap:.65rem;flex-wrap:wrap}.st-info{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.7rem}.st-info div{padding:.7rem;background:#f8faf9;border:1px solid #edf1ef;border-radius:.65rem}.st-info dt{color:#94a3b8;font-size:.64rem;font-weight:800;text-transform:uppercase}.st-info dd{margin:.25rem 0 0;color:#334155;font-size:.76rem;font-weight:750;word-break:break-word}
        @media(max-width:700px){.st-grid,.st-info{grid-template-columns:1fr}}
    </style>
    <div class="st-grid">
        <section class="st-card">
            <h2 class="st-title">Backup Data</h2>
            <p class="st-copy">Unduh salinan seluruh tabel database dalam format JSON. File dapat disimpan aman dan digunakan sebagai audit atau pemulihan data manual.</p>
            <div class="st-actions">
                <x-filament::button icon="heroicon-o-arrow-down-tray" wire:click="downloadDatabaseBackup">Unduh Backup Database</x-filament::button>
            </div>
        </section>
        <section class="st-card">
            <h2 class="st-title">Pemeliharaan Sistem</h2>
            <p class="st-copy">Bersihkan cache konfigurasi, route, view, dan event setelah perubahan konfigurasi atau deployment.</p>
            <div class="st-actions">
                <x-filament::button color="warning" icon="heroicon-o-arrow-path" wire:confirm="Bersihkan seluruh cache aplikasi?" wire:click="clearApplicationCache">Bersihkan Cache</x-filament::button>
            </div>
        </section>
        <section class="st-card" style="grid-column:1/-1">
            <h2 class="st-title">Informasi Sistem</h2>
            <p class="st-copy">Informasi runtime yang digunakan aplikasi saat ini.</p>
            <dl class="st-info">
                <div><dt>Lingkungan</dt><dd>{{ ucfirst($environment) }}</dd></div>
                <div><dt>Database</dt><dd>{{ ucfirst($databaseDriver) }} · {{ $databaseName }}</dd></div>
                <div><dt>PHP</dt><dd>{{ $phpVersion }}</dd></div>
                <div><dt>Laravel</dt><dd>{{ $laravelVersion }}</dd></div>
            </dl>
        </section>
    </div>
</x-filament-panels::page>
