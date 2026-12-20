<?php

namespace App\Console\Commands;

use App\Models\HasilUji;
use App\Services\Chatbot\ChatResult;
use App\Services\Chatbot\Penilai;
use Illuminate\Console\Command;

// php artisan chatbot:nilai-ulang
// Menilai ulang SEMUA hasil yang sudah tersimpan (Sistem A dan B) dengan aturan Penilai terbaru,
// TANPA memanggil LLM lagi. Jawaban, rekomendasi, dan alternatif yang tersimpan tidak diubah;
// hanya kolom benar, constraint_ok, sesuai_db, tolak_benar, dan catatan_penilaian.
// Jalankan setiap kali Penilai.php berubah, supaya A dan B dinilai dengan aturan yang sama.
class NilaiUlangChatbot extends Command
{
    protected $signature = 'chatbot:nilai-ulang
        {--sistem=A,B : A, B, atau A,B}
        {--jenis= : Hanya jenis constraint ini (pisahkan koma)}
        {--model= : Hanya hasil model ini (default: semua model)}';

    protected $description = 'Nilai ulang hasil evaluasi yang tersimpan dengan aturan penilaian terbaru (tanpa LLM)';

    public function handle(Penilai $penilai): int
    {
        $sistem = array_filter(array_map('trim', explode(',', strtoupper($this->option('sistem')))));

        $query = HasilUji::with('skenario')->whereIn('sistem', $sistem);
        if ($model = $this->option('model')) {
            $query->where('model', $model);
        }
        if ($jenis = $this->option('jenis')) {
            $query->whereHas('skenario', fn ($q) => $q->whereIn('jenis_constraint', array_map('trim', explode(',', $jenis))));
        }
        $hasil = $query->get();

        if ($hasil->isEmpty()) {
            $this->error('Belum ada hasil yang bisa dinilai ulang.');

            return self::FAILURE;
        }

        $berubah = [];
        foreach ($hasil as $h) {
            $r = new ChatResult(
                sistem: $h->sistem,
                jawaban: (string) $h->jawaban,
                rekomendasi: $h->rekomendasi ?? [],
                alternatif: $h->alternatif ?? [],
                tidakTersedia: (bool) $h->tidak_tersedia,
            );
            $n = $penilai->nilai($h->skenario, $r);
            if ($h->error) {
                $n['benar'] = $n['constraint_ok'] = $n['sesuai_db'] = false;
                $n['tolak_benar'] = $h->skenario->harus_tolak ? false : null;
            }

            foreach (['benar', 'constraint_ok', 'sesuai_db', 'tolak_benar'] as $k) {
                if ($n[$k] !== $h->$k) {
                    $berubah["{$h->sistem}|{$k}"] = ($berubah["{$h->sistem}|{$k}"] ?? 0) + 1;
                }
            }

            $h->update([
                'benar' => $n['benar'],
                'constraint_ok' => $n['constraint_ok'],
                'sesuai_db' => $n['sesuai_db'],
                'tolak_benar' => $n['tolak_benar'],
                'catatan_penilaian' => $n['catatan'],
            ]);
        }

        $this->info("{$hasil->count()} hasil dinilai ulang.");
        if ($berubah === []) {
            $this->line('Tidak ada nilai yang berubah.');
        } else {
            ksort($berubah);
            $this->table(['Sistem', 'Metrik', 'Jumlah hasil (per run) yang nilainya berubah'],
                collect($berubah)->map(fn ($v, $k) => [...explode('|', $k), $v])->values()->all());
        }
        $this->line('Lihat ringkasan dengan: php artisan chatbot:laporan');

        return self::SUCCESS;
    }
}
