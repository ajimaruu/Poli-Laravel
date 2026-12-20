<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Simpan jejak proses tiap jawaban (output mentah LLM, slot hasil normalisasi, koreksi poli)
// supaya kesalahan bisa dianalisis tanpa menjalankan ulang LLM.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hasil_uji', function (Blueprint $table) {
            $table->json('debug')->nullable()->after('error');
        });
    }

    public function down(): void
    {
        Schema::table('hasil_uji', function (Blueprint $table) {
            $table->dropColumn('debug');
        });
    }
};
