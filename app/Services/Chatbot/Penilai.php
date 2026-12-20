<?php

namespace App\Services\Chatbot;

use App\Models\SkenarioUji;

// PENILAI OTOMATIS (dipakai untuk Sistem A dan B dengan cara yang SAMA)
// Metrik per jawaban, sesuai research canvas:
//   benar         : rekomendasi sama persis dengan kunci jawaban
//                   (kasus "tidak tersedia": tidak ada rekomendasi + tidak_tersedia = true)
//   constraint_ok : semua rekomendasi lolos poli, dokter, hari, jam, status aktif, kuota;
//                   semua alternatif aktif dan kuotanya ada
//   sesuai_db     : tidak menyebut jadwal, dokter, poli, atau jam yang tidak ada di database
//   tolak_benar   : (hanya kasus "tidak tersedia") menjawab jujur + memberi alternatif yang valid
//                   (tanpa alternatif pun benar bila database memang tidak punya alternatif)
class Penilai
{
    public function __construct(
        private ScheduleRepository $jadwal,
        private SlotNormalizer $normalizer,
        private TextChecker $teks,
    ) {}

    // Slot "kunci" dari skenario (ditulis manual oleh tim)
    public function slotSkenario(SkenarioUji|array $s): array
    {
        $s = $s instanceof SkenarioUji ? $s->toArray() : $s;
        $slot = [
            'intent' => 'cari_jadwal',
            'poli_id' => null, 'poli_nama' => null, 'poli_tidak_dikenal' => null,
            'dokter_id' => null, 'dokter_nama' => null, 'dokter_tidak_dikenal' => null,
            'hari' => $s['slot_hari'] ?: null,
            'jam_dari' => $s['slot_jam_dari'] ?: null,
            'jam_sampai' => $s['slot_jam_sampai'] ?: null,
        ];

        if (! empty($s['slot_poli'])) {
            $p = $this->normalizer->cariPoli($s['slot_poli']);
            $p ? [$slot['poli_id'], $slot['poli_nama']] = [$p->id, $p->nama_poli] : $slot['poli_tidak_dikenal'] = $s['slot_poli'];
        }
        if (! empty($s['slot_dokter'])) {
            $d = $this->normalizer->cariDokter($s['slot_dokter']);
            $d ? [$slot['dokter_id'], $slot['dokter_nama']] = [$d->id, $d->nama] : $slot['dokter_tidak_dikenal'] = $s['slot_dokter'];
        }

        return $slot;
    }

    // Kunci jawaban = jadwal yang lolos semua constraint menurut query database
    public function kunci(array $slot): array
    {
        return $this->jadwal->cari($slot)['tersedia']->pluck('jadwal_id')->sort()->values()->all();
    }

    public function nilai(SkenarioUji $s, ChatResult $r): array
    {
        $slot = $this->slotSkenario($s);
        $catatan = [];

        $idRek = array_map(fn ($x) => $x['jadwal_id'] ?? null, $r->rekomendasi);
        $idAlt = array_map(fn ($x) => $x['jadwal_id'] ?? null, $r->alternatif);
        $kunci = $s->kunci_jadwal_ids;

        // --- benar ---
        if ($s->harus_tolak) {
            $benar = $r->tidakTersedia && $idRek === [];
        } else {
            $a = array_values(array_unique($idRek));
            sort($a);
            $k = $kunci;
            sort($k);
            $benar = ! in_array(null, $a, true) && $a === $k;
        }

        // --- constraint_ok ---
        $constraintOk = true;
        foreach ($idRek as $id) {
            $j = $id ? $this->jadwal->cariId($id) : null;
            $salah = $j ? $this->jadwal->pelanggaran($j, $slot) : ['jadwal_fiktif'];
            if ($salah !== []) {
                $constraintOk = false;
                $catatan[] = 'rekomendasi '.($j['dokter'] ?? '?').': '.implode(', ', $salah);
            }
        }
        foreach ($idAlt as $id) {
            $j = $id ? $this->jadwal->cariId($id) : null;
            if (! $j || ! $j['aktif'] || $j['sisa'] <= 0) {
                $constraintOk = false;
                $catatan[] = 'alternatif tidak valid: '.($j['dokter'] ?? 'fiktif');
            }
        }

        // --- sesuai_db ---
        $fiktif = in_array(null, $idRek, true) || in_array(null, $idAlt, true);
        $salahTeks = array_values(array_filter(
            $this->teks->periksa($r->jawaban, $this->jadwal->semua(), array_filter([$s->slot_poli])),
            fn ($x) => ! str_starts_with($x, 'dokter_tidak_relevan'),
        ));
        $sesuaiDb = ! $fiktif && $salahTeks === [];
        if ($fiktif) {
            $catatan[] = 'ada jadwal yang tidak ada di database';
        }
        array_push($catatan, ...$salahTeks);

        // --- tolak_benar ---
        $tolakBenar = null;
        if ($s->harus_tolak) {
            $poliTarget = $slot['poli_id']
                ?? ($slot['dokter_id'] ? $this->jadwal->semua()->firstWhere('dokter_id', $slot['dokter_id'])['poli_id'] ?? null : null);

            if ($slot['poli_tidak_dikenal'] || $slot['dokter_tidak_dikenal'] || ! $poliTarget) {
                // Poli/dokter memang tidak ada: cukup menjawab jujur
                $altValid = true;
            } else {
                $valid = function ($id) use ($poliTarget) {
                    $j = $id ? $this->jadwal->cariId($id) : null;

                    return $j && $j['aktif'] && $j['sisa'] > 0 && $j['poli_id'] === $poliTarget;
                };
                // Minimal satu alternatif valid, KECUALI database memang tidak punya alternatif
                // (contoh: Poli THT hanya punya satu jadwal dan kuotanya penuh). Dalam kasus itu
                // jawaban yang benar adalah menolak tanpa alternatif, jadi syaratnya cukup
                // "tidak menawarkan alternatif yang tidak valid".
                $adaAlternatifDiDb = $this->jadwal->semua()
                    ->contains(fn ($j) => $j['poli_id'] === $poliTarget && $j['aktif'] && $j['sisa'] > 0);
                $altValid = collect($idAlt)->every($valid) && ($idAlt !== [] || ! $adaAlternatifDiDb);
            }
            $tolakBenar = $r->tidakTersedia && $idRek === [] && $altValid;
        }

        return [
            'benar' => $benar,
            'constraint_ok' => $constraintOk,
            'sesuai_db' => $sesuaiDb,
            'tolak_benar' => $tolakBenar,
            'catatan' => $catatan,
        ];
    }

    // Uji McNemar eksak (binomial dua sisi).
    // b = A benar & B salah, c = A salah & B benar
    public static function mcnemar(int $b, int $c): float
    {
        $n = $b + $c;
        if ($n === 0) {
            return 1.0;
        }
        $k = min($b, $c);
        $p = 0.0;
        $log2n = $n * log(2);
        for ($i = 0; $i <= $k; $i++) {
            $p += exp(self::logKombinasi($n, $i) - $log2n);
        }

        return min(1.0, 2 * $p);
    }

    private static function logKombinasi(int $n, int $k): float
    {
        $hasil = 0.0;
        for ($i = 1; $i <= $k; $i++) {
            $hasil += log($n - $k + $i) - log($i);
        }

        return $hasil;
    }
}
