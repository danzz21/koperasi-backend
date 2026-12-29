<?php

namespace App\Services;

use App\Models\Simpanan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SimpananPokokPlanService
{
    public const TARGET = 500000;

    public const TENORS = [1, 2, 3, 5, 10];

    public function summary(User $user): array
    {
        $plan = DB::table('simpanan_pokok_plans')->where('id_anggota', $user->id)->first();
        $legacyPaid = (float) DB::table('simpanans')
            ->where('id_anggota', $user->id)
            ->where('jenis', 'pokok')
            ->whereNull('pokok_plan_id')
            ->where('status', 'aktif')
            ->sum('nominal');

        if (! $plan && $legacyPaid >= self::TARGET) {
            return [
                'tenor' => null,
                'target_nominal' => self::TARGET,
                'jumlah_terbayar' => $legacyPaid,
                'cicilan_lunas' => null,
                'jumlah_cicilan' => null,
                'cicilan_berikutnya' => 0,
                'status' => 'lunas',
                'terkunci' => false,
                'ada_rencana' => false,
                'menunggu_pembayaran' => false,
            ];
        }

        $paid = $plan
            ? (float) DB::table('simpanans')->where('pokok_plan_id', $plan->id)
                ->where('status', 'aktif')->sum('nominal')
            : $legacyPaid;
        $paidInstallments = (int) ($plan->cicilan_lunas ?? 0);
        $nextAmount = $plan && $plan->status !== 'lunas'
            ? $this->installmentAmount((int) $plan->tenor, $paidInstallments + 1)
            : 0;
        $hasPending = $plan && DB::table('simpanans')
            ->where('pokok_plan_id', $plan->id)
            ->where('status', 'tidak_aktif')
            ->exists();
        $isComplete = $plan?->status === 'lunas' || $paid >= self::TARGET;

        return [
            'tenor' => $plan ? (int) $plan->tenor : null,
            'target_nominal' => (float) ($plan->target_nominal ?? self::TARGET),
            'jumlah_terbayar' => $paid,
            'cicilan_lunas' => $paidInstallments,
            'jumlah_cicilan' => $plan ? (int) $plan->tenor : null,
            'cicilan_berikutnya' => $nextAmount,
            'status' => $isComplete ? 'lunas' : ($plan?->status ?? 'belum_mulai'),
            'terkunci' => ! $isComplete,
            'ada_rencana' => (bool) $plan,
            'menunggu_pembayaran' => (bool) $hasPending,
        ];
    }

    public function createPlan(User $user, int $tenor): array
    {
        if (! in_array($tenor, self::TENORS, true)) {
            throw ValidationException::withMessages([
                'tenor' => 'Pilih tenor yang tersedia: 1, 2, 3, 5, atau 10 bulan.',
            ]);
        }

        return DB::transaction(function () use ($user, $tenor): array {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $existing = DB::table('simpanan_pokok_plans')->where('id_anggota', $user->id)->first();
            if ($existing) {
                if ((int) $existing->tenor !== $tenor && (int) $existing->cicilan_lunas === 0) {
                    $hasPendingContribution = DB::table('simpanans')
                        ->where('pokok_plan_id', $existing->id)
                        ->where('status', 'tidak_aktif')
                        ->exists();
                    if ($hasPendingContribution) {
                        throw ValidationException::withMessages([
                            'tenor' => 'Tenor tidak dapat diubah saat cicilan pertama sedang menunggu pembayaran.',
                        ]);
                    }

                    DB::table('simpanan_pokok_plans')->where('id', $existing->id)->update([
                        'tenor' => $tenor,
                        'updated_at' => now(),
                    ]);
                } elseif ((int) $existing->tenor !== $tenor) {
                    throw ValidationException::withMessages([
                        'tenor' => 'Tenor tidak dapat diubah setelah pembayaran pertama.',
                    ]);
                }

                return $this->summary($user);
            }

            $legacyPaid = (float) DB::table('simpanans')
                ->where('id_anggota', $user->id)
                ->where('jenis', 'pokok')
                ->where('status', 'aktif')
                ->sum('nominal');
            if ($legacyPaid >= self::TARGET) {
                return $this->summary($user);
            }
            if ($legacyPaid > 0) {
                throw ValidationException::withMessages([
                    'simpanan_pokok' => 'Ada simpanan pokok lama yang belum mencapai Rp500.000. Hubungi pengurus untuk menyelaraskan saldo.',
                ]);
            }

            DB::table('simpanan_pokok_plans')->insert([
                'id_anggota' => $user->id,
                'tenor' => $tenor,
                'target_nominal' => self::TARGET,
                'status' => 'aktif',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $this->summary($user);
        });
    }

    public function nextContribution(User $user): array
    {
        $plan = DB::table('simpanan_pokok_plans')
            ->where('id_anggota', $user->id)
            ->lockForUpdate()
            ->first();

        if (! $plan || $plan->status === 'lunas') {
            throw ValidationException::withMessages([
                'simpanan_pokok' => 'Rencana Simpanan Pokok belum tersedia atau sudah lunas.',
            ]);
        }

        $installmentNumber = (int) $plan->cicilan_lunas + 1;
        $amount = $this->installmentAmount((int) $plan->tenor, $installmentNumber);
        $existingPending = DB::table('simpanans')
            ->where('pokok_plan_id', $plan->id)
            ->where('pokok_cicilan_ke', $installmentNumber)
            ->where('status', 'tidak_aktif')
            ->exists();

        if ($existingPending) {
            throw ValidationException::withMessages([
                'simpanan_pokok' => 'Pembayaran cicilan saat ini masih menunggu konfirmasi.',
            ]);
        }

        return [
            'plan_id' => (int) $plan->id,
            'cicilan_ke' => $installmentNumber,
            'nominal' => $amount,
            'tenor' => (int) $plan->tenor,
        ];
    }

    public function registerContribution(Simpanan $saving): void
    {
        if (! $saving->pokok_plan_id || ! $saving->pokok_cicilan_ke) {
            return;
        }

        DB::transaction(function () use ($saving): void {
            $plan = DB::table('simpanan_pokok_plans')
                ->where('id', $saving->pokok_plan_id)
                ->lockForUpdate()
                ->first();
            if (! $plan) {
                throw ValidationException::withMessages([
                    'simpanan_pokok' => 'Rencana Simpanan Pokok tidak ditemukan.',
                ]);
            }

            $number = (int) $saving->pokok_cicilan_ke;
            if ((int) $plan->cicilan_lunas >= $number) {
                return;
            }
            if ((int) $plan->cicilan_lunas + 1 !== $number) {
                throw ValidationException::withMessages([
                    'simpanan_pokok' => 'Urutan cicilan Simpanan Pokok tidak valid.',
                ]);
            }

            $expected = $this->installmentAmount((int) $plan->tenor, $number);
            if ((float) $saving->nominal !== (float) $expected) {
                throw ValidationException::withMessages([
                    'simpanan_pokok' => 'Nominal cicilan Simpanan Pokok tidak sesuai tenor.',
                ]);
            }

            $nextCount = $number;
            DB::table('simpanan_pokok_plans')->where('id', $plan->id)->update([
                'cicilan_lunas' => $nextCount,
                'status' => $nextCount >= (int) $plan->tenor ? 'lunas' : 'aktif',
                'updated_at' => now(),
            ]);
        });
    }

    public function assertOtherSavingsUnlocked(User $user, string $jenis): void
    {
        if ($jenis === 'pokok') {
            return;
        }

        $summary = $this->summary($user);
        if ($summary['terkunci']) {
            throw ValidationException::withMessages([
                'simpanan' => 'Selesaikan Simpanan Pokok Rp500.000 terlebih dahulu sebelum menambah simpanan lainnya.',
            ]);
        }
    }

    private function installmentAmount(int $tenor, int $number): int
    {
        if ($tenor < 1 || $number < 1 || $number > $tenor) {
            return 0;
        }

        $base = intdiv(self::TARGET, $tenor);
        $remainder = self::TARGET % $tenor;

        return $base + ($number <= $remainder ? 1 : 0);
    }
}
