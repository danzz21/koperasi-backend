<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EwalletPayout extends Model
{
    protected $fillable = [
        'ewallet_transaction_id',
        'id_anggota',
        'reference_id',
        'provider_payout_id',
        'destination_type',
        'channel_code',
        'account_number',
        'account_holder_name',
        'nominal',
        'biaya_admin',
        'status',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'nominal' => 'decimal:2',
            'biaya_admin' => 'decimal:2',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(EwalletTransaction::class, 'ewallet_transaction_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_anggota');
    }
}
