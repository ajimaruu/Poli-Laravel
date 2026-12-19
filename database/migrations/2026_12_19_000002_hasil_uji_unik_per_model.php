<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Hasil uji disimpan PER MODEL, supaya hasil Ollama (llama3.1:8b) dan hasil provider lain
// (Groq/Gemini) bisa tersimpan berdampingan di database yang sama tanpa saling menimpa.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hasil_uji', function (Blueprint $table) {
            $table->dropUnique(['id_skenario', 'sistem', 'run_ke']);
            $table->unique(['id_skenario', 'sistem', 'run_ke', 'model']);
        });
    }

    public function down(): void
    {
        Schema::table('hasil_uji', function (Blueprint $table) {
            $table->dropUnique(['id_skenario', 'sistem', 'run_ke', 'model']);
            $table->unique(['id_skenario', 'sistem', 'run_ke']);
        });
    }
};
