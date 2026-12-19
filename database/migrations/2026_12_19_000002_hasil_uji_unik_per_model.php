<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Hasil uji disimpan PER MODEL, supaya hasil Ollama (llama3.1:8b) dan hasil provider lain
// (Groq/Gemini) bisa tersimpan berdampingan di database yang sama tanpa saling menimpa.
//
// Urutan penting untuk MySQL: index unik lama juga dipakai foreign key id_skenario,
// jadi index baru (yang juga diawali id_skenario) dibuat DULU, baru index lama dihapus.
// Aman dijalankan ulang jika sebelumnya gagal di tengah jalan. Data tidak diubah.
return new class extends Migration
{
    private const LAMA = 'hasil_uji_id_skenario_sistem_run_ke_unique';

    private const BARU = 'hasil_uji_id_skenario_sistem_run_ke_model_unique';

    public function up(): void
    {
        if (! Schema::hasIndex('hasil_uji', self::BARU)) {
            Schema::table('hasil_uji', function (Blueprint $table) {
                $table->unique(['id_skenario', 'sistem', 'run_ke', 'model'], self::BARU);
            });
        }

        if (Schema::hasIndex('hasil_uji', self::LAMA)) {
            Schema::table('hasil_uji', function (Blueprint $table) {
                $table->dropUnique(self::LAMA);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasIndex('hasil_uji', self::LAMA)) {
            Schema::table('hasil_uji', function (Blueprint $table) {
                $table->unique(['id_skenario', 'sistem', 'run_ke'], self::LAMA);
            });
        }

        if (Schema::hasIndex('hasil_uji', self::BARU)) {
            Schema::table('hasil_uji', function (Blueprint $table) {
                $table->dropUnique(self::BARU);
            });
        }
    }
};
