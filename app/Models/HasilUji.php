<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HasilUji extends Model
{
    protected $table = 'hasil_uji';

    protected $fillable = [
        'id_skenario', 'sistem', 'run_ke', 'model', 'jawaban', 'rekomendasi', 'alternatif',
        'tidak_tersedia', 'benar', 'constraint_ok', 'sesuai_db', 'tolak_benar',
        'catatan_penilaian', 'latency_ms', 'jumlah_panggilan_llm', 'jumlah_revisi', 'error', 'debug',
    ];

    protected function casts(): array
    {
        return [
            'rekomendasi' => 'array',
            'alternatif' => 'array',
            'catatan_penilaian' => 'array',
            'debug' => 'array',
            'tidak_tersedia' => 'boolean',
            'benar' => 'boolean',
            'constraint_ok' => 'boolean',
            'sesuai_db' => 'boolean',
            'tolak_benar' => 'boolean',
        ];
    }

    public function skenario()
    {
        return $this->belongsTo(SkenarioUji::class, 'id_skenario');
    }
}
