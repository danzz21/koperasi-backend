<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Simpanan extends Model
{
    protected $fillable = [
        'id_anggota',
        'pokok_plan_id',
        'pokok_cicilan_ke',
        'jenis',
        'nominal',
        'bunga',
        'keterangan',
        'status',
    ];

    public function anggota()
    {
        return $this->belongsTo(User::class, 'id_anggota');
    }
}
