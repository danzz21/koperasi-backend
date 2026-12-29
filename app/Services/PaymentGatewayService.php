<?php

namespace App\Services;

use App\Models\Cicilan;
use App\Models\Simpanan;
use App\Models\User;
use App\Support\MemberNotifier;
use Illuminate\Support\Facades\DB;

class PaymentGatewayService
{
    public function __construct(
        private readonly PaymentGatewayFeeService $fees,
        private readonly SimpananPokokPlanService $pokokPlans,
        private readonly AccountingLedgerService $ledger,
    ) {}

    public function history(User $user)
    {
        return DB::table('payment_gateway_transaksi')
            ->where('id_anggota', $user->id)
            ->orderByDesc('created_at')
            ->get();
    }

    public function findPayment(User $user, string $orderId)
    {
        return DB::table('payment_gateway_transaksi')
            ->where('id_anggota', $user->id)
            ->where('order_id', $orderId)
            ->first();
    }

    public function simulatePayment(User $user, string $orderId)
    {
        return DB::transaction(function () use ($user, $orderId) {
            $payment = DB::table('payment_gateway_transaksi')
                ->where('id_anggota', $user->id)
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if (! $payment || $payment->status !== 'pending') {
                abort(422, 'Transaksi tidak valid atau sudah diproses.');
            }

            if ($payment->jenis_pembayaran === 'cicilan') {
                $installment = Cicilan::query()
                    ->whereKey($payment->ref_id)
                    ->where('id_anggota', $user->id)
                    ->whereIn('status', ['belumbayar', 'denda'])
                    ->first();

                if (! $installment || (float) $payment->nominal !== (float) $installment->nominal) {
                    abort(422, 'Nominal pembayaran tidak sesuai dengan tagihan cicilan.');
                }

                InstallmentSettlement::settle((int) $installment->id);
                $this->ledger->post(
                    'payment_gateway_transaksi',
                    $payment->id,
                    'Pembayaran cicilan pembiayaan',
                    array_values(array_filter([
                        ['account' => '1000', 'debit' => (float) $payment->total_bayar],
                        ['account' => '1100', 'credit' => (float) $payment->nominal],
                        (float) $payment->biaya_admin > 0
                            ? ['account' => '4300', 'credit' => (float) $payment->biaya_admin]
                            : null,
                    ])),
                    now()->toDateString(),
                    (int) $user->id,
                );
            }

            if ($payment->jenis_pembayaran === 'simpanan') {
                $saving = Simpanan::query()->whereKey($payment->ref_id)
                    ->where('id_anggota', $user->id)
                    ->where('status', 'tidak_aktif')
                    ->first();

                if (! $saving) {
                    abort(422, 'Setoran simpanan tidak tersedia untuk diproses.');
                }

                $saving->update(['status' => 'aktif']);
                $this->pokokPlans->registerContribution($saving);

                $this->ledger->post(
                    'payment_gateway_transaksi',
                    $payment->id,
                    $saving->jenis === 'pokok' ? 'Pembayaran Simpanan Pokok' : 'Pembayaran Simpanan '.ucfirst($saving->jenis),
                    array_values(array_filter([
                        ['account' => '1000', 'debit' => (float) $payment->total_bayar],
                        ['account' => '2000', 'credit' => (float) $payment->nominal],
                        (float) $payment->biaya_admin > 0
                            ? ['account' => '4300', 'credit' => (float) $payment->biaya_admin]
                            : null,
                    ])),
                    now()->toDateString(),
                    (int) $user->id,
                );
                MemberNotifier::send(
                    $user,
                    'Setoran simpanan berhasil',
                    'Pembayaran simpanan Anda berhasil dan saldo telah diperbarui.',
                    'simpanan.paid',
                    '/anggota/simpanan',
                );
            }

            DB::table('payment_gateway_transaksi')->where('id', $payment->id)->update([
                'status' => 'paid',
                'paid_at' => now(),
                'updated_at' => now(),
            ]);

            return $payment;
        });
    }

    /**
     * @param  array<string, int|float|string>  $data
     */
    public function create(User $user, string $jenis, array $data): string
    {
        return DB::transaction(function () use ($user, $jenis, $data): string {
            $adminFee = $this->fees->feeForAmount($data['payment_method'], $data['nominal']);
            $refId = (string) ($data['id'] ?? '');
            $saving = null;

            if ($jenis === 'cicilan') {
                $installment = DB::table('cicilans')->where('id', $data['id'])
                    ->where('id_anggota', $user->id)
                    ->whereIn('status', ['belumbayar', 'denda'])->first();
                abort_unless($installment, 422, 'Cicilan tidak tersedia untuk dibayar.');
                abort_unless(
                    (float) $data['nominal'] === (float) $installment->nominal,
                    422,
                    'Nominal pembayaran harus sama dengan tagihan cicilan.',
                );
            }

            if ($jenis === 'simpanan') {
                $pendingWithdrawal = DB::table('withdrawal_requests')
                    ->where('id_anggota', $user->id)
                    ->whereIn('status', ['pending', 'disetujui'])->exists();
                abort_unless(! $pendingWithdrawal, 422, 'Setoran tidak dapat dilakukan saat pengunduran diri sedang diproses.');
                $jenisSimpanan = (string) $data['jenis'];
                $planContribution = null;

                if ($jenisSimpanan === 'pokok') {
                    $planContribution = $this->pokokPlans->nextContribution($user);
                    abort_unless(
                        (float) $data['nominal'] === (float) $planContribution['nominal'],
                        422,
                        'Nominal harus sesuai cicilan Simpanan Pokok yang ditetapkan berdasarkan tenor.',
                    );
                } else {
                    $this->pokokPlans->assertOtherSavingsUnlocked($user, $jenisSimpanan);
                }

                $saving = Simpanan::query()->create([
                    'id_anggota' => $user->id,
                    'pokok_plan_id' => $planContribution['plan_id'] ?? null,
                    'pokok_cicilan_ke' => $planContribution['cicilan_ke'] ?? null,
                    'jenis' => $jenisSimpanan,
                    'nominal' => $data['nominal'],
                    'bunga' => 0,
                    'status' => 'tidak_aktif',
                    'keterangan' => $planContribution
                        ? "Cicilan Simpanan Pokok {$planContribution['cicilan_ke']}/{$planContribution['tenor']}"
                        : 'Menunggu pembayaran',
                ]);
                $refId = (string) $saving->id;
            }

            $orderId = strtoupper($jenis).'-'.now()->format('ymdHis').'-'.random_int(1000, 9999);
            DB::table('payment_gateway_transaksi')->insert([
                'id_anggota' => $user->id,
                'order_id' => $orderId,
                'jenis_pembayaran' => $jenis,
                'ref_id' => $refId,
                'nominal' => $data['nominal'],
                'biaya_admin' => $adminFee,
                'total_bayar' => $data['nominal'] + $adminFee,
                'payment_method' => $data['payment_method'],
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $orderId;
        });
    }
}
