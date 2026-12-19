<?php

namespace App\Console\Commands;

use App\Models\HasilUji;
use App\Models\SkenarioUji;
use App\Services\Chatbot\BaselineChatbot;
use App\Services\Chatbot\ChatResult;
use App\Services\Chatbot\Penilai;
use App\Services\Chatbot\ValidatedChatbot;
use App\Services\Llm\LlmClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

// php artisan chatbot:evaluasi --sistem=A --run=3
// php artisan chatbot:evaluasi --sistem=A,B --run=3 --jenis=poli_tidak_ada --ulang   (hanya satu jenis constraint)
// Menjalankan semua skenario ke sistem yang dipilih dan menilainya otomatis.
// Bisa dihentikan (Ctrl+C) lalu dilanjutkan: hasil yang sudah ada dilewati.
// PENTING: jalankan pada database hasil seeder yang sama, dan jangan ada pendaftaran baru
// selama evaluasi berjalan (kuota memengaruhi kunci jawaban).
class EvaluasiChatbot extends Command
{
    protected $signature = 'chatbot:evaluasi
        {--sistem=A,B : A, B, atau A,B}
        {--run=3 : Berapa kali tiap skenario dijalankan}
        {--limit= : Hanya N skenario pertama (untuk uji coba)}
        {--kode= : Hanya skenario dengan kode ini (boleh beberapa, pisahkan koma: S161,S162)}
        {--jenis= : Hanya jenis constraint ini (boleh beberapa, pisahkan koma: poli_tidak_ada,kuota)}
        {--jeda=0 : Jeda (milidetik) antar pertanyaan, untuk menghindari rate limit}
        {--ulang : Hapus hasil lama dan jalankan ulang}';

    protected $description = 'Jalankan skenario uji ke Sistem A / Sistem B dan nilai hasilnya';

    public function handle(Penilai $penilai, LlmClient $llm): int
    {
        $sistemList = array_filter(array_map('trim', explode(',', strtoupper($this->option('sistem')))));
        $jumlahRun = max(1, (int) $this->option('run'));

        $query = SkenarioUji::orderBy('kode');
        if ($kode = $this->option('kode')) {
            $query->whereIn('kode', array_map('trim', explode(',', $kode)));
        }
        if ($jenis = $this->option('jenis')) {
            $query->whereIn('jenis_constraint', array_map('trim', explode(',', $jenis)));
        }
        if ($limit = $this->option('limit')) {
            $query->limit((int) $limit);
        }
        $skenario = $query->get();

        if ($skenario->isEmpty()) {
            $this->error('Belum ada skenario. Jalankan chatbot:impor-skenario dulu.');

            return self::FAILURE;
        }

        $this->info("Model: {$llm->model()} | Skenario: {$skenario->count()} | Run: {$jumlahRun} | Sistem: ".implode(',', $sistemList));

        foreach ($sistemList as $sistem) {
            if (! in_array($sistem, ['A', 'B'], true)) {
                $this->error("Sistem tidak dikenal: {$sistem}");

                return self::FAILURE;
            }

            if ($this->option('ulang')) {
                HasilUji::where('sistem', $sistem)->where('model', $llm->model())->whereIn('id_skenario', $skenario->pluck('id'))->delete();
            }

            $chatbot = $sistem === 'A' ? app(BaselineChatbot::class) : app(ValidatedChatbot::class);
            $this->line("\n<options=bold>Sistem {$sistem}</>");
            $bar = $this->output->createProgressBar($skenario->count() * $jumlahRun);
            $bar->start();
            $benar = 0;
            $total = 0;

            for ($run = 1; $run <= $jumlahRun; $run++) {
                foreach ($skenario as $s) {
                    // Hasil disimpan per model. Hasil yang gagal karena error (koneksi, rate limit)
                    // diulang otomatis saat perintah dijalankan lagi.
                    $lama = HasilUji::where(['id_skenario' => $s->id, 'sistem' => $sistem, 'run_ke' => $run, 'model' => $llm->model()])->first();
                    if ($lama && ! $lama->error) {
                        $bar->advance();

                        continue;
                    }
                    $lama?->delete();

                    $acuan = Carbon::parse($s->tanggal_acuan->format('Y-m-d').' 08:00', config('chatbot.timezone'));
                    $error = null;
                    try {
                        $r = $chatbot->jawab($s->pertanyaan, $acuan);
                        $error = $r->debug['error'] ?? null;
                        if ($r->debug['batas_habis'] ?? false) {
                            $bar->clear();
                            $this->newLine();
                            $this->warn('Berhenti: '.$error);
                            $this->warn('Hasil yang sudah selesai tersimpan. Jalankan lagi perintah yang SAMA (tanpa --ulang) setelah batas request pulih untuk melanjutkan.');

                            return self::FAILURE;
                        }
                    } catch (Throwable $e) {
                        $r = new ChatResult($sistem, '');
                        $error = $e->getMessage();
                    }

                    $n = $penilai->nilai($s, $r);
                    if ($error) {
                        $n['benar'] = $n['constraint_ok'] = $n['sesuai_db'] = false;
                        $n['tolak_benar'] = $s->harus_tolak ? false : null;
                    }

                    HasilUji::create([
                        'id_skenario' => $s->id,
                        'sistem' => $sistem,
                        'run_ke' => $run,
                        'model' => $llm->model(),
                        'jawaban' => $r->jawaban,
                        'rekomendasi' => $r->rekomendasi,
                        'alternatif' => $r->alternatif,
                        'tidak_tersedia' => $r->tidakTersedia,
                        'benar' => $n['benar'],
                        'constraint_ok' => $n['constraint_ok'],
                        'sesuai_db' => $n['sesuai_db'],
                        'tolak_benar' => $n['tolak_benar'],
                        'catatan_penilaian' => $n['catatan'],
                        'latency_ms' => $r->latencyMs,
                        'jumlah_panggilan_llm' => $r->jumlahPanggilanLlm,
                        'jumlah_revisi' => $r->jumlahRevisi,
                        'error' => $error,
                        'debug' => $r->debug,
                    ]);

                    $total++;
                    $benar += $n['benar'] ? 1 : 0;
                    $bar->advance();

                    if ($jeda = (int) $this->option('jeda')) {
                        usleep($jeda * 1000);
                    }
                }
            }

            $bar->finish();
            $this->newLine();
            if ($total) {
                $this->line("Benar pada run ini: {$benar}/{$total}");
            }
        }

        $this->newLine();
        $this->info('Selesai. Lihat ringkasan dengan: php artisan chatbot:laporan');

        return self::SUCCESS;
    }
}
