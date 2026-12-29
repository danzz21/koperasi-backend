<?php

namespace App\Filament\Pages;

use App\Services\AccountingLedgerService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class LaporanAnalisis extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Laporan & Analisis';

    protected static ?string $title = 'Laporan & Analisis';

    protected static ?string $slug = 'laporan-analisis';

    protected static ?int $navigationSort = 10;

    protected static string|UnitEnum|null $navigationGroup = 'Laporan & Sistem';

    protected string $view = 'filament.pages.laporan-analisis';

    public static function getNavigationUrl(): string
    {
        return static::getUrl(panel: 'admin');
    }

    public function getViewData(): array
    {
        $year = now()->year;
        $report = app(AccountingLedgerService::class)->annual($year);

        return compact('year', 'report');
    }
}
