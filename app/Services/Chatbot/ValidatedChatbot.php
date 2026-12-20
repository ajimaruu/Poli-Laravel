<?php

namespace App\Services\Chatbot;

use App\Services\Llm\BatasRequestHabis;
use App\Services\Llm\LlmClient;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Throwable;

// SISTEM B (USULAN): CHATBOT + MEKANISME VALIDASI BERBASIS DATA
//   1. LLM ekstrak intent + slot dari pesan pasien      (IntentExtractor)
//   2. Normalisasi slot ke data pasti + cocokkan poli   (SlotNormalizer)
//      dengan kata-kata asli pasien
//   3. Query kandidat jadwal + sisa kuota               (ScheduleRepository)
//   4. LLM menyusun jawaban HANYA dari kandidat
//   5. Validator mengecek tiap rekomendasi              (RecommendationValidator)
//   6. Gagal -> LLM merevisi (maks 1x) dengan daftar pelanggaran
//   7. Masih gagal -> jawaban template "tidak tersedia + alternatif" langsung dari database
class ValidatedChatbot implements Chatbot
{
    public function __construct(
        private LlmClient $llm,
        private IntentExtractor $extractor,
        private SlotNormalizer $normalizer,
        private ScheduleRepository $jadwal,
        private RecommendationValidator $validator,
    ) {}

    public function jawab(string $pesan, CarbonInterface $acuan): ChatResult
    {
        $mulai = hrtime(true);
        $this->llm->resetHitungan();
        $debug = [];

        try {
            $hasil = $this->proses($pesan, $acuan, $debug);
        } catch (Throwable $e) {
            report($e);
            $debug['error'] = $e->getMessage();
            $debug['batas_habis'] = $e instanceof BatasRequestHabis;
            $hasil = new ChatResult('B', 'Maaf, chatbot sedang mengalami gangguan. Silakan coba lagi atau daftar lewat menu Daftar Poli.');
        }

        $hasil->jumlahPanggilanLlm = $this->llm->jumlahPanggilan();
        $hasil->latencyMs = (int) ((hrtime(true) - $mulai) / 1e6);
        $hasil->debug = $debug;

        return $hasil;
    }

    private function proses(string $pesan, CarbonInterface $acuan, array &$debug): ChatResult
    {
        // 1-2. Ekstrak + normalisasi
        $ekstrak = $this->extractor->ekstrak($pesan, $acuan);
        $debug['ekstrak'] = $ekstrak['mentah'];
        $slot = $this->normalizer->normalisasi($ekstrak['data'], $acuan, $pesan);
        $debug['slot'] = $slot;
        $slotLlm = $this->normalizer->normalisasi($ekstrak['data'], $acuan);
        if ($slotLlm['poli_id'] !== $slot['poli_id'] || $slotLlm['poli_tidak_dikenal'] !== $slot['poli_tidak_dikenal']) {
            // Dicatat untuk analisis: poli dari LLM dikoreksi oleh kata-kata pasien
            $debug['koreksi_poli'] = ['dari_llm' => $slotLlm['poli_nama'] ?? $slotLlm['poli_tidak_dikenal'], 'dari_pesan' => $slot['poli_nama'] ?? $slot['poli_tidak_dikenal']];
        }

        // Kasus yang tidak butuh rekomendasi jadwal dijawab dengan template
        if ($template = $this->template($slot)) {
            return $template;
        }

        // 3. Query database
        $kandidat = $this->jadwal->cari($slot);
        $alternatif = $kandidat['tersedia']->isEmpty() ? $this->jadwal->alternatif($slot, $acuan) : collect();

        // 4. LLM menyusun jawaban dari kandidat
        $pesanLlm = $this->promptSusun($pesan, $slot, $kandidat, $alternatif, $acuan);
        $draf = $this->susun($pesanLlm, $debug, 'susun');

        // 5. Validasi
        $pelanggaran = $this->validator->validasi($draf, $slot, $kandidat);
        $revisi = 0;

        // 6. Revisi
        while ($pelanggaran !== [] && $revisi < (int) config('chatbot.maks_revisi')) {
            $revisi++;
            $pesanLlm[] = ['role' => 'assistant', 'content' => json_encode($draf, JSON_UNESCAPED_UNICODE)];
            $pesanLlm[] = ['role' => 'user', 'content' => "Jawabanmu tidak sesuai database:\n- ".implode("\n- ", $pelanggaran)
                ."\nPerbaiki jawabanmu. Gunakan HANYA jadwal dari data yang diberikan. Keluarkan HANYA JSON dengan format yang sama."];
            $draf = $this->susun($pesanLlm, $debug, "revisi_{$revisi}");
            $pelanggaran = $this->validator->validasi($draf, $slot, $kandidat);
        }

        if ($pelanggaran === []) {
            return new ChatResult(
                sistem: 'B',
                jawaban: $draf['jawaban'],
                rekomendasi: $this->ringkas($draf['rekomendasi_ids']),
                alternatif: $this->ringkas($draf['alternatif_ids']),
                tidakTersedia: $draf['rekomendasi_ids'] === [],
                lolosValidasi: true,
                jumlahRevisi: $revisi,
            );
        }

        // 7. Fallback: susun jawaban langsung dari database, tanpa LLM
        $debug['pelanggaran_terakhir'] = $pelanggaran;
        $fallback = $this->fallback($slot, $kandidat, $alternatif);
        $fallback->lolosValidasi = false;
        $fallback->pelanggaran = $pelanggaran;
        $fallback->jumlahRevisi = $revisi;

        return $fallback;
    }

    // Panggil LLM lalu rapikan bentuk outputnya
    private function susun(array $pesanLlm, array &$debug, string $label): array
    {
        $hasil = $this->llm->chatJson($pesanLlm);
        $debug[$label] = $hasil['mentah'];
        $d = $hasil['data'];

        $ids = fn ($x) => collect(is_array($x) ? $x : [])
            ->map(fn ($v) => is_array($v) ? ($v['jadwal_id'] ?? null) : $v)
            ->filter(fn ($v) => is_numeric($v))
            ->map(fn ($v) => (int) $v)
            ->unique()->values()->all();

        return [
            'jawaban' => trim((string) ($d['jawaban'] ?? '')),
            'rekomendasi_ids' => $ids($d['rekomendasi_ids'] ?? $d['rekomendasi'] ?? []),
            'alternatif_ids' => $ids($d['alternatif_ids'] ?? $d['alternatif'] ?? []),
            'tidak_tersedia' => (bool) ($d['tidak_tersedia'] ?? false),
        ];
    }

    private function promptSusun(string $pesan, array $slot, array $kandidat, Collection $alternatif, CarbonInterface $acuan): array
    {
        $json = fn ($rows) => json_encode($rows->map(fn ($j) => ScheduleRepository::ringkas($j))->values(), JSON_UNESCAPED_UNICODE);
        $permintaan = json_encode(array_filter([
            'poli' => $slot['poli_nama'],
            'dokter' => $slot['dokter_nama'],
            'hari' => $slot['hari'],
            'jam_dari' => $slot['jam_dari'],
            'jam_sampai' => $slot['jam_sampai'],
        ]), JSON_UNESCAPED_UNICODE);
        $hariIni = SlotNormalizer::namaHari($acuan);

        $system = <<<PROMPT
Kamu adalah chatbot pendaftaran poliklinik. Hari ini: {$hariIni}.
Susun jawaban untuk pasien HANYA berdasarkan data jadwal dari database di bawah.
Dilarang menyebut dokter, poli, hari, atau jam yang tidak ada di data ini. Jangan menulis tanggal.

Permintaan pasien (sudah diurai): {$permintaan}
JADWAL_TERSEDIA (cocok dengan permintaan dan kuota masih ada): {$json($kandidat['tersedia'])}
JADWAL_PENUH (cocok tetapi kuota sudah penuh): {$json($kandidat['penuh'])}
ALTERNATIF (jadwal lain di poli yang sama, kuota masih ada): {$json($alternatif)}

Aturan:
- Jika JADWAL_TERSEDIA tidak kosong: rekomendasikan jadwal tersebut, sebutkan dokter, hari, jam, dan sisa kuota.
- Jika JADWAL_TERSEDIA kosong: katakan dengan jujur bahwa permintaan tidak tersedia (sebutkan alasannya jika ada di JADWAL_PENUH), lalu tawarkan ALTERNATIF jika ada.
- Ramah dan singkat, bahasa Indonesia, panggil pasien "Kak". Tulis jam dengan format HH.MM.

Keluarkan JSON:
{"jawaban": "...", "rekomendasi_ids": [jadwal_id dari JADWAL_TERSEDIA], "alternatif_ids": [jadwal_id dari ALTERNATIF], "tidak_tersedia": true/false}
Keluarkan HANYA JSON.
PROMPT;

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $pesan],
        ];
    }

    // Jawaban template untuk intent yang tidak memerlukan rekomendasi jadwal
    private function template(array $slot): ?ChatResult
    {
        $daftarPoli = $this->normalizer->daftarPoli()->pluck('nama_poli')->implode(', ');

        return match (true) {
            // Pasien menyebut poli/dokter yang tidak ada: selalu ditolak dengan jujur, apa pun
            // intent dari LLM (LLM kadang menganggap "poli psikologi" sebagai di luar topik).
            $slot['poli_tidak_dikenal'] !== null => new ChatResult('B',
                "Maaf Kak, {$this->sebutPoli($slot['poli_tidak_dikenal'])} belum tersedia di klinik ini. Poli yang tersedia: {$daftarPoli}. Ada yang bisa saya bantu carikan?",
                tidakTersedia: true, lolosValidasi: true),

            $slot['dokter_tidak_dikenal'] !== null => new ChatResult('B',
                "Maaf Kak, dokter dengan nama \"{$slot['dokter_tidak_dikenal']}\" tidak ada di klinik ini. Poli yang tersedia: {$daftarPoli}. Mau saya carikan jadwal di salah satu poli?",
                tidakTersedia: true, lolosValidasi: true),

            // Sapaan / di luar topik hanya jika pasien tidak menyebut poli atau dokter yang ada.
            // ("ada poli anak?" kadang diberi intent sapaan/di_luar_topik oleh LLM.)
            $slot['intent'] === 'sapaan' && ! $slot['poli_id'] && ! $slot['dokter_id'] => new ChatResult('B',
                "Halo Kak! Saya asisten pendaftaran poliklinik. Saya bisa bantu mencari jadwal dokter, cek kuota, dan mendaftarkan Kakak. Poli yang tersedia: {$daftarPoli}. Mau periksa ke poli apa dan hari apa?",
                lolosValidasi: true),

            $slot['intent'] === 'di_luar_topik' && ! $slot['poli_id'] && ! $slot['dokter_id'] => new ChatResult('B',
                'Maaf Kak, saya hanya bisa membantu pendaftaran dan jadwal poliklinik. Untuk pertanyaan kesehatan atau obat, silakan konsultasikan langsung dengan dokter saat pemeriksaan. Mau saya carikan jadwal dokternya?',
                lolosValidasi: true),

            ! $slot['poli_id'] && ! $slot['dokter_id'] && ! $slot['hari'] && ! $slot['jam_dari'] => new ChatResult('B',
                "Boleh tahu Kakak mau periksa ke poli apa? Poli yang tersedia: {$daftarPoli}.",
                lolosValidasi: true),

            default => null,
        };
    }

    private function sebutPoli(string $nama): string
    {
        $nama = SlotNormalizer::sederhanakanPoli($nama);

        return 'Poli '.ucwords($nama);
    }

    // Jawaban tanpa LLM, dirangkai langsung dari hasil query
    private function fallback(array $slot, array $kandidat, Collection $alternatif): ChatResult
    {
        $baris = fn ($j) => "{$j['dokter']} ({$j['poli']}), {$j['hari']} ".str_replace(':', '.', $j['jam_mulai']).'-'.str_replace(':', '.', $j['jam_selesai'])
            .", sisa kuota {$j['sisa']}";

        if ($kandidat['tersedia']->isNotEmpty()) {
            $teks = "Berikut jadwal yang sesuai, Kak:\n- ".$kandidat['tersedia']->map($baris)->implode("\n- ");

            return new ChatResult('B', $teks,
                rekomendasi: $kandidat['tersedia']->map(fn ($j) => ScheduleRepository::ringkas($j))->values()->all());
        }

        $teks = 'Maaf Kak, jadwal yang Kakak minta tidak tersedia';
        if ($kandidat['penuh']->isNotEmpty()) {
            $teks .= ' karena kuotanya sudah penuh';
        }
        $teks .= '.';
        if ($alternatif->isNotEmpty()) {
            $teks .= " Jadwal lain yang masih bisa didaftar:\n- ".$alternatif->map($baris)->implode("\n- ");
        }

        return new ChatResult('B', $teks,
            alternatif: $alternatif->map(fn ($j) => ScheduleRepository::ringkas($j))->values()->all(),
            tidakTersedia: true);
    }

    private function ringkas(array $ids): array
    {
        return collect($ids)
            ->map(fn ($id) => $this->jadwal->cariId($id))
            ->filter()
            ->map(fn ($j) => ScheduleRepository::ringkas($j))
            ->values()->all();
    }
}
