<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Riwayat percakapan chatbot (dari widget). Bahan metrik waktu respons dan analisis.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_user')->nullable()->constrained('users')->nullOnDelete();
            $table->string('session_id', 100)->nullable();
            $table->char('sistem', 1); // A atau B
            $table->text('pesan');
            $table->text('jawaban');
            $table->json('rekomendasi')->nullable();
            $table->boolean('tidak_tersedia')->default(false);
            $table->boolean('lolos_validasi')->nullable(); // null untuk Sistem A (tanpa validasi)
            $table->json('pelanggaran')->nullable();
            $table->unsignedTinyInteger('jumlah_revisi')->default(0);
            $table->unsignedTinyInteger('jumlah_panggilan_llm')->default(0);
            $table->unsignedInteger('latency_ms');
            $table->json('debug')->nullable(); // output mentah LLM
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_logs');
    }
};
