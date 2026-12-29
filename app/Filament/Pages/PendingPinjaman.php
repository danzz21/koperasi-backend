<?php

namespace App\Filament\Pages;

use App\Services\PendingApprovalActions;
use App\Support\PendingApprovals;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Pengajuan pinjaman (akad) yang menunggu persetujuan admin.
 * Diakses dari kartu "Pengajuan Pinjaman" di dashboard admin.
 */
class PendingPinjaman extends PendingApprovalsPage
{
    protected static bool $shouldRegisterNavigation = true;

    protected static ?string $title = 'Daftar Pengajuan Pinjaman Pending';

    protected static ?string $navigationLabel = 'Pinjaman Pending';

    protected static ?string $slug = 'pending/pinjaman';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static UnitEnum|string|null $navigationGroup = 'Manajemen Koperasi';

    protected static ?int $navigationSort = 3;

    public static function pendingType(): string
    {
        return PendingApprovalActions::PINJAMAN;
    }

    public static function pendingQuery(): Builder
    {
        return PendingApprovals::pinjaman()->with('anggota');
    }

    public function getSubheading(): ?string
    {
        return 'Periksa pengajuan pembiayaan anggota sebelum menyetujui akad.';
    }

    protected function columns(): array
    {
        return [
            TextColumn::make('anggota.nama_lengkap')
                ->label('Nama Anggota')
                ->searchable()
                ->sortable()
                ->weight('bold')
                ->description(fn ($record): string => (string) $record->anggota?->email)
                ->icon('heroicon-m-user')
                ->iconColor('gray'),

            TextColumn::make('anggota.nomor_hp')
                ->label('No. HP')
                ->searchable()
                ->copyable()
                ->icon('heroicon-m-phone')
                ->iconColor('gray'),

            TextColumn::make('tipe')
                ->label('Akad')
                ->badge()
                ->formatStateUsing(fn (string $state): string => strtoupper($state))
                ->color(fn (string $state): string => match ($state) {
                    'qard' => 'info',
                    'murabahah' => 'primary',
                    'mudharabah' => 'warning',
                    default => 'gray',
                }),

            TextColumn::make('nominal')
                ->label('Nominal')
                ->money('IDR', locale: 'id')
                ->sortable()
                ->weight('bold')
                ->color('success'),

            TextColumn::make('tenor')
                ->label('Tenor')
                ->suffix(' bulan')
                ->sortable(),

            TextColumn::make('angsuran')
                ->label('Angsuran')
                ->money('IDR', locale: 'id')
                ->placeholder('—'),

            TextColumn::make('bunga_per_bulan')
                ->label('Margin/Bunga Bulanan')
                ->suffix('%')
                ->placeholder('—'),

            TextColumn::make('keterangan')
                ->label('Keterangan')
                ->placeholder('—')
                ->wrap()
                ->limit(80),

            TextColumn::make('created_at')
                ->label('Tgl Pengajuan')
                ->date('d M Y H:i')
                ->sortable()
                ->icon('heroicon-m-calendar-days')
                ->iconColor('gray'),
        ];
    }
}
