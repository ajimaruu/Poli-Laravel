<?php

namespace App\Services\Chatbot;

use App\Models\Poli;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

// NORMALISASI SLOT
// LLM hanya mengekstrak kata-kata pasien ("besok", "sore", "drg rina", "poli gigi").
// Kelas ini yang mengubahnya menjadi nilai pasti dari database:
//   hari    -> Senin..Minggu (berdasarkan tanggal acuan)
//   jam     -> rentang HH:MM
//   poli    -> id + nama poli yang BENAR-BENAR ada
//   dokter  -> id + nama dokter yang BENAR-BENAR ada
// Kalau nama tidak cocok dengan data mana pun, slot dikosongkan dan ditandai
// "tidak_dikenal" -> tidak pernah ditebak.
class SlotNormalizer
{
    public const HARI = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];

    private ?Collection $poli = null;

    private ?Collection $dokter = null;

    public function normalisasi(array $ekstrak, CarbonInterface $acuan): array
    {
        $slot = [
            'intent' => (string) ($ekstrak['intent'] ?? 'cari_jadwal'),
            'poli_id' => null,
            'poli_nama' => null,
            'poli_tidak_dikenal' => null,
            'dokter_id' => null,
            'dokter_nama' => null,
            'dokter_tidak_dikenal' => null,
            'hari' => null,
            'jam_dari' => null,
            'jam_sampai' => null,
        ];

        if ($teks = $this->teks($ekstrak['poli'] ?? null)) {
            $poli = $this->cariPoli($teks);
            if ($poli) {
                $slot['poli_id'] = $poli->id;
                $slot['poli_nama'] = $poli->nama_poli;
            } else {
                $slot['poli_tidak_dikenal'] = $teks;
            }
        }

        if ($teks = $this->teks($ekstrak['dokter'] ?? null)) {
            $dokter = $this->cariDokter($teks);
            if ($dokter) {
                $slot['dokter_id'] = $dokter->id;
                $slot['dokter_nama'] = $dokter->nama;
            } else {
                $slot['dokter_tidak_dikenal'] = $teks;
            }
        }

        $slot['hari'] = $this->hari($this->teks($ekstrak['hari'] ?? null), $acuan);

        [$slot['jam_dari'], $slot['jam_sampai']] = $this->rentangJam($ekstrak);

        return $slot;
    }

    // ---------- hari ----------

    public function hari(?string $teks, CarbonInterface $acuan): ?string
    {
        if ($teks === null) {
            return null;
        }

        $t = Str::lower(trim($teks));
        $geser = match (true) {
            in_array($t, ['hari ini', 'sekarang', 'today'], true) => 0,
            in_array($t, ['besok', 'besuk', 'tomorrow'], true) => 1,
            $t === 'lusa' => 2,
            default => null,
        };
        if ($geser !== null) {
            return self::namaHari($acuan->copy()->addDays($geser));
        }

        // Tanggal lengkap, misalnya 2026-12-19
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)) {
            return self::namaHari($acuan->copy()->setDateFrom(Carbon::parse($t)));
        }

        // Nama hari, toleran typo 1 huruf ("kmis", "jum'at")
        $t = str_replace(["'", '`'], '', $t);
        foreach (self::HARI as $hari) {
            $h = Str::lower($hari);
            if ($t === $h || str_contains($t, $h) || levenshtein($t, $h) <= 1) {
                return $hari;
            }
        }

        return null;
    }

    public static function namaHari(CarbonInterface $tanggal): string
    {
        return self::HARI[$tanggal->dayOfWeekIso - 1];
    }

    // Senin = 1 ... Minggu = 7
    public static function nomorHari(string $hari): int
    {
        return array_search($hari, self::HARI, true) + 1;
    }

    // ---------- jam ----------

    // Hasil [jam_dari, jam_sampai]. Kalau keduanya sama, artinya satu titik jam
    // ("jam 4 sore" -> 16:00-16:00): jadwal harus mencakup jam itu.
    public function rentangJam(array $ekstrak): array
    {
        $jam = self::jam($ekstrak['jam'] ?? null);
        if ($jam) {
            return [$jam, $jam];
        }

        $setelah = self::jam($ekstrak['setelah_jam'] ?? null);
        $sebelum = self::jam($ekstrak['sebelum_jam'] ?? null);
        if ($setelah || $sebelum) {
            return [$setelah ?? '00:00', $sebelum ?? '23:59'];
        }

        $waktu = Str::lower((string) $this->teks($ekstrak['waktu'] ?? null));
        $rentang = config('chatbot.rentang_waktu');
        if (isset($rentang[$waktu])) {
            return $rentang[$waktu];
        }

        return [null, null];
    }

    // Terima "16:00", "16.00", "16", "4 sore" -> "16:00"
    public static function jam(mixed $nilai): ?string
    {
        if ($nilai === null || $nilai === '') {
            return null;
        }
        $t = Str::lower(trim((string) $nilai));

        if (! preg_match('/(\d{1,2})(?:[:.](\d{2}))?/', $t, $m)) {
            return null;
        }
        $h = (int) $m[1];
        $menit = isset($m[2]) ? (int) $m[2] : 0;

        if ($h < 12 && (str_contains($t, 'sore') || str_contains($t, 'malam') || str_contains($t, 'pm'))) {
            $h += 12;
        } elseif ($h < 12 && str_contains($t, 'siang') && $h <= 3) {
            $h += 12;
        }

        if ($h > 23 || $menit > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $h, $menit);
    }

    // ---------- poli & dokter ----------

    public function cariPoli(string $teks): ?Poli
    {
        $cari = self::sederhanakanPoli($teks);
        if ($cari === '') {
            return null;
        }

        $kandidat = $this->daftarPoli()->filter(function (Poli $p) use ($cari) {
            $nama = self::sederhanakanPoli($p->nama_poli);

            return $nama === $cari
                || str_contains($nama, $cari) && mb_strlen($cari) >= 4
                || str_contains($cari, $nama)
                || levenshtein($nama, $cari) <= (mb_strlen($nama) >= 6 ? 2 : 1);
        });

        return $kandidat->count() === 1 ? $kandidat->first() : null;
    }

    public function cariDokter(string $teks): ?User
    {
        $cari = self::tokenNama($teks);
        if ($cari === []) {
            return null;
        }

        // Cocok persis dulu ("rina" -> Rina Wulandari). Toleransi typo 1 huruf hanya dipakai
        // jika tidak ada yang cocok persis (supaya "rina" tidak ikut cocok dengan "Lina").
        foreach ([false, true] as $toleranTypo) {
            $kandidat = $this->daftarDokter()->filter(function (User $d) use ($cari, $toleranTypo) {
                $token = self::tokenNama($d->nama);
                foreach ($cari as $c) {
                    $cocok = false;
                    foreach ($token as $t) {
                        if ($c === $t || ($toleranTypo && mb_strlen($c) >= 4 && levenshtein($c, $t) <= 1)) {
                            $cocok = true;
                            break;
                        }
                    }
                    if (! $cocok) {
                        return false;
                    }
                }

                return true;
            });

            if ($kandidat->isNotEmpty()) {
                break;
            }
        }

        return $kandidat->count() === 1 ? $kandidat->first() : null;
    }

    public function daftarPoli(): Collection
    {
        return $this->poli ??= Poli::orderBy('nama_poli')->get();
    }

    public function daftarDokter(): Collection
    {
        return $this->dokter ??= User::where('role', 'dokter')->with('poli')->orderBy('nama')->get();
    }

    public static function sederhanakanPoli(string $nama): string
    {
        $t = Str::lower(trim($nama));
        $t = preg_replace('/\bpoli(klinik)?\b/u', '', $t);

        return trim(preg_replace('/\s+/', ' ', $t));
    }

    // "drg. Sari Lestari, Sp.KG" -> ['sari', 'lestari']
    public static function tokenNama(string $nama): array
    {
        $t = Str::lower($nama);
        $t = preg_replace('/,.*$/u', '', $t);                          // buang gelar belakang
        $t = preg_replace('/\b(dr|drg|dokter|dok|prof|sp)\b\.?/u', ' ', $t);
        $t = preg_replace('/[^a-z\s]/u', ' ', $t);

        return array_values(array_filter(preg_split('/\s+/', $t), fn ($x) => mb_strlen($x) >= 3));
    }

    private function teks(mixed $nilai): ?string
    {
        if (! is_string($nilai)) {
            return null;
        }
        $nilai = trim($nilai);

        return $nilai === '' || in_array(Str::lower($nilai), ['null', 'none', '-'], true) ? null : $nilai;
    }
}
