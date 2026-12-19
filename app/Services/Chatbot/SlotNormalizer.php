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

    // $pesan (opsional) = teks asli pasien. Jika diberikan, slot poli dari LLM dicocokkan
    // ulang dengan kata-kata pasien (lihat sesuaikanPoliDenganPesan).
    public function normalisasi(array $ekstrak, CarbonInterface $acuan, ?string $pesan = null): array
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

        if ($pesan !== null) {
            $slot = $this->sesuaikanPoliDenganPesan($slot, $pesan);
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

    // Kata yang biasa muncul setelah nama poli dalam pertanyaan, bukan bagian nama poli
    private const BUKAN_NAMA_POLI = [
        'ada', 'ad', 'apa', 'nggak', 'ngga', 'gak', 'ga', 'gk', 'g', 'tidak', 'hari', 'besok', 'besuk', 'lusa',
        'buka', 'yang', 'yg', 'di', 'ke', 'kak', 'min', 'dong', 'ya', 'masih', 'msh', 'pagi', 'siang', 'sore',
        'malam', 'jam', 'udah', 'udh', 'sudah', 'bisa', 'bs', 'kapan', 'kpn', 'setelah', 'sebelum', 'jadwal',
        'ini', 'itu', 'dokter', 'dktr', 'dr', 'praktik', 'praktek', 'kuota', 'full', 'penuh', 'senin', 'selasa',
        'rabu', 'kamis', 'jumat', 'sabtu', 'minggu', 'mau', 'mo', 'periksa', 'daftar', 'sekarang', 'kah',
    ];

    // PENCOCOKAN SLOT POLI DENGAN TEKS ASLI PASIEN (bagian validasi berbasis data Sistem B)
    // LLM pengurai diberi daftar poli, sehingga kadang "membantu" dengan mengganti poli yang
    // tidak ada (misal "poli paru") menjadi poli yang ada dan mirip. Akibatnya Sistem B
    // merekomendasikan jadwal padahal seharusnya menolak. Aturan di sini deterministik:
    //   1. Pasien menyebut poli yang ADA di database -> pakai poli itu.
    //   2. Pasien menyebut "poli <nama>" dan nama itu TIDAK ADA -> poli_tidak_dikenal,
    //      walaupun LLM memetakannya ke poli lain.
    //   3. Pasien tidak menyebut poli -> hasil LLM dipakai apa adanya.
    public function sesuaikanPoliDenganPesan(array $slot, string $pesan): array
    {
        $sebutan = $this->sebutanPoli($pesan);

        $ada = collect($sebutan)->first(fn ($x) => $x['poli'] !== null);
        if ($ada) {
            $slot['poli_id'] = $ada['poli']->id;
            $slot['poli_nama'] = $ada['poli']->nama_poli;
            $slot['poli_tidak_dikenal'] = null;

            return $slot;
        }

        $tidakAda = collect($sebutan)->first(fn ($x) => $x['tegas']);
        if ($tidakAda) {
            $slot['poli_tidak_dikenal'] = $slot['poli_id'] ? $tidakAda['teks'] : ($slot['poli_tidak_dikenal'] ?? $tidakAda['teks']);
            $slot['poli_id'] = null;
            $slot['poli_nama'] = null;
        }

        return $slot;
    }

    // Cari sebutan poli di pesan pasien.
    // tegas = diawali kata "poli"/"pli"/"poliklinik" (pasti nama poli, boleh dinyatakan tidak ada).
    // Sebutan lain ("dokter umum", "praktik anak", "spesialis anak") hanya dipakai jika cocok
    // dengan poli yang ada, karena "dokter X" bisa juga nama dokter.
    public function sebutanPoli(string $pesan): array
    {
        $t = Str::lower($pesan);
        preg_match_all('/\b(poli(?:klinik)?|pli|dokter|dktr|dr|spesialis|praktik|praktek)\.?\s+([a-z]+)(?:\s+([a-z]+))?/u', $t, $m, PREG_SET_ORDER);

        $hasil = [];
        foreach ($m as $x) {
            $tegas = in_array($x[1], ['poli', 'poliklinik', 'pli'], true);
            $kata1 = $x[2];
            $kata2 = $x[3] ?? null;
            if (in_array($kata1, self::BUKAN_NAMA_POLI, true)) {
                continue;
            }
            $dua = $kata2 && ! in_array($kata2, self::BUKAN_NAMA_POLI, true) ? "{$kata1} {$kata2}" : null;

            $poli = ($dua ? $this->cariPoli($dua) : null) ?? $this->cariPoli($kata1);
            $hasil[] = ['teks' => $dua ?? $kata1, 'poli' => $poli, 'tegas' => $tegas];
        }

        return $hasil;
    }

    public function cariPoli(string $teks): ?Poli
    {
        $cari = self::sederhanakanPoli($teks);
        if ($cari === '') {
            return null;
        }

        $sinonim = config('chatbot.sinonim_poli', []);

        $kandidat = $this->daftarPoli()->filter(function (Poli $p) use ($cari, $sinonim) {
            $nama = self::sederhanakanPoli($p->nama_poli);

            return $nama === $cari
                || str_contains($nama, $cari) && mb_strlen($cari) >= 4
                || str_contains($cari, $nama)
                || levenshtein($nama, $cari) <= (mb_strlen($nama) >= 6 ? 2 : 1)
                || self::tokenCocok($cari, $nama)
                || in_array($cari, array_map(fn ($s) => Str::lower($s), $sinonim[$p->nama_poli] ?? []), true);
        });

        return $kandidat->count() === 1 ? $kandidat->first() : null;
    }

    // Singkatan / typo per kata: "peny dalam" -> "penyakit dalam".
    // Setiap kata yang dicari harus awalan (min. 4 huruf) atau beda 1 huruf (min. 4 huruf)
    // dari salah satu kata nama poli.
    private static function tokenCocok(string $cari, string $nama): bool
    {
        $tokenNama = explode(' ', $nama);
        foreach (explode(' ', $cari) as $c) {
            if (mb_strlen($c) < 4) {
                return false;
            }
            $cocok = false;
            foreach ($tokenNama as $n) {
                if (str_starts_with($n, $c) || levenshtein($c, $n) <= 1) {
                    $cocok = true;
                    break;
                }
            }
            if (! $cocok) {
                return false;
            }
        }

        return true;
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
        $t = preg_replace('/\b(poli(klinik)?|pli)\b/u', '', $t);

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
