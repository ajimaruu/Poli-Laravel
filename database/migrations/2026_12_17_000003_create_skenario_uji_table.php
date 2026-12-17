<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 240 skenario pertanyaan pasien + kunci jawaban.
// Kolom slot_* ditulis MANUAL oleh tim (apa yang sebenarnya diminta pasien),
// lalu kunci_jadwal_ids dihitung dari query database (php artisan chatbot:impor-skenario).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skenario_uji', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 20)->unique(); // contoh: S001
            $table->text('pertanyaan');
            $table->string('jenis_constraint', 40); // poli_hari, poli_hari_jam, dokter_jam, kuota, poli_tidak_ada, kombinasi
            $table->enum('tingkat', ['mudah', 'sedang', 'sulit']);
            $table->date('tanggal_acuan'); // "hari ini" untuk skenario ini
            $table->string('slot_poli')->nullable();
            $table->string('slot_dokter')->nullable();
            $table->string('slot_hari', 10)->nullable();
            $table->string('slot_jam_dari', 5)->nullable();
            $table->string('slot_jam_sampai', 5)->nullable();
            $table->json('kunci_jadwal_ids');
            $table->boolean('harus_tolak'); // true = jawaban yang benar adalah "tidak tersedia"
            $table->string('penulis', 50)->nullable(); // tim / luar tim (Threat 2)
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skenario_uji');
    }
};
