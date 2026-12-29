<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class FinancialReportService
{
    /**
     * @return array<string, mixed>
     */
    public function annual(int $year): array
    {
        $accounting = app(AccountingLedgerService::class)->annual($year);
        $accountBalance = function (string $code) use ($accounting): float {
            $account = collect($accounting['aktiva'])
                ->concat($accounting['pasiva'])
                ->concat($accounting['ekuitas'])
                ->concat($accounting['pendapatan'])
                ->concat($accounting['beban'])
                ->firstWhere('kode', $code);

            return (float) ($account['saldo'] ?? 0);
        };
        $totalIncome = $accounting['total_pendapatan'];
        $operationalExpenses = $accounting['total_beban'];
        $netIncome = $accounting['shu'];

        return [
            'tahun' => $year,
            'laba_rugi' => [
                'margin_murabahah' => $accountBalance('4000'),
                'shu_mudharabah' => $accountBalance('4100'),
                'pendapatan_ppob' => $accountBalance('4200'),
                'pendapatan_biaya_gateway' => $accountBalance('4300'),
                'total_pendapatan' => $totalIncome,
                'beban_operasional' => $operationalExpenses,
                'laba_bersih' => $netIncome,
            ],
            'neraca' => [
                'kas' => $accountBalance('1000'),
                'piutang' => $accountBalance('1100'),
                'total_aset' => $accounting['total_aktiva'],
                'kewajiban' => (float) $accounting['pasiva']->sum('saldo'),
                'ekuitas' => (float) $accounting['ekuitas']->sum('saldo') + $accounting['laba_ditahan'],
                'selisih' => $accounting['selisih_neraca'],
            ],
            'akuntansi' => $accounting,
            'simpanan_per_jenis' => DB::table('simpanans')->where('status', 'aktif')
                ->select('jenis', DB::raw('SUM(nominal) as total'), DB::raw('COUNT(*) as jumlah'))
                ->groupBy('jenis')->get(),
            'pembiayaan_per_akad' => DB::table('pinjamen')
                ->select(
                    'tipe',
                    DB::raw('COUNT(*) as jumlah'),
                    DB::raw('SUM(nominal) as total_nominal'),
                    DB::raw('SUM(sisa_pinjaman) as total_sisa'),
                )
                ->groupBy('tipe')->get(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function daily(string $date): array
    {
        $rows = DB::table('akuntansi')->whereDate('tanggal', $date)
            ->select('kelompok_akun')
            ->selectRaw('SUM(debit) as debit, SUM(kredit) as kredit, COUNT(DISTINCT journal_id) as journals')
            ->groupBy('kelompok_akun')->get()->keyBy('kelompok_akun');
        $income = (float) ($rows['pendapatan']->kredit ?? 0) - (float) ($rows['pendapatan']->debit ?? 0);
        $expenses = (float) ($rows['beban']->debit ?? 0) - (float) ($rows['beban']->kredit ?? 0);

        return [
            'tanggal' => $date,
            'total_masuk' => $income,
            'total_keluar' => $expenses,
            'selisih' => $income - $expenses,
            'jumlah_transaksi' => DB::table('akuntansi')->whereDate('tanggal', $date)->distinct('journal_id')->count('journal_id'),
            'rincian' => DB::table('akuntansi')->whereDate('tanggal', $date)
                ->select('kelompok_akun')
                ->selectRaw('SUM(debit) as debit, SUM(kredit) as kredit, COUNT(DISTINCT journal_id) as jumlah_transaksi')
                ->groupBy('kelompok_akun')->get(),
        ];
    }
}
