<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatLog extends Model
{
    protected $table = 'chat_logs';

    protected $fillable = [
        'id_user', 'session_id', 'sistem', 'pesan', 'jawaban', 'rekomendasi',
        'tidak_tersedia', 'lolos_validasi', 'pelanggaran', 'jumlah_revisi',
        'jumlah_panggilan_llm', 'latency_ms', 'debug',
    ];

    protected function casts(): array
    {
        return [
            'rekomendasi' => 'array',
            'pelanggaran' => 'array',
            'debug' => 'array',
            'tidak_tersedia' => 'boolean',
            'lolos_validasi' => 'boolean',
        ];
    }
}
