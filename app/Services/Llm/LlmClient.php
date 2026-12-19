<?php

namespace App\Services\Llm;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

// SATU PINTU KE API LLM
// Memakai format "OpenAI-compatible" (/chat/completions), sehingga Ollama, Groq,
// Gemini, OpenRouter, dan OpenAI bisa dipakai hanya dengan mengganti .env.
// Sistem A dan Sistem B memakai client yang SAMA (model + temperature sama).
class LlmClient
{
    // Jumlah panggilan sejak reset (untuk mencatat berapa kali LLM dipanggil per jawaban)
    private int $jumlahPanggilan = 0;

    // Waktu (microtime) panggilan terakhir, untuk membatasi request per menit
    private static float $terakhir = 0.0;

    public function model(): string
    {
        return (string) config('chatbot.llm.model');
    }

    public function resetHitungan(): void
    {
        $this->jumlahPanggilan = 0;
    }

    public function jumlahPanggilan(): int
    {
        return $this->jumlahPanggilan;
    }

    // Kirim pesan, kembalikan JSON hasil LLM sebagai array.
    // $pesan = [['role' => 'system', 'content' => ...], ['role' => 'user', 'content' => ...]]
    // Hasil: ['data' => array hasil parse JSON, 'mentah' => teks asli dari LLM]
    public function chatJson(array $pesan): array
    {
        $teks = $this->chat($pesan, jsonMode: (bool) config('chatbot.llm.json_mode'));

        return ['data' => self::parseJson($teks), 'mentah' => $teks];
    }

    public function chat(array $pesan, bool $jsonMode = false): string
    {
        $body = [
            'model' => $this->model(),
            'messages' => $pesan,
            'temperature' => (float) config('chatbot.llm.temperature'),
        ];

        if ($jsonMode) {
            $body['response_format'] = ['type' => 'json_object'];
        }

        $url = rtrim((string) config('chatbot.llm.base_url'), '/').'/chat/completions';
        // Di web (widget) pasien sedang menunggu: retry dibatasi dan timeout dipendekkan,
        // supaya tidak melewati batas waktu eksekusi PHP. Perintah artisan (evaluasi)
        // boleh menunggu lebih lama untuk melewati rate limit.
        $diWeb = ! app()->runningInConsole();
        $maksRetry = (int) config($diWeb ? 'chatbot.llm.max_retry_web' : 'chatbot.llm.max_retry');
        $timeout = (int) config($diWeb ? 'chatbot.llm.timeout_web' : 'chatbot.llm.timeout');

        for ($percobaan = 0; ; $percobaan++) {
            $this->jumlahPanggilan++;
            if (! $diWeb) {
                $this->aturKecepatan();
            }

            try {
                $res = Http::withToken((string) config('chatbot.llm.api_key'))
                    ->acceptJson()
                    ->connectTimeout(5)
                    ->timeout($timeout)
                    ->post($url, $body);
            } catch (ConnectionException $e) {
                if ($percobaan >= $maksRetry || $diWeb) {
                    throw new RuntimeException("Tidak bisa terhubung ke LLM di {$url}. Pastikan Ollama berjalan atau CHATBOT_LLM_BASE_URL benar. Detail: ".$e->getMessage(), 0, $e);
                }
                $this->tunggu($percobaan, null);

                continue;
            }

            if ($res->successful()) {
                $isi = $res->json('choices.0.message.content');
                if (! is_string($isi)) {
                    throw new RuntimeException('Respons LLM tidak berisi teks: '.mb_substr($res->body(), 0, 300));
                }

                return $isi;
            }

            // Rate limit atau gangguan server -> tunggu lalu coba lagi.
            // Kalau provider meminta menunggu terlalu lama (batas harian), jangan ditunggu.
            $tungguLama = (int) ($res->header('Retry-After') ?: 0) > (int) config('chatbot.llm.maks_tunggu');
            if (($res->status() === 429 || $res->serverError()) && $percobaan < $maksRetry && ! $tungguLama) {
                $this->tunggu($percobaan, $res);

                continue;
            }

            if ($res->status() === 429) {
                throw new BatasRequestHabis('Batas request LLM habis (HTTP 429'
                    .($res->header('Retry-After') ? ', coba lagi setelah '.$res->header('Retry-After').' detik' : '').'): '
                    .mb_substr($res->body(), 0, 300));
            }

            throw new RuntimeException("LLM error HTTP {$res->status()}: ".mb_substr($res->body(), 0, 300));
        }
    }

    // Jaga jarak antar panggilan sesuai CHATBOT_LLM_RPM (0 = tanpa batas, misalnya Ollama)
    private function aturKecepatan(): void
    {
        $rpm = (int) config('chatbot.llm.rpm');
        if ($rpm <= 0 || app()->runningUnitTests()) {
            return;
        }
        $jarak = 60 / $rpm;
        $sisa = self::$terakhir + $jarak - microtime(true);
        if ($sisa > 0) {
            usleep((int) ($sisa * 1e6));
        }
        self::$terakhir = microtime(true);
    }

    private function tunggu(int $percobaan, ?Response $res): void
    {
        $detik = (int) ($res?->header('Retry-After') ?: 0);
        if ($detik <= 0) {
            $detik = min(60, 2 ** ($percobaan + 2)); // 4, 8, 16, 32, 60, 60 detik
        }

        if (! app()->runningUnitTests()) {
            sleep($detik);
        }
    }

    // LLM kadang membungkus JSON dengan ```json ... ``` atau teks lain.
    // Ambil objek JSON pertama yang valid.
    public static function parseJson(string $teks): array
    {
        $teks = trim($teks);
        $data = json_decode($teks, true);
        if (is_array($data)) {
            return $data;
        }

        $awal = strpos($teks, '{');
        $akhir = strrpos($teks, '}');
        if ($awal !== false && $akhir !== false && $akhir > $awal) {
            $data = json_decode(substr($teks, $awal, $akhir - $awal + 1), true);
            if (is_array($data)) {
                return $data;
            }
        }

        throw new RuntimeException('Output LLM bukan JSON yang valid: '.mb_substr($teks, 0, 300));
    }
}
