<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\LaporanAnalisis;
use App\Models\User;
use App\Services\AccountingLedgerService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AccountingLedgerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_journal_requires_balanced_entries_and_is_idempotent(): void
    {
        $ledger = app(AccountingLedgerService::class);
        $before = $ledger->annual((int) now()->format('Y'));
        $reference = 'opening-'.bin2hex(random_bytes(6));
        $lines = [
            ['account' => '1000', 'debit' => 125000],
            ['account' => '3000', 'credit' => 125000],
        ];

        $ledger->post('test-opening', $reference, 'Saldo awal kas', $lines, now()->toDateString(), null, true);
        $ledger->post('test-opening', $reference, 'Saldo awal kas', $lines, now()->toDateString());

        $this->assertSame(2, DB::table('akuntansi')->where('referensi_tipe', 'test-opening')->where('referensi_id', $reference)->count());

        try {
            $ledger->post('test-unbalanced', 'bad-1', 'Jurnal tidak seimbang', [
                ['account' => '1000', 'debit' => 100],
                ['account' => '3000', 'credit' => 99],
            ]);
            $this->fail('Jurnal tidak seimbang harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('jurnal', $exception->errors());
        }

        $report = $ledger->annual((int) now()->format('Y'));
        $this->assertEqualsWithDelta(125000, $report['total_aktiva'] - $before['total_aktiva'], 0.01);
        $this->assertEqualsWithDelta(125000, $report['total_pasiva_ekuitas'] - $before['total_pasiva_ekuitas'], 0.01);
        $this->assertEqualsWithDelta(0, $report['selisih_neraca'] - $before['selisih_neraca'], 0.01);
        $this->assertTrue($report['saldo_awal_lengkap']);
    }

    public function test_manual_opening_entry_creates_balanced_debit_and_credit(): void
    {
        $admin = User::factory()->admin()->create();

        app(AccountingLedgerService::class)->recordAdminEntry([
            'tanggal' => now()->toDateString(),
            'akun_debit' => '1000',
            'akun_kredit' => '3000',
            'jumlah' => 45000,
            'keterangan' => 'Saldo awal kas',
            'saldo_awal' => true,
        ], (int) $admin->id);

        $this->assertDatabaseHas('akuntansi', [
            'kode_akun' => '1000',
            'debit' => 45000,
            'saldo_awal' => true,
        ]);
        $this->assertDatabaseHas('akuntansi', [
            'kode_akun' => '3000',
            'kredit' => 45000,
            'saldo_awal' => true,
        ]);
    }

    public function test_accounting_report_is_separate_from_main_dashboard(): void
    {
        $dashboard = new Dashboard;
        $dashboardData = $dashboard->getViewData();
        $reportData = (new LaporanAnalisis)->getViewData();

        $this->assertArrayNotHasKey('accounting', $dashboardData);
        $this->assertArrayHasKey('report', $reportData);
        $this->assertArrayHasKey('total_aktiva', $reportData['report']);
        $this->assertArrayHasKey('total_pasiva_ekuitas', $reportData['report']);
        $this->assertArrayHasKey('shu', $reportData['report']);
    }

    public function test_laporan_analisis_navigation_url_opens_its_own_page(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Filament::setCurrentPanel('admin');

        $navigationPath = parse_url(LaporanAnalisis::getNavigationUrl(), PHP_URL_PATH);
        $this->assertSame('/admin/laporan-analisis', $navigationPath);

        $this->get($navigationPath)
            ->assertOk()
            ->assertSee('Laporan Akuntansi')
            ->assertSee('.ks-report-stats', false)
            ->assertSee('ks-report-stats', false)
            ->assertSee('ks-report-columns', false);
    }

    public function test_custom_admin_sidebar_links_to_laporan_analisis_route(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/admin')
            ->assertOk()
            ->assertSee('href="/admin/laporan-analisis"', false);
    }
}
