<?php

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

class Settings extends Page
{
    protected static ?string $title = 'Pengaturan Sistem';

    protected static ?string $navigationLabel = 'Pengaturan';

    protected static ?string $slug = 'pengaturan';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?int $navigationSort = 11;

    protected static string|UnitEnum|null $navigationGroup = 'Laporan & Sistem';

    protected string $view = 'filament.pages.settings';

    public function getViewData(): array
    {
        return [
            'databaseDriver' => DB::connection()->getDriverName(),
            'databaseName' => DB::connection()->getDatabaseName(),
            'phpVersion' => PHP_VERSION,
            'laravelVersion' => app()->version(),
            'environment' => app()->environment(),
        ];
    }

    public function clearApplicationCache(): void
    {
        Artisan::call('optimize:clear');

        Notification::make()
            ->success()
            ->title('Cache aplikasi dibersihkan')
            ->body('Konfigurasi, route, view, dan cache event telah diperbarui.')
            ->send();
    }

    public function downloadDatabaseBackup(): StreamedResponse
    {
        $tables = collect(Schema::getTableListing())
            ->filter(fn (string $table): bool => ! str_contains($table, 'sqlite_'))
            ->values();

        $filename = 'koperasi-backup-'.now()->format('Y-m-d-His').'.json';

        return response()->streamDownload(function () use ($tables): void {
            $payload = [];
            foreach ($tables as $table) {
                $payload[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
            }

            echo json_encode([
                'generated_at' => now()->toIso8601String(),
                'database' => DB::connection()->getDatabaseName(),
                'tables' => $payload,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }, $filename, ['Content-Type' => 'application/json']);
    }
}
