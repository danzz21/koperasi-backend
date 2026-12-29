<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountingLedgerService
{
    public const ACCOUNTS = [
        '1000' => ['name' => 'Kas dan Bank', 'group' => 'aktiva'],
        '1100' => ['name' => 'Piutang Pembiayaan', 'group' => 'aktiva'],
        '1200' => ['name' => 'Aset E-Wallet', 'group' => 'aktiva'],
        '2000' => ['name' => 'Simpanan Anggota', 'group' => 'pasiva'],
        '2100' => ['name' => 'Saldo E-Wallet Anggota', 'group' => 'pasiva'],
        '3000' => ['name' => 'Modal dan Saldo Awal', 'group' => 'ekuitas'],
        '4000' => ['name' => 'Pendapatan Margin Pembiayaan', 'group' => 'pendapatan'],
        '4100' => ['name' => 'Pendapatan Bagi Hasil', 'group' => 'pendapatan'],
        '4200' => ['name' => 'Pendapatan PPOB', 'group' => 'pendapatan'],
        '4300' => ['name' => 'Pendapatan Biaya Admin Gateway', 'group' => 'pendapatan'],
        '5000' => ['name' => 'Beban Operasional', 'group' => 'beban'],
        '5100' => ['name' => 'Beban PPOB / Mitra', 'group' => 'beban'],
        '5200' => ['name' => 'Beban Payment Gateway', 'group' => 'beban'],
    ];

    /**
     * @param  list<array{account: string, debit?: int|float, credit?: int|float}>  $lines
     */
    public function post(
        string $referenceType,
        string|int $referenceId,
        string $description,
        array $lines,
        ?string $date = null,
        ?int $createdBy = null,
        bool $opening = false,
    ): void {
        if (DB::table('akuntansi')->where('referensi_tipe', $referenceType)
            ->where('referensi_id', (string) $referenceId)->exists()) {
            return;
        }

        $debits = 0;
        $credits = 0;
        foreach ($lines as $line) {
            if (! isset(self::ACCOUNTS[$line['account']])) {
                throw ValidationException::withMessages(['akun' => 'Kode akun tidak valid.']);
            }

            $debit = (int) round((float) ($line['debit'] ?? 0) * 100);
            $credit = (int) round((float) ($line['credit'] ?? 0) * 100);
            if ($debit < 0 || $credit < 0 || ($debit > 0 && $credit > 0) || ($debit === 0 && $credit === 0)) {
                throw ValidationException::withMessages(['jurnal' => 'Setiap baris jurnal harus berisi debit atau kredit positif.']);
            }
            $debits += $debit;
            $credits += $credit;
        }

        if ($debits === 0 || $debits !== $credits) {
            throw ValidationException::withMessages(['jurnal' => 'Jurnal tidak seimbang. Total debit dan kredit harus sama.']);
        }

        DB::transaction(function () use ($referenceType, $referenceId, $description, $lines, $date, $createdBy, $opening): void {
            if (DB::table('akuntansi')->where('referensi_tipe', $referenceType)
                ->where('referensi_id', (string) $referenceId)->exists()) {
                return;
            }

            $journalId = (string) Str::uuid();
            $timestamp = now();
            foreach (array_values($lines) as $index => $line) {
                $account = self::ACCOUNTS[$line['account']];
                DB::table('akuntansi')->insert([
                    'journal_id' => $journalId,
                    'line_number' => $index + 1,
                    'tanggal' => $date ?? $timestamp->toDateString(),
                    'kode_akun' => $line['account'],
                    'nama_akun' => $account['name'],
                    'kelompok_akun' => $account['group'],
                    'keterangan' => $description,
                    'referensi_tipe' => $referenceType,
                    'referensi_id' => (string) $referenceId,
                    'debit' => $line['debit'] ?? 0,
                    'kredit' => $line['credit'] ?? 0,
                    'saldo_awal' => $opening,
                    'dibuat_oleh' => $createdBy,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            }
        });
    }

    public function recordAdminEntry(array $data, int $adminId): void
    {
        $amount = (float) $data['jumlah'];
        $debitAccount = (string) $data['akun_debit'];
        $creditAccount = (string) $data['akun_kredit'];
        if ($debitAccount === $creditAccount) {
            throw ValidationException::withMessages(['akun_kredit' => 'Akun debit dan kredit harus berbeda.']);
        }

        $this->post(
            $data['saldo_awal'] ? 'saldo_awal' : 'jurnal_manual',
            (string) Str::uuid(),
            $data['keterangan'],
            [
                ['account' => $debitAccount, 'debit' => $amount],
                ['account' => $creditAccount, 'credit' => $amount],
            ],
            $data['tanggal'],
            $adminId,
            (bool) $data['saldo_awal'],
        );
    }

    public function annual(int $year): array
    {
        $allBalances = DB::table('akuntansi')
            ->whereDate('tanggal', '<=', "{$year}-12-31")
            ->select('kode_akun', 'nama_akun', 'kelompok_akun')
            ->selectRaw('SUM(debit) as debit, SUM(kredit) as kredit')
            ->groupBy('kode_akun', 'nama_akun', 'kelompok_akun')
            ->get();

        $period = DB::table('akuntansi')
            ->whereYear('tanggal', $year)
            ->select('kode_akun', 'nama_akun', 'kelompok_akun')
            ->selectRaw('SUM(debit) as debit, SUM(kredit) as kredit')
            ->groupBy('kode_akun', 'nama_akun', 'kelompok_akun')
            ->get();

        $balances = $allBalances->map(fn ($row) => [
            'kode' => $row->kode_akun,
            'nama' => $row->nama_akun,
            'kelompok' => $row->kelompok_akun,
            'saldo' => in_array($row->kelompok_akun, ['aktiva', 'beban'], true)
                ? (float) $row->debit - (float) $row->kredit
                : (float) $row->kredit - (float) $row->debit,
        ]);
        $periodBalances = $period->map(fn ($row) => [
            'kode' => $row->kode_akun,
            'nama' => $row->nama_akun,
            'kelompok' => $row->kelompok_akun,
            'saldo' => in_array($row->kelompok_akun, ['aktiva', 'beban'], true)
                ? (float) $row->debit - (float) $row->kredit
                : (float) $row->kredit - (float) $row->debit,
        ]);

        $aktiva = $balances->where('kelompok', 'aktiva')->values();
        $pasiva = $balances->where('kelompok', 'pasiva')->values();
        $ekuitas = $balances->where('kelompok', 'ekuitas')->values();
        $pendapatan = $periodBalances->where('kelompok', 'pendapatan')->values();
        $beban = $periodBalances->where('kelompok', 'beban')->values();
        $shu = (float) $pendapatan->sum('saldo') - (float) $beban->sum('saldo');
        $totalAktiva = (float) $aktiva->sum('saldo');
        $totalPasiva = (float) $pasiva->sum('saldo');
        $totalEkuitas = (float) $ekuitas->sum('saldo');
        $labaDitahan = (float) $balances->whereIn('kelompok', ['pendapatan', 'beban'])->sum(
            fn ($row) => $row['kelompok'] === 'pendapatan' ? $row['saldo'] : -$row['saldo'],
        );
        $monthly = collect(range(1, 12))->map(function (int $month) use ($year): array {
            $rows = DB::table('akuntansi')->whereYear('tanggal', $year)->whereMonth('tanggal', $month)
                ->select('kelompok_akun')->selectRaw('SUM(debit) as debit, SUM(kredit) as kredit')
                ->groupBy('kelompok_akun')->get()->keyBy('kelompok_akun');

            $income = (float) ($rows['pendapatan']->kredit ?? 0) - (float) ($rows['pendapatan']->debit ?? 0);
            $expense = (float) ($rows['beban']->debit ?? 0) - (float) ($rows['beban']->kredit ?? 0);

            return [
                'label' => now()->setMonth($month)->translatedFormat('M'),
                'pemasukan' => $income,
                'pengeluaran' => $expense,
            ];
        });

        return [
            'tahun' => $year,
            'pendapatan' => $pendapatan,
            'beban' => $beban,
            'total_pendapatan' => (float) $pendapatan->sum('saldo'),
            'total_beban' => (float) $beban->sum('saldo'),
            'shu' => $shu,
            'aktiva' => $aktiva,
            'pasiva' => $pasiva,
            'ekuitas' => $ekuitas,
            'laba_ditahan' => $labaDitahan,
            'total_aktiva' => $totalAktiva,
            'total_pasiva_ekuitas' => $totalPasiva + $totalEkuitas + $labaDitahan,
            'selisih_neraca' => $totalAktiva - $totalPasiva - $totalEkuitas - $labaDitahan,
            'monthly' => $monthly->all(),
            'saldo_awal_lengkap' => DB::table('akuntansi')->where('saldo_awal', true)->exists(),
            'jurnal_count' => DB::table('akuntansi')->distinct('journal_id')->count('journal_id'),
        ];
    }
}
