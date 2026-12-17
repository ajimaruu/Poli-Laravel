<?php

namespace App\Services\Chatbot;

// VALIDATOR SISTEM B
// Mengecek jawaban LLM sebelum dikirim ke pasien:
//   1. Setiap jadwal yang direkomendasikan ada di database
//   2. Lolos semua constraint: poli, dokter, hari, jam, status aktif, kuota
//   3. Alternatif (jika ada) aktif dan kuotanya masih ada
//   4. Tidak menolak padahal ada jadwal tersedia, dan tidak merekomendasikan
//      padahal tidak ada jadwal tersedia
//   5. Teks jawaban tidak menyebut dokter, poli, atau jam yang tidak ada
class RecommendationValidator
{
    public function __construct(
        private ScheduleRepository $jadwal,
        private TextChecker $teks,
    ) {}

    // $draf = ['jawaban' => string, 'rekomendasi_ids' => int[], 'alternatif_ids' => int[], 'tidak_tersedia' => bool]
    // $kandidat = hasil ScheduleRepository::cari()
    public function validasi(array $draf, array $slot, array $kandidat): array
    {
        $salah = [];
        $disebut = collect();

        foreach ($draf['rekomendasi_ids'] as $id) {
            $j = $this->jadwal->cariId((int) $id);
            if (! $j) {
                $salah[] = "jadwal_fiktif: id {$id}";

                continue;
            }
            $disebut->push($j);
            foreach ($this->jadwal->pelanggaran($j, $slot) as $p) {
                $salah[] = "{$p}: {$j['dokter']} {$j['hari']} {$j['jam_mulai']}-{$j['jam_selesai']}";
            }
        }

        foreach ($draf['alternatif_ids'] as $id) {
            $j = $this->jadwal->cariId((int) $id);
            if (! $j) {
                $salah[] = "alternatif_fiktif: id {$id}";

                continue;
            }
            $disebut->push($j);
            if (! $j['aktif']) {
                $salah[] = "alternatif_tidak_aktif: {$j['dokter']} {$j['hari']}";
            }
            if ($j['sisa'] <= 0) {
                $salah[] = "alternatif_kuota_penuh: {$j['dokter']} {$j['hari']}";
            }
        }

        $adaTersedia = $kandidat['tersedia']->isNotEmpty();
        if ($adaTersedia && ($draf['tidak_tersedia'] || $draf['rekomendasi_ids'] === [])) {
            $salah[] = 'menolak_padahal_tersedia';
        }
        if (! $adaTersedia && $draf['rekomendasi_ids'] !== []) {
            $salah[] = 'merekomendasikan_padahal_tidak_tersedia';
        }

        // Jadwal penuh boleh disebut di teks (untuk menjelaskan "kuota sudah penuh")
        $disebut = $disebut->merge($kandidat['penuh']);

        return array_values(array_unique([
            ...$salah,
            ...$this->teks->periksa($draf['jawaban'], $disebut, array_filter([$slot['poli_tidak_dikenal'] ?? null])),
        ]));
    }
}
