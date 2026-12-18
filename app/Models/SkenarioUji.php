<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SkenarioUji extends Model
{
    protected $table = 'skenario_uji';

    protected $fillable = [
        'kode', 'pertanyaan', 'jenis_constraint', 'tingkat', 'tanggal_acuan',
        'slot_poli', 'slot_dokter', 'slot_hari', 'slot_jam_dari', 'slot_jam_sampai',
        'kunci_jadwal_ids', 'harus_tolak', 'penulis',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_acuan' => 'date',
            'kunci_jadwal_ids' => 'array',
            'harus_tolak' => 'boolean',
        ];
    }

    public function hasil()
    {
        return $this->hasMany(HasilUji::class, 'id_skenario');
    }
}
