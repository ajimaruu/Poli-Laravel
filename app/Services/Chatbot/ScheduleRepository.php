<?php

namespace App\Services\Chatbot;

use App\Models\DaftarPoli;
use App\Models\JadwalPeriksa;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

// SUMBER KEBENARAN JADWAL
// Semua data jadwal yang boleh direkomendasikan chatbot diambil dari sini.
// Satu baris jadwal berbentuk array:
//   jadwal_id, poli_id, poli, dokter_id, dokter, hari, jam_mulai, jam_selesai,
//   aktif (bool), batas, terisi, sisa
//
// KUOTA: tabel daftar_poli tidak punya kolom tanggal, jadi "terisi" dihitung dari
// antrian AKTIF (belum diperiksa) di jadwal tersebut, sama seperti AntrianService.
class ScheduleRepository
{
    private ?Collection $cache = null;

    public function __construct(private SlotNormalizer $normalizer) {}

    public function lupakanCache(): void
    {
        $this->cache = null;
    }

    public function semua(): Collection
    {
        if ($this->cache) {
            return $this->cache;
        }

        $terisi = DaftarPoli::aktif()
            ->groupBy('id_jadwal')
            ->selectRaw('id_jadwal, COUNT(*) as jumlah')
            ->pluck('jumlah', 'id_jadwal');

        $default = (int) config('chatbot.kuota_default');

        return $this->cache = JadwalPeriksa::with(['dokter.poli', 'kuota'])
            ->get()
            ->filter(fn ($j) => $j->dokter && $j->dokter->poli)
            ->map(function (JadwalPeriksa $j) use ($terisi, $default) {
                $batas = $j->kuota?->batas_pasien ?? $default;
                $isi = (int) ($terisi[$j->id] ?? 0);

                return [
                    'jadwal_id' => $j->id,
                    'poli_id' => $j->dokter->poli->id,
                    'poli' => $j->dokter->poli->nama_poli,
                    'dokter_id' => $j->dokter->id,
                    'dokter' => $j->dokter->nama,
                    'hari' => $j->hari,
                    'jam_mulai' => substr((string) $j->jam_mulai, 0, 5),
                    'jam_selesai' => substr((string) $j->jam_selesai, 0, 5),
                    'aktif' => (bool) $j->status,
                    'batas' => $batas,
                    'terisi' => $isi,
                    'sisa' => max(0, $batas - $isi),
                ];
            })
            ->sortBy(fn ($r) => sprintf('%s|%d|%s|%s', $r['poli'], SlotNormalizer::nomorHari($r['hari']), $r['jam_mulai'], $r['dokter']))
            ->values();
    }

    public function cariId(int $id): ?array
    {
        return $this->semua()->firstWhere('jadwal_id', $id);
    }

    // Daftar pelanggaran satu jadwal terhadap permintaan pasien.
    // Array kosong = jadwal ini boleh direkomendasikan.
    public function pelanggaran(array $jadwal, array $slot): array
    {
        $salah = [];

        // Pasien menanyakan poli/dokter yang tidak ada: jadwal apa pun tidak memenuhi permintaan
        if (! empty($slot['poli_tidak_dikenal'])) {
            $salah[] = 'poli_tidak_ada';
        }
        if (! empty($slot['dokter_tidak_dikenal'])) {
            $salah[] = 'dokter_tidak_ada';
        }
        if ($slot['poli_id'] && $jadwal['poli_id'] !== $slot['poli_id']) {
            $salah[] = 'poli_tidak_cocok';
        }
        if ($slot['dokter_id'] && $jadwal['dokter_id'] !== $slot['dokter_id']) {
            $salah[] = 'dokter_tidak_cocok';
        }
        if ($slot['hari'] && $jadwal['hari'] !== $slot['hari']) {
            $salah[] = 'hari_tidak_cocok';
        }
        if (! self::jamCocok($jadwal, $slot['jam_dari'] ?? null, $slot['jam_sampai'] ?? null)) {
            $salah[] = 'jam_di_luar_praktik';
        }
        if (! $jadwal['aktif']) {
            $salah[] = 'jadwal_tidak_aktif';
        }
        if ($jadwal['sisa'] <= 0) {
            $salah[] = 'kuota_penuh';
        }

        return $salah;
    }

    // Jam satu titik (dari == sampai): jadwal harus mencakup jam itu.
    // Rentang: jadwal harus beririsan dengan rentang.
    public static function jamCocok(array $jadwal, ?string $dari, ?string $sampai): bool
    {
        if ($dari === null && $sampai === null) {
            return true;
        }
        $dari ??= '00:00';
        $sampai ??= '23:59';

        if ($dari === $sampai) {
            return $jadwal['jam_mulai'] <= $dari && $dari < $jadwal['jam_selesai'];
        }

        return $jadwal['jam_mulai'] < $sampai && $jadwal['jam_selesai'] > $dari;
    }

    // Kandidat untuk permintaan pasien:
    //   tersedia = lolos semua constraint
    //   penuh    = cocok semua constraint tapi kuotanya habis (untuk menjelaskan ke pasien)
    public function cari(array $slot): array
    {
        if ($slot['poli_tidak_dikenal'] || $slot['dokter_tidak_dikenal']) {
            return ['tersedia' => collect(), 'penuh' => collect()];
        }

        $tersedia = collect();
        $penuh = collect();
        foreach ($this->semua() as $j) {
            $salah = $this->pelanggaran($j, $slot);
            if ($salah === []) {
                $tersedia->push($j);
            } elseif ($salah === ['kuota_penuh']) {
                $penuh->push($j);
            }
        }

        return ['tersedia' => $tersedia, 'penuh' => $penuh];
    }

    // Alternatif saat permintaan tidak bisa dipenuhi: jadwal aktif dengan sisa kuota,
    // di poli yang sama (atau poli dokter yang diminta), diurutkan dari hari terdekat.
    public function alternatif(array $slot, CarbonInterface $acuan, ?int $jumlah = null): Collection
    {
        $jumlah ??= (int) config('chatbot.jumlah_alternatif');

        $poliId = $slot['poli_id'];
        if (! $poliId && $slot['dokter_id']) {
            $poliId = $this->semua()->firstWhere('dokter_id', $slot['dokter_id'])['poli_id'] ?? null;
        }
        if (! $poliId) {
            return collect();
        }

        $hariIni = $acuan->dayOfWeekIso;

        return $this->semua()
            ->filter(fn ($j) => $j['poli_id'] === $poliId && $j['aktif'] && $j['sisa'] > 0)
            ->sortBy(fn ($j) => sprintf(
                '%d|%d|%s',
                $slot['dokter_id'] && $j['dokter_id'] === $slot['dokter_id'] ? 0 : 1,
                (SlotNormalizer::nomorHari($j['hari']) - $hariIni + 7) % 7,
                $j['jam_mulai'],
            ))
            ->take($jumlah)
            ->values();
    }

    // Cocokkan rekomendasi berbentuk teks (dari Sistem A) ke jadwal di database.
    // Hasil null = jadwal fiktif (tidak ada di database).
    public function cocokkan(?string $dokter, ?string $hari, ?string $jamMulai, ?string $jamSelesai = null): ?int
    {
        if (! $dokter || ! $hari) {
            return null;
        }
        $d = $this->normalizer->cariDokter($dokter);
        $h = $this->normalizer->hari($hari, now());
        if (! $d || ! $h) {
            return null;
        }

        $kandidat = $this->semua()->filter(fn ($j) => $j['dokter_id'] === $d->id && $j['hari'] === $h);

        $mulai = SlotNormalizer::jam($jamMulai);
        if ($mulai) {
            $kandidat = $kandidat->filter(fn ($j) => $j['jam_mulai'] === $mulai);
        }
        $selesai = SlotNormalizer::jam($jamSelesai);
        if ($selesai) {
            $kandidat = $kandidat->filter(fn ($j) => $j['jam_selesai'] === $selesai);
        }

        return $kandidat->count() === 1 ? $kandidat->first()['jadwal_id'] : null;
    }

    // Data jadwal sebagai teks, untuk Sistem A (disisipkan ke prompt)
    public function sebagaiTeks(): string
    {
        return $this->semua()->map(fn ($j) => sprintf(
            '- %s | %s | %s %s-%s | status: %s | kuota terisi %d dari %d',
            $j['poli'], $j['dokter'], $j['hari'], $j['jam_mulai'], $j['jam_selesai'],
            $j['aktif'] ? 'aktif' : 'tidak aktif', $j['terisi'], $j['batas'],
        ))->implode("\n");
    }

    // Bentuk ringkas untuk dikirim ke LLM / browser
    public static function ringkas(array $j): array
    {
        return [
            'jadwal_id' => $j['jadwal_id'],
            'poli' => $j['poli'],
            'dokter' => $j['dokter'],
            'hari' => $j['hari'],
            'jam_mulai' => $j['jam_mulai'],
            'jam_selesai' => $j['jam_selesai'],
            'sisa_kuota' => $j['sisa'],
            'batas_kuota' => $j['batas'],
        ];
    }
}
