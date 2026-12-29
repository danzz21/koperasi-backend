<?php

namespace App\Filament\Pages;

use App\Services\AccountingLedgerService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class AccountingJournal extends Page
{
    protected static ?string $navigationLabel = 'Jurnal Akuntansi';

    protected static ?string $title = 'Jurnal Akuntansi';

    protected static ?string $slug = 'jurnal-akuntansi';

    protected static string|UnitEnum|null $navigationGroup = 'Laporan & Sistem';

    protected static ?int $navigationSort = 9;

    protected string $view = 'filament.pages.accounting-journal';

    public $tanggal;

    public $akun_debit = '1000';

    public $akun_kredit = '3000';

    public $jumlah;

    public $keterangan;

    public $saldo_awal = true;

    public static function canAccess(): bool
    {
        return filament()->getCurrentPanel()?->getId() === 'admin'
            && in_array(auth()->user()?->role, ['admin', 'superadmin'], true);
    }

    public function mount(): void
    {
        $this->tanggal = now()->toDateString();
    }

    public function save(AccountingLedgerService $ledger): void
    {
        $data = $this->validate([
            'tanggal' => 'required|date',
            'akun_debit' => 'required|string|in:'.implode(',', array_keys(AccountingLedgerService::ACCOUNTS)),
            'akun_kredit' => 'required|string|in:'.implode(',', array_keys(AccountingLedgerService::ACCOUNTS)),
            'jumlah' => 'required|numeric|min:0.01|max:9999999999999',
            'keterangan' => 'required|string|max:500',
            'saldo_awal' => 'boolean',
        ]);
        $ledger->recordAdminEntry($data, (int) auth()->id());

        $this->reset(['jumlah', 'keterangan']);
        $this->tanggal = now()->toDateString();
        Notification::make()->title('Jurnal berhasil disimpan dan seimbang.')->success()->send();
    }

    protected function getViewData(): array
    {
        return [
            'accounts' => AccountingLedgerService::ACCOUNTS,
            'recentJournals' => DB::table('akuntansi')
                ->select('journal_id', 'tanggal', 'keterangan', 'referensi_tipe', 'referensi_id', 'saldo_awal')
                ->selectRaw('SUM(debit) as total_debit, SUM(kredit) as total_kredit')
                ->groupBy('journal_id', 'tanggal', 'keterangan', 'referensi_tipe', 'referensi_id', 'saldo_awal')
                ->orderByDesc('tanggal')->orderByDesc('journal_id')->limit(30)->get(),
        ];
    }
}
