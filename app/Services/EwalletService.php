<?php

namespace App\Services;

use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\InsufficientSavingsException;
use App\Models\Cicilan;
use App\Models\Ewallet;
use App\Models\EwalletPayout;
use App\Models\EwalletTransaction;
use App\Models\Pembayaran;
use App\Models\Simpanan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Layanan E-Wallet Koperasi.
 *
 * Prinsip:
 * - Saldo selalu diubah di dalam transaksi database dengan row lock,
 *   supaya tidak ada saldo yang jadi negatif akibat aksi bersamaan.
 * - Setiap mutasi selalu meninggalkan jejak di `ewallet_transactions`,
 *   termasuk `balance_after` untuk tracking di dashboard admin.
 */
class EwalletService
{
    public const MIN_TOPUP = 10000;

    public function __construct(
        private readonly AccountingLedgerService $ledger,
        private readonly SimpananPokokPlanService $pokokPlans,
    ) {}

    /** Ambil (atau buat bila belum ada) saldo milik satu anggota. */
    public function saldo(int $idAnggota): float
    {
        return (float) DB::transaction(function () use ($idAnggota) {
            return $this->wallet($idAnggota)->saldo;
        });
    }

    /**
     * Permintaan topup → status 'pending' sampai disetujui admin.
     */
    public function buatPermintaanTopup(int $idAnggota, float $nominal, string $metode, ?string $keterangan = null): EwalletTransaction
    {
        $transaction = EwalletTransaction::create([
            'id_anggota' => $idAnggota,
            'tipe' => 'topup',
            'status' => 'pending',
            'nominal' => $nominal,
            'metode' => $metode,
            'ref_id' => 'TOPUP-'.now()->format('ymdHis').'-'.strtoupper(substr(uniqid(), -4)),
            'keterangan' => $keterangan ?: 'Topup E-Wallet via '.ucfirst(str_replace('_', ' ', $metode)),
        ]);

        return $transaction;
    }

    /** Setujui topup → saldo bertambah. */
    public function setujuiTopup(EwalletTransaction $trx): EwalletTransaction
    {
        return DB::transaction(function () use ($trx) {
            $lockedTransaction = EwalletTransaction::query()->lockForUpdate()->findOrFail($trx->id);
            if ($lockedTransaction->status === 'sukses') {
                return $lockedTransaction;
            }
            if ($lockedTransaction->status !== 'pending') {
                throw ValidationException::withMessages([
                    'topup' => 'Permintaan topup tidak lagi berstatus menunggu persetujuan.',
                ]);
            }

            $wallet = $this->wallet((int) $lockedTransaction->id_anggota);

            $saldoBaru = (float) $wallet->saldo + (float) $lockedTransaction->nominal;

            $wallet->saldo = $saldoBaru;
            $wallet->save();

            $lockedTransaction->forceFill([
                'status' => 'sukses',
                'balance_after' => $saldoBaru,
            ])->save();
            $this->ledger->post(
                'ewallet_topup',
                $lockedTransaction->id,
                'Topup saldo E-Wallet anggota',
                [
                    ['account' => '1000', 'debit' => (float) $lockedTransaction->nominal],
                    ['account' => '2100', 'credit' => (float) $lockedTransaction->nominal],
                ],
                now()->toDateString(),
                (int) $lockedTransaction->id_anggota,
            );

            return $lockedTransaction;
        });
    }

    /** Tolak topup → transaksi gagal, saldo tidak berubah. */
    public function tolakTopup(EwalletTransaction $trx): EwalletTransaction
    {
        return DB::transaction(function () use ($trx) {
            $trx->forceFill([
                'status' => 'gagal',
                'balance_after' => (float) $this->wallet((int) $trx->id_anggota)->saldo,
            ])->save();

            return $trx;
        });
    }

    /**
     * Bayar pakai saldo E-Wallet (dipotong langsung).
     *
     * @throws InsufficientBalanceException bila saldo kurang
     */
    public function bayar(
        int $idAnggota,
        float $nominal,
        string $keterangan,
        ?string $refId = null,
    ): EwalletTransaction {
        return DB::transaction(function () use ($idAnggota, $nominal, $keterangan, $refId) {
            $wallet = $this->wallet($idAnggota);
            $saldo = (float) $wallet->saldo;

            if ($saldo < $nominal) {
                throw new InsufficientBalanceException($saldo, $nominal);
            }

            $saldoBaru = $saldo - $nominal;

            $wallet->saldo = $saldoBaru;
            $wallet->save();

            $transaction = EwalletTransaction::create([
                'id_anggota' => $idAnggota,
                'tipe' => 'bayar',
                'status' => 'sukses',
                'nominal' => $nominal,
                'metode' => 'saldo_ewallet',
                'ref_id' => $refId,
                'balance_after' => $saldoBaru,
                'keterangan' => $keterangan,
            ]);

            return $transaction;
        });
    }

    /**
     * Transfer saldo wallet antaranggota dengan mutasi debit dan kredit berpasangan.
     */
    public function transferToMember(User $sender, User $recipient, int $amount, string $requestKey): EwalletTransaction
    {
        return DB::transaction(function () use ($sender, $recipient, $amount, $requestKey) {
            $existing = EwalletTransaction::query()
                ->where('id_anggota', $sender->id)
                ->where('request_key', $requestKey)
                ->first();

            if ($existing) {
                return $existing;
            }

            if ($sender->is($recipient) || $recipient->role !== 'anggota' || $recipient->status !== 'aktif') {
                throw ValidationException::withMessages([
                    'penerima' => 'Penerima harus anggota aktif dan bukan akun Anda sendiri.',
                ]);
            }

            $ids = [(int) $sender->id, (int) $recipient->id];
            sort($ids);

            foreach ($ids as $id) {
                Ewallet::query()->firstOrCreate(['id_anggota' => $id], ['saldo' => 0]);
            }

            $wallets = Ewallet::query()->whereIn('id_anggota', $ids)
                ->orderBy('id_anggota')->lockForUpdate()->get()->keyBy('id_anggota');
            $senderWallet = $wallets->get($sender->id);
            $recipientWallet = $wallets->get($recipient->id);
            $senderBalance = (float) $senderWallet->saldo;

            if ($senderBalance < $amount) {
                throw new InsufficientBalanceException($senderBalance, $amount);
            }

            $senderWallet->saldo = $senderBalance - $amount;
            $recipientWallet->saldo = (float) $recipientWallet->saldo + $amount;
            $senderWallet->save();
            $recipientWallet->save();

            $group = 'TRF-'.now()->format('ymdHis').'-'.strtoupper(bin2hex(random_bytes(3)));
            EwalletTransaction::query()->create([
                'id_anggota' => $sender->id,
                'counterparty_id' => $recipient->id,
                'tipe' => 'transfer_keluar',
                'status' => 'sukses',
                'nominal' => $amount,
                'metode' => 'saldo_ewallet',
                'ref_id' => $group.'-OUT',
                'transfer_group' => $group,
                'request_key' => $requestKey,
                'balance_after' => $senderWallet->saldo,
                'keterangan' => 'Transfer ke '.$recipient->nama_lengkap,
            ]);

            $this->ledger->post(
                'ewallet_transfer',
                $group,
                'Transfer saldo antaranggota',
                [
                    ['account' => '2100', 'debit' => $amount],
                    ['account' => '2100', 'credit' => $amount],
                ],
                now()->toDateString(),
                (int) $sender->id,
            );

            return EwalletTransaction::query()->create([
                'id_anggota' => $recipient->id,
                'counterparty_id' => $sender->id,
                'tipe' => 'transfer_masuk',
                'status' => 'sukses',
                'nominal' => $amount,
                'metode' => 'saldo_ewallet',
                'ref_id' => $group.'-IN',
                'transfer_group' => $group,
                'balance_after' => $recipientWallet->saldo,
                'keterangan' => 'Transfer dari '.$sender->nama_lengkap,
            ]);
        });
    }

    public function setorSimpanan(User $user, int $amount, string $jenis, ?array $planContribution = null): EwalletTransaction
    {
        return DB::transaction(function () use ($user, $amount, $jenis, $planContribution) {
            if (DB::table('withdrawal_requests')->where('id_anggota', $user->id)
                ->whereIn('status', ['pending', 'disetujui'])->exists()) {
                throw ValidationException::withMessages([
                    'simpanan' => 'Setoran tidak dapat dilakukan saat pengunduran diri sedang diproses.',
                ]);
            }

            if ($jenis === 'pokok') {
                if (! $planContribution) {
                    $planContribution = $this->pokokPlans->nextContribution($user);
                }
                if ($amount !== (int) $planContribution['nominal']) {
                    throw ValidationException::withMessages([
                        'nominal' => 'Nominal harus sesuai cicilan Simpanan Pokok berdasarkan tenor.',
                    ]);
                }
            } else {
                $this->pokokPlans->assertOtherSavingsUnlocked($user, $jenis);
            }

            $wallet = $this->wallet((int) $user->id);
            $balance = (float) $wallet->saldo;
            if ($balance < $amount) {
                throw new InsufficientBalanceException($balance, $amount);
            }

            $wallet->saldo = $balance - $amount;
            $wallet->save();

            $saving = Simpanan::query()->create([
                'id_anggota' => $user->id,
                'pokok_plan_id' => $planContribution['plan_id'] ?? null,
                'pokok_cicilan_ke' => $planContribution['cicilan_ke'] ?? null,
                'jenis' => $jenis,
                'nominal' => $amount,
                'bunga' => 0,
                'status' => 'aktif',
                'keterangan' => 'Setoran melalui E-Wallet',
            ]);
            $this->pokokPlans->registerContribution($saving);

            $this->ledger->post(
                'ewallet_setoran_simpanan',
                $saving->id,
                'Setoran '.ucfirst($jenis).' dari E-Wallet',
                [
                    ['account' => '2100', 'debit' => $amount],
                    ['account' => '2000', 'credit' => $amount],
                ],
                now()->toDateString(),
                (int) $user->id,
            );

            return EwalletTransaction::query()->create([
                'id_anggota' => $user->id,
                'tipe' => 'setor_simpanan',
                'status' => 'sukses',
                'nominal' => $amount,
                'metode' => 'saldo_ewallet',
                'gateway' => 'internal',
                'ref_id' => 'SIMPANAN-'.$saving->id,
                'balance_after' => $wallet->saldo,
                'keterangan' => 'Setor Simpanan '.ucfirst($jenis).' dari E-Wallet',
            ]);
        });
    }

    public function bayarCicilan(User $user, int $installmentId): EwalletTransaction
    {
        return DB::transaction(function () use ($user, $installmentId) {
            $installment = Cicilan::query()
                ->where('id', $installmentId)
                ->where('id_anggota', $user->id)
                ->whereIn('status', ['belumbayar', 'denda'])
                ->lockForUpdate()
                ->first();

            if (! $installment) {
                throw ValidationException::withMessages([
                    'cicilan' => 'Cicilan tidak ditemukan atau sudah dibayar.',
                ]);
            }

            $amount = (int) $installment->nominal;
            $wallet = $this->wallet((int) $user->id);
            $balance = (float) $wallet->saldo;
            if ($balance < $amount) {
                throw new InsufficientBalanceException($balance, $amount);
            }

            $wallet->saldo = $balance - $amount;
            $wallet->save();

            Pembayaran::query()->create([
                'id_anggota' => $user->id,
                'id_cicilan' => $installment->id,
                'no_referensi' => 'EW-CIC-'.now()->format('ymdHis').strtoupper(bin2hex(random_bytes(2))),
                'jenis' => 'cicilan',
                'nominal' => $amount,
                'metode' => 'e-wallet',
                'status' => 'selesai',
                'keterangan' => 'Pembayaran cicilan melalui E-Wallet',
                'tgl_pembayaran' => now(),
            ]);

            InstallmentSettlement::settle((int) $installment->id);
            $this->ledger->post(
                'ewallet_cicilan',
                $installment->id,
                'Pembayaran cicilan dari E-Wallet',
                [
                    ['account' => '2100', 'debit' => $amount],
                    ['account' => '1100', 'credit' => $amount],
                ],
                now()->toDateString(),
                (int) $user->id,
            );

            return EwalletTransaction::query()->create([
                'id_anggota' => $user->id,
                'tipe' => 'bayar_cicilan',
                'status' => 'sukses',
                'nominal' => $amount,
                'metode' => 'saldo_ewallet',
                'gateway' => 'internal',
                'ref_id' => 'CICILAN-'.$installment->id.'-'.$installment->cicilan_ke,
                'balance_after' => $wallet->saldo,
                'keterangan' => 'Bayar cicilan ke-'.$installment->cicilan_ke.' dari E-Wallet',
            ]);
        });
    }

    /**
     * Debit saldo sebelum mengirim payout agar dana tidak bisa dipakai kembali.
     *
     * @param  array<string, mixed>  $destination
     * @return array{transaction: EwalletTransaction, payout: EwalletPayout}
     */
    public function reservePayout(
        User $user,
        int $amount,
        int $fee,
        string $requestKey,
        array $destination,
    ): array {
        return DB::transaction(function () use ($user, $amount, $fee, $requestKey, $destination) {
            $existing = EwalletTransaction::query()->where('request_key', $requestKey)->first();
            if ($existing) {
                return [
                    'transaction' => $existing,
                    'payout' => EwalletPayout::query()
                        ->where('ewallet_transaction_id', $existing->id)->firstOrFail(),
                ];
            }

            $total = $amount + $fee;
            $wallet = $this->wallet((int) $user->id);
            $balance = (float) $wallet->saldo;
            if ($balance < $total) {
                throw new InsufficientBalanceException($balance, $total);
            }

            $wallet->saldo = $balance - $total;
            $wallet->save();
            $reference = 'PO-'.strtoupper(bin2hex(random_bytes(12)));

            $transaction = EwalletTransaction::query()->create([
                'id_anggota' => $user->id,
                'tipe' => 'pencairan',
                'status' => 'pending',
                'nominal' => $total,
                'biaya_admin' => $fee,
                'metode' => 'xendit_'.$destination['destination_type'],
                'gateway' => 'xendit',
                'ref_id' => $reference,
                'request_key' => $requestKey,
                'balance_after' => $wallet->saldo,
                'keterangan' => 'Pencairan E-Wallet ke '.$destination['channel_label'],
            ]);

            $payout = EwalletPayout::query()->create([
                'ewallet_transaction_id' => $transaction->id,
                'id_anggota' => $user->id,
                'reference_id' => $reference,
                'destination_type' => $destination['destination_type'],
                'channel_code' => $destination['channel_code'],
                'account_number' => $destination['account_number'],
                'account_holder_name' => $destination['account_holder_name'],
                'nominal' => $amount,
                'biaya_admin' => $fee,
                'status' => 'pending',
            ]);

            return ['transaction' => $transaction, 'payout' => $payout];
        });
    }

    public function setPayoutProviderId(EwalletPayout $payout, string $providerId): void
    {
        $payout->forceFill(['provider_payout_id' => $providerId])->save();
    }

    /**
     * Apply terminal Xendit state once; failed payouts produce a separate refund ledger row.
     */
    public function finishPayout(EwalletPayout $payout, bool $succeeded, ?string $reason = null): void
    {
        DB::transaction(function () use ($payout, $succeeded, $reason) {
            $lockedPayout = EwalletPayout::query()->lockForUpdate()->findOrFail($payout->id);
            if ($lockedPayout->status !== 'pending') {
                return;
            }

            $transaction = EwalletTransaction::query()
                ->lockForUpdate()->findOrFail($lockedPayout->ewallet_transaction_id);
            if ($succeeded) {
                $lockedPayout->forceFill(['status' => 'sukses', 'failure_reason' => null])->save();
                $transaction->forceFill(['status' => 'sukses'])->save();
                $this->ledger->post(
                    'ewallet_payout',
                    $lockedPayout->id,
                    'Pencairan saldo E-Wallet',
                    array_values(array_filter([
                        ['account' => '2100', 'debit' => (float) $lockedPayout->nominal + (float) $lockedPayout->biaya_admin],
                        ['account' => '1000', 'credit' => (float) $lockedPayout->nominal],
                        (float) $lockedPayout->biaya_admin > 0
                            ? ['account' => '4300', 'credit' => (float) $lockedPayout->biaya_admin]
                            : null,
                    ])),
                    now()->toDateString(),
                    (int) $lockedPayout->id_anggota,
                );

                return;
            }

            $this->refundPayout($lockedPayout, $transaction, $reason);
        });
    }

    /**
     * A payout can be reversed by its destination after Xendit marked it successful.
     */
    public function reversePayout(EwalletPayout $payout, string $reason): void
    {
        DB::transaction(function () use ($payout, $reason) {
            $lockedPayout = EwalletPayout::query()->lockForUpdate()->findOrFail($payout->id);
            if (! in_array($lockedPayout->status, ['pending', 'sukses'], true)) {
                return;
            }

            $transaction = EwalletTransaction::query()
                ->lockForUpdate()->findOrFail($lockedPayout->ewallet_transaction_id);
            $this->refundPayout($lockedPayout, $transaction, $reason);
        });
    }

    private function refundPayout(
        EwalletPayout $payout,
        EwalletTransaction $transaction,
        string $reason,
    ): void {
        $wasSuccessful = $payout->status === 'sukses';
        $wallet = $this->wallet((int) $payout->id_anggota);
        $wallet->saldo = (float) $wallet->saldo + (float) $transaction->nominal;
        $wallet->save();
        $payout->forceFill([
            'status' => 'gagal',
            'failure_reason' => $reason,
        ])->save();
        $transaction->forceFill(['status' => 'gagal'])->save();

        EwalletTransaction::query()->create([
            'id_anggota' => $payout->id_anggota,
            'tipe' => 'pengembalian',
            'status' => 'sukses',
            'nominal' => $transaction->nominal,
            'metode' => 'xendit_refund',
            'gateway' => 'internal',
            'ref_id' => 'REFUND-'.$payout->reference_id,
            'balance_after' => $wallet->saldo,
            'keterangan' => 'Pengembalian saldo pencairan gagal',
        ]);

        if ($wasSuccessful) {
            $this->ledger->post(
                'ewallet_payout_reversal',
                $payout->id,
                'Pembalikan pencairan saldo E-Wallet',
                [
                    ['account' => '1000', 'debit' => (float) $payout->nominal],
                    ...((float) $payout->biaya_admin > 0
                        ? [['account' => '4300', 'debit' => (float) $payout->biaya_admin]]
                        : []),
                    ['account' => '2100', 'credit' => (float) $transaction->nominal],
                ],
                now()->toDateString(),
                (int) $payout->id_anggota,
            );
        }
    }

    protected function wallet(int $idAnggota): Ewallet
    {
        // Lock baris agar saldo bersaing tidak terbaca bersamaan
        $existing = Ewallet::where('id_anggota', $idAnggota)->lockForUpdate()->first();

        if ($existing) {
            return $existing;
        }

        return Ewallet::firstOrCreate(
            ['id_anggota' => $idAnggota],
            ['saldo' => 0],
        );
    }

    /**
     * Pindahkan saldo simpanan anggota ke E-Wallet (instan, tanpa admin).
     *
     * Pemotongan memakai antrean FIFO: saldo yang paling lama masuk dipakai
     * lebih dulu supaya riwayatnya tetap masuk akal.
     *
     * @throws InsufficientSavingsException
     */
    public function pindahDariSimpanan(int $idAnggota, float $nominal, string $jenis = 'sukarela'): EwalletTransaction
    {
        return DB::transaction(function () use ($idAnggota, $nominal, $jenis) {
            $rows = Simpanan::where('id_anggota', $idAnggota)
                ->where('jenis', $jenis)
                ->where('status', 'aktif')
                ->orderBy('created_at')
                ->lockForUpdate()
                ->get();

            $tersedia = (float) $rows->sum('nominal');

            if ($tersedia < $nominal) {
                throw new InsufficientSavingsException(
                    $tersedia,
                    $nominal,
                    'Saldo simpanan '.$jenis.' kamu hanya Rp '.number_format($tersedia, 0, ',', '.')
                        .', tidak cukup untuk dipindahkan Rp '.number_format($nominal, 0, ',', '.').'.',
                );
            }

            $sisa = $nominal;

            foreach ($rows as $row) {
                if ($sisa <= 0) {
                    break;
                }

                $potong = min((float) $row->nominal, $sisa);
                $row->nominal = (float) $row->nominal - $potong;
                $row->save();

                $sisa -= $potong;
            }

            $wallet = $this->wallet($idAnggota);
            $saldoBaru = (float) $wallet->saldo + $nominal;

            $wallet->saldo = $saldoBaru;
            $wallet->save();

            return EwalletTransaction::create([
                'id_anggota' => $idAnggota,
                'tipe' => 'pindah',
                'status' => 'sukses',
                'nominal' => $nominal,
                'metode' => 'simpanan_'.$jenis,
                'gateway' => 'internal',
                'ref_id' => $this->refId('PINDOH'),
                'balance_after' => $saldoBaru,
                'keterangan' => 'Pindah dari Simpanan '.ucfirst($jenis).' ke E-Wallet',
            ]);

            $this->ledger->post(
                'ewallet_savings_transfer',
                $transaction->id,
                'Pindah dari Simpanan '.ucfirst($jenis).' ke E-Wallet',
                [
                    ['account' => '2000', 'debit' => $nominal],
                    ['account' => '2100', 'credit' => $nominal],
                ],
                now()->toDateString(),
                $idAnggota,
            );

            return $transaction;
        });
    }

    /**
     * Kreditkan topup otomatis (dipanggil webhook payment gateway).
     * Idempoten: transaksi yang sudah berstatus 'sukses' tidak diubah lagi.
     */
    public function kreditkanTopup(EwalletTransaction $trx, ?string $catatan = null): EwalletTransaction
    {
        return DB::transaction(function () use ($trx, $catatan) {
            $lockedTransaction = EwalletTransaction::query()->lockForUpdate()->findOrFail($trx->id);
            if ($lockedTransaction->status === 'sukses') {
                return $lockedTransaction;
            }
            if ($lockedTransaction->status !== 'pending') {
                throw ValidationException::withMessages([
                    'topup' => 'Topup tidak dapat dikreditkan karena statusnya bukan pending.',
                ]);
            }

            $wallet = $this->wallet((int) $lockedTransaction->id_anggota);
            $saldoBaru = (float) $wallet->saldo + (float) $lockedTransaction->nominal;

            $wallet->saldo = $saldoBaru;
            $wallet->save();

            $lockedTransaction->forceFill([
                'status' => 'sukses',
                'balance_after' => $saldoBaru,
                'keterangan' => $lockedTransaction->keterangan
                    ?: 'Topup E-Wallet otomatis'.($catatan ? ' ('.$catatan.')' : ''),
            ])->save();
            $this->ledger->post(
                'ewallet_topup',
                $lockedTransaction->id,
                'Topup saldo E-Wallet anggota',
                [
                    ['account' => '1000', 'debit' => (float) $lockedTransaction->nominal],
                    ['account' => '2100', 'credit' => (float) $lockedTransaction->nominal],
                ],
                now()->toDateString(),
                (int) $lockedTransaction->id_anggota,
            );

            return $lockedTransaction;
        });
    }

    /** Tandai topup gagal (kedaluwarsa / ditolak bank). */
    public function gagalkanTopup(EwalletTransaction $trx, ?string $alasan = null): EwalletTransaction
    {
        if ($trx->status === 'sukses') {
            return $trx;
        }

        $trx->forceFill([
            'status' => 'gagal',
            'balance_after' => (float) $this->wallet((int) $trx->id_anggota)->saldo,
            'keterangan' => $alasan ? $trx->keterangan.' — '.$alasan : $trx->keterangan,
        ])->save();

        return $trx;
    }

    /** Simpan bukti transfer yang diunggah anggota. */
    public function lampirkanBukti(EwalletTransaction $trx, string $path): EwalletTransaction
    {
        $trx->forceFill(['bukti_transfer' => $path])->save();

        return $trx;
    }

    /** Nomor virtual account unik untuk topup manual per permintaan. */
    public function kodeVaUnik(): string
    {
        do {
            $kode = '88'.random_int(100000000, 999999999);
        } while (EwalletTransaction::where('kode_va', $kode)->exists());

        return $kode;
    }

    private function refId(string $prefix): string
    {
        return $prefix.'-'.now()->format('ymdHis').'-'.strtoupper(substr(uniqid(), -4));
    }
}
