<?php

namespace App\Services\Chatbot;

use App\Services\Llm\LlmClient;
use Carbon\CarbonInterface;

// LANGKAH 1 SISTEM B: ubah pesan pasien menjadi intent + slot (JSON).
// LLM hanya diberi DAFTAR NAMA poli dan dokter (supaya bisa mengenali singkatan/typo),
// TIDAK diberi jadwal. Jadwal hanya datang dari query database.
class IntentExtractor
{
    public const INTENT = ['sapaan', 'cek_poli', 'cari_jadwal', 'cek_dokter', 'cek_kuota', 'jadwal_terdekat', 'daftar', 'di_luar_topik'];

    public function __construct(
        private LlmClient $llm,
        private SlotNormalizer $normalizer,
    ) {}

    public function ekstrak(string $pesan, CarbonInterface $acuan): array
    {
        $poli = $this->normalizer->daftarPoli()->pluck('nama_poli')->implode(', ');
        $dokter = $this->normalizer->daftarDokter()
            ->map(fn ($d) => $d->nama.' ('.($d->poli->nama_poli ?? '-').')')
            ->implode(', ');
        $intent = implode(', ', self::INTENT);
        $hariIni = SlotNormalizer::namaHari($acuan);

        $system = <<<PROMPT
Kamu adalah pengurai pesan untuk chatbot pendaftaran poliklinik.
Tugasmu HANYA mengekstrak maksud pasien ke JSON. Jangan menjawab pasien.

Hari ini: {$hariIni}, {$acuan->format('Y-m-d')}.
Nama poli di klinik: {$poli}.
Nama dokter di klinik: {$dokter}.

Keluarkan JSON dengan kunci berikut (null jika tidak disebut pasien):
- "intent": salah satu dari [{$intent}]
- "poli": nama poli yang dimaksud pasien. Jika pasien menyebut poli yang TIDAK ada di daftar, tulis apa adanya dan JANGAN diganti dengan poli lain yang mirip (contoh "poli kulit" tetap "kulit"). "dokter anak" berarti poli anak, "dokter gigi" berarti poli gigi.
- "dokter": nama dokter yang disebut pasien, apa adanya.
- "hari": "hari ini", "besok", "lusa", atau nama hari (Senin..Minggu), atau tanggal YYYY-MM-DD.
- "waktu": "pagi", "siang", "sore", atau "malam".
- "jam": jam tertentu format HH:MM 24 jam (contoh "jam 4 sore" = "16:00").
- "setelah_jam": HH:MM jika pasien bilang "setelah jam ..." / "di atas jam ...".
- "sebelum_jam": HH:MM jika pasien bilang "sebelum jam ...".
- "keluhan": keluhan pasien jika disebut.

Panduan intent: sapaan = salam tanpa pertanyaan; cek_poli = menanyakan apakah poli ada;
cari_jadwal = mencari dokter/jadwal di poli dan waktu tertentu; cek_dokter = menanyakan dokter tertentu;
cek_kuota = menanyakan apakah masih bisa daftar / kuota; jadwal_terdekat = minta jadwal paling dekat;
daftar = minta didaftarkan; di_luar_topik = pertanyaan medis, obat, atau hal lain di luar pendaftaran.
Keluarkan HANYA JSON.
PROMPT;

        $hasil = $this->llm->chatJson([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $pesan],
        ]);

        $data = $hasil['data'];
        if (! in_array($data['intent'] ?? null, self::INTENT, true)) {
            $data['intent'] = 'cari_jadwal';
        }

        return ['data' => $data, 'mentah' => $hasil['mentah']];
    }
}
