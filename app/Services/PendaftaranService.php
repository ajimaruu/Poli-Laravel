<?php

namespace App\Services;

use App\Models\DaftarPoli;
use App\Models\JadwalPeriksa;
use Illuminate\Support\Facades\DB;

// SERVICE PENDAFTARAN POLI
// Aturan pendaftaran dikumpulkan di satu tempat supaya form Daftar Poli
// dan chatbot memakai aturan yang SAMA:
//   - pasien tidak boleh punya 2 antrian aktif
//   - jadwal harus berstatus aktif (wajib untuk chatbot)
//   - kuota jadwal belum penuh (tabel kuota, default config chatbot.kuota_default)
class PendaftaranService
{
    public function __construct(private AntrianService $antrian) {}

    // Hasil: DaftarPoli jika berhasil, atau string pesan error jika ditolak.
    // $wajibAktif: form Daftar Poli lama tidak mengecek status jadwal, jadi dibuat opsional
    // supaya perilaku form tidak berubah. Chatbot selalu mewajibkan jadwal aktif.
    public function daftar(int $idPasien, int $idJadwal, string $keluhan, bool $wajibAktif = true): DaftarPoli|string
    {
        return DB::transaction(function () use ($idPasien, $idJadwal, $keluhan, $wajibAktif) {
            $masihAktif = DaftarPoli::aktif()
                ->where('id_pasien', $idPasien)
                ->lockForUpdate()
                ->exists();

            if ($masihAktif) {
                return 'Anda masih memiliki antrian aktif. Silakan selesaikan pemeriksaan terlebih dahulu.';
            }

            // Kunci baris jadwal supaya nomor antrian dan kuota tidak dobel
            $jadwal = JadwalPeriksa::with('kuota')->whereKey($idJadwal)->lockForUpdate()->first();

            if (! $jadwal || ($wajibAktif && ! $jadwal->status)) {
                return 'Jadwal tersebut sedang tidak aktif. Silakan pilih jadwal lain.';
            }

            $batas = $jadwal->kuota?->batas_pasien ?? (int) config('chatbot.kuota_default');
            if ($this->antrian->jumlahMenunggu($idJadwal) >= $batas) {
                return 'Kuota jadwal tersebut sudah penuh. Silakan pilih jadwal lain.';
            }

            return DaftarPoli::create([
                'id_pasien' => $idPasien,
                'id_jadwal' => $idJadwal,
                'keluhan' => $keluhan,
                'no_antrian' => $this->antrian->nomorBerikutnya($idJadwal),
            ]);
        });
    }
}
