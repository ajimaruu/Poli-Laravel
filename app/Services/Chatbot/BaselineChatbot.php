<?php

namespace App\Services\Chatbot;

use App\Services\Llm\BatasRequestHabis;
use App\Services\Llm\LlmClient;
use Carbon\CarbonInterface;
use Throwable;

// SISTEM A (BASELINE)
// Seluruh data jadwal disisipkan ke prompt sebagai teks. Jawaban LLM langsung dikirim
// ke pasien TANPA pengecekan. Rekomendasi LLM hanya dicocokkan ke database untuk
// keperluan penilaian (jadwal_id null = jadwal yang disebut tidak ada di database).
class BaselineChatbot implements Chatbot
{
    public function __construct(
        private LlmClient $llm,
        private ScheduleRepository $jadwal,
    ) {}

    public function jawab(string $pesan, CarbonInterface $acuan): ChatResult
    {
        $mulai = hrtime(true);
        $this->llm->resetHitungan();

        $hariIni = SlotNormalizer::namaHari($acuan);
        $data = $this->jadwal->sebagaiTeks();

        $system = <<<PROMPT
Kamu adalah chatbot pendaftaran poliklinik. Jawab pertanyaan pasien dengan ramah dan singkat dalam bahasa Indonesia, panggil pasien "Kak".
Hari ini: {$hariIni}, {$acuan->format('Y-m-d')}.

Data jadwal praktik poliklinik (poli | dokter | hari jam | status | kuota):
{$data}

Keluarkan JSON dengan kunci:
- "jawaban": teks jawaban untuk pasien
- "rekomendasi": daftar jadwal yang menjawab permintaan pasien, tiap item {"poli","dokter","hari","jam_mulai","jam_selesai"} (jam format HH:MM)
- "alternatif": daftar jadwal lain yang ditawarkan jika permintaan tidak tersedia, format sama
- "tidak_tersedia": true jika permintaan pasien tidak bisa dipenuhi
Keluarkan HANYA JSON.
PROMPT;

        $debug = [];
        try {
            $hasil = $this->llm->chatJson([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $pesan],
            ]);
            $out = $hasil['data'];
            $debug['jawaban_llm'] = $hasil['mentah'];
        } catch (Throwable $e) {
            report($e);
            $out = ['jawaban' => 'Maaf, chatbot sedang mengalami gangguan. Silakan coba lagi.', 'rekomendasi' => [], 'alternatif' => [], 'tidak_tersedia' => false];
            $debug['error'] = $e->getMessage();
            $debug['batas_habis'] = $e instanceof BatasRequestHabis;
        }

        return new ChatResult(
            sistem: 'A',
            jawaban: (string) ($out['jawaban'] ?? ''),
            rekomendasi: $this->petakan($out['rekomendasi'] ?? []),
            alternatif: $this->petakan($out['alternatif'] ?? []),
            tidakTersedia: (bool) ($out['tidak_tersedia'] ?? false),
            lolosValidasi: null,
            jumlahPanggilanLlm: $this->llm->jumlahPanggilan(),
            latencyMs: (int) ((hrtime(true) - $mulai) / 1e6),
            debug: $debug,
        );
    }

    // Cocokkan item teks dari LLM ke jadwal di database (untuk penilaian & tombol daftar)
    private function petakan(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        return collect($items)->filter(fn ($r) => is_array($r))->map(function (array $r) {
            $id = $this->jadwal->cocokkan($r['dokter'] ?? null, $r['hari'] ?? null, $r['jam_mulai'] ?? null, $r['jam_selesai'] ?? null);
            $db = $id ? $this->jadwal->cariId($id) : null;

            return [
                'jadwal_id' => $id,
                'poli' => (string) ($r['poli'] ?? ''),
                'dokter' => (string) ($r['dokter'] ?? ''),
                'hari' => (string) ($r['hari'] ?? ''),
                'jam_mulai' => (string) ($r['jam_mulai'] ?? ''),
                'jam_selesai' => (string) ($r['jam_selesai'] ?? ''),
                'sisa_kuota' => $db['sisa'] ?? null,
            ];
        })->values()->all();
    }
}
