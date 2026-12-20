<?php

namespace App\Console\Commands;

use App\Services\Llm\LlmClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

// php artisan chatbot:cek-llm
// Cek koneksi ke provider LLM di .env sebelum evaluasi:
//   1. daftar model yang tersedia untuk API key ini (endpoint /models)
//   2. satu panggilan uji dengan mode JSON + temperature dari .env
class CekLlm extends Command
{
    protected $signature = 'chatbot:cek-llm {--semua-model : Tampilkan semua model, bukan hanya yang namanya mirip}';

    protected $description = 'Cek koneksi, daftar model, dan satu panggilan uji ke LLM di .env';

    public function handle(LlmClient $llm): int
    {
        $base = rtrim((string) config('chatbot.llm.base_url'), '/');
        $this->line("Base URL : {$base}");
        $this->line("Model    : {$llm->model()}");
        $this->line('RPM      : '.((int) config('chatbot.llm.rpm') ?: 'tanpa batas'));

        try {
            $res = Http::withToken((string) config('chatbot.llm.api_key'))->acceptJson()->timeout(20)->get("{$base}/models");
            $ids = collect($res->json('data') ?? [])->pluck('id')->map(fn ($id) => preg_replace('#^models/#', '', $id))->sort()->values();
            if ($res->successful() && $ids->isNotEmpty()) {
                $cocok = $this->option('semua-model') ? $ids : $ids->filter(fn ($id) => preg_match('/flash|llama|gpt-oss|qwen|gemma/i', $id));
                $this->line("\nModel tersedia ({$cocok->count()} dari {$ids->count()}):");
                $cocok->each(fn ($id) => $this->line('  - '.$id.($id === $llm->model() ? '   <-- dipakai' : '')));
                if (! $ids->contains($llm->model())) {
                    $this->warn("\nModel \"{$llm->model()}\" tidak ada di daftar. Periksa CHATBOT_LLM_MODEL.");
                }
            } else {
                $this->warn("Daftar model tidak bisa diambil (HTTP {$res->status()}): ".mb_substr($res->body(), 0, 200));
            }
        } catch (Throwable $e) {
            $this->warn('Daftar model tidak bisa diambil: '.$e->getMessage());
        }

        $this->line("\nPanggilan uji...");
        $mulai = microtime(true);
        try {
            $hasil = $llm->chatJson([
                ['role' => 'system', 'content' => 'Keluarkan HANYA JSON {"ok": true, "jawaban": "<sapa pasien singkat>"}.'],
                ['role' => 'user', 'content' => 'halo'],
            ]);
        } catch (Throwable $e) {
            $this->error('GAGAL: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info(sprintf('OK (%.1f detik): %s', microtime(true) - $mulai, mb_substr($hasil['mentah'], 0, 200)));

        return self::SUCCESS;
    }
}
