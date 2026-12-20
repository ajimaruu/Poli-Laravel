<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Str;

// Cek isi TEKS jawaban terhadap database:
// nama dokter, nama poli, dan jam yang disebut harus benar-benar ada.
// Dipakai validator Sistem B dan penilai otomatis (metrik "sesuai database").
class TextChecker
{
    public function __construct(
        private SlotNormalizer $normalizer,
    ) {}

    // $jadwalDisebut = baris jadwal yang memang boleh disebut di jawaban
    // (rekomendasi + alternatif + jadwal penuh yang dijelaskan).
    // Hasil: daftar pelanggaran berbentuk teks.
    // $abaikanPoli = nama poli yang boleh disebut walau tidak ada (poli yang ditanyakan pasien)
    public function periksa(string $jawaban, iterable $jadwalDisebut, array $abaikanPoli = []): array
    {
        $salah = [];
        $boleh = collect($jadwalDisebut);

        // 1. Nama dokter: setiap "dr. X" / "drg. X" / "dokter X" harus dokter yang ada
        //    DAN termasuk jadwal yang boleh disebut.
        preg_match_all('/\b(?:[Dd]rg?\.?|[Dd]okter)\s+([A-Z][A-Za-z\']+(?:\s+[A-Z][A-Za-z\']+)?)/u', $jawaban, $m);
        foreach (array_unique($m[1]) as $nama) {
            $dokter = $this->normalizer->cariDokter($nama);
            if (! $dokter) {
                $salah[] = "dokter_fiktif: {$nama}";
            } elseif (! $boleh->contains('dokter_id', $dokter->id)) {
                $salah[] = "dokter_tidak_relevan: {$dokter->nama}";
            }
        }

        // 2. Nama poli: "poli X" harus poli yang ada (kecuali poli yang ditanyakan pasien
        //    dan memang dijawab tidak ada; itu dicek di luar kelas ini).
        preg_match_all('/\bpoli\s+([a-z]+(?:\s+(?:dalam|gigi|anak|umum|mata|kandungan|tht|kulit|saraf|jantung))?)/iu', $jawaban, $m);
        foreach (array_unique($m[1]) as $nama) {
            $lower = Str::lower($nama);
            $abaikan = array_map(fn ($x) => SlotNormalizer::sederhanakanPoli($x), $abaikanPoli);
            $abaikanKata1 = array_map(fn ($x) => strtok($x, ' '), $abaikan);
            if (in_array(SlotNormalizer::sederhanakanPoli($nama), $abaikan, true) || in_array(strtok($lower, ' '), $abaikan, true)
                || in_array(strtok($lower, ' '), $abaikanKata1, true)) {
                continue;
            }
            if (in_array($lower, ['yang', 'ini', 'itu', 'tersebut', 'tujuan', 'lain', 'mana', 'apa', 'apakah', 'saja', 'dan'], true)) {
                continue;
            }
            if (! $this->normalizer->cariPoli($nama) && ! $this->normalizer->cariPoli(strtok($nama, ' '))) {
                $salah[] = "poli_fiktif: {$nama}";
            }
        }

        // 3. Jam: setiap jam HH.MM / HH:MM yang disebut harus jam mulai/selesai
        //    dari jadwal yang boleh disebut.
        $jamBoleh = $boleh->flatMap(fn ($j) => [$j['jam_mulai'], $j['jam_selesai']])->unique();
        preg_match_all('/\b([01]?\d|2[0-3])[.:]([0-5]\d)\b/', $jawaban, $m, PREG_SET_ORDER);
        foreach ($m as $jam) {
            $hhmm = sprintf('%02d:%s', (int) $jam[1], $jam[2]);
            if (! $jamBoleh->contains($hhmm)) {
                $salah[] = "jam_tidak_sesuai: {$hhmm}";
            }
        }

        return array_values(array_unique($salah));
    }
}
