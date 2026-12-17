<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Batas pasien per jadwal periksa (tabel tambahan sesuai research canvas).
// Kuota terisi = jumlah antrian AKTIF (belum diperiksa) di jadwal tersebut,
// karena tabel daftar_poli tidak menyimpan tanggal kunjungan.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kuota', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_jadwal')->unique()->constrained('jadwal_periksa')->cascadeOnDelete();
            $table->unsignedInteger('batas_pasien');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kuota');
    }
};
