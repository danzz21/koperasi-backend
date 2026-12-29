<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat transaksi E-Wallet (topup masuk / pembayaran keluar).
 *
 * Kolom balance_after menyimpan saldo setelah transaksi, sehingga riwayat
 * mudah diaudit berurutan di dashboard admin.
 */
class EwalletTransaction extends Model
{
    protected $table = 'ewallet_transactions';

    protected $fillable = [
        'id_anggota',
        'counterparty_id',
        'tipe',
        'status',
        'nominal',
        'metode',
        'gateway',
        'kode_va',
        'payment_url',
        'bukti_transfer',
        'expired_at',
        'ref_id',
        'balance_after',
        'keterangan',
        'transfer_group',
        'request_key',
        'biaya_admin',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'nominal'       => 'decimal:2',
        'balance_after' => 'decimal:2',
        'expired_at'    => 'datetime',
        'biaya_admin'   => 'decimal:2',
    ];

    public function anggota(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_anggota');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counterparty_id');
    }
}
