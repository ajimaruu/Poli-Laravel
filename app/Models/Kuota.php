<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Kuota extends Model
{
    protected $table = 'kuota';

    protected $fillable = [
        'id_jadwal',
        'batas_pasien',
    ];

    public function jadwalPeriksa()
    {
        return $this->belongsTo(JadwalPeriksa::class, 'id_jadwal');
    }
}
