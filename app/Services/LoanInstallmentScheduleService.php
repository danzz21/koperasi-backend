<?php

namespace App\Services;

use App\Models\Pinjaman;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class LoanInstallmentScheduleService
{
    public function ensureForLoan(Pinjaman $loan, ?CarbonInterface $baseDate = null): void
    {
        DB::transaction(function () use ($loan, $baseDate): void {
            $lockedLoan = Pinjaman::query()->lockForUpdate()->findOrFail($loan->id);

            if (! in_array($lockedLoan->status, ['disetujui', 'aktif'], true) || (int) $lockedLoan->tenor < 1) {
                return;
            }

            $startDate = $baseDate
                ? Carbon::parse($baseDate)
                : Carbon::parse($lockedLoan->tgl_cair ?? $lockedLoan->tgl_persetujuan ?? $lockedLoan->created_at ?? now());
            $totalCents = (int) round((float) $lockedLoan->nominal * 100);
            $baseCents = intdiv($totalCents, (int) $lockedLoan->tenor);
            $remainder = $totalCents % (int) $lockedLoan->tenor;

            for ($number = 1; $number <= (int) $lockedLoan->tenor; $number++) {
                $alreadyExists = DB::table('cicilans')
                    ->where('id_pinjaman', $lockedLoan->id)
                    ->where('cicilan_ke', $number)
                    ->exists();

                if ($alreadyExists) {
                    continue;
                }

                $cents = $baseCents + ($number <= $remainder ? 1 : 0);

                DB::table('cicilans')->insert([
                    'id_pinjaman' => $lockedLoan->id,
                    'id_anggota' => $lockedLoan->id_anggota,
                    'cicilan_ke' => $number,
                    'nominal' => $cents / 100,
                    'tgl_tempo' => $startDate->copy()->addMonthsNoOverflow($number)->toDateString(),
                    'status' => 'belumbayar',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }
}
