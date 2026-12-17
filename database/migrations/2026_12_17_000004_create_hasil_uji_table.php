<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Hasil satu kali menjalankan satu skenario ke satu sistem.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hasil_uji', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_skenario')->constrained('skenario_uji')->cascadeOnDelete();
            $table->char('sistem', 1);
            $table->unsignedTinyInteger('run_ke');
            $table->string('model', 100);
            $table->text('jawaban');
            $table->json('rekomendasi');
            $table->json('alternatif');
            $table->boolean('tidak_tersedia');
            $table->boolean('benar');
            $table->boolean('constraint_ok');
            $table->boolean('sesuai_db');
            $table->boolean('tolak_benar')->nullable(); // hanya diisi untuk skenario harus_tolak
            $table->json('catatan_penilaian')->nullable();
            $table->unsignedInteger('latency_ms');
            $table->unsignedTinyInteger('jumlah_panggilan_llm')->default(0);
            $table->unsignedTinyInteger('jumlah_revisi')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['id_skenario', 'sistem', 'run_ke']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hasil_uji');
    }
};
