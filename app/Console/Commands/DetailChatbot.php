<?php

namespace App\Console\Commands;

use App\Models\HasilUji;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

// php artisan chatbot:detail --jenis=poli_tidak_ada
// Ekspor jawaban per skenario per run (untuk analisis kesalahan / lampiran laporan):
// pertanyaan, kunci, jawaban chatbot, rekomendasi, alternatif, nilai, catatan penilai,
// dan (Sistem B) slot hasil ekstraksi + koreksi poli.
class DetailChatbot extends Command
{
    protected $signature = 'chatbot:detail
        {--sistem=A,B : A, B, atau A,B}
        {--jenis= : Hanya jenis constraint ini (pisahkan koma)}
        {--kode= : Hanya kode skenario ini (pisahkan koma)}
        {--salah : Hanya hasil yang salah (benar = 0)}
        {--model= : Hanya hasil model ini (default: semua model)}';

    protected $description = 'Ekspor detail jawaban per skenario per run ke CSV';

    public function handle(): int
    {
        $sistem = array_filter(array_map('trim', explode(',', strtoupper($this->option('sistem')))));
        $query = HasilUji::with('skenario')->whereIn('sistem', $sistem);
        if ($model = $this->option('model')) {
            $query->where('model', $model);
        }
        $daftar = fn ($o) => array_map('trim', explode(',', $o));
        if ($jenis = $this->option('jenis')) {
            $query->whereHas('skenario', fn ($q) => $q->whereIn('jenis_constraint', $daftar($jenis)));
        }
        if ($kode = $this->option('kode')) {
            $query->whereHas('skenario', fn ($q) => $q->whereIn('kode', $daftar($kode)));
        }
        if ($this->option('salah')) {
            $query->where('benar', false);
        }
        $hasil = $query->get()->sortBy(fn ($h) => $h->model.$h->skenario->kode.$h->sistem.$h->run_ke);

        if ($hasil->isEmpty()) {
            $this->error('Tidak ada hasil yang cocok.');

            return self::FAILURE;
        }

        $id = fn ($items) => collect($items ?? [])->map(fn ($x) => $x['jadwal_id'] ?? 'fiktif')->implode(' ');
        $csv = fopen('php://temp', 'w+');
        fputcsv($csv, ['kode', 'jenis_constraint', 'tingkat', 'pertanyaan', 'harus_tolak', 'kunci_ids', 'model', 'sistem', 'run',
            'benar', 'constraint_ok', 'sesuai_db', 'tolak_benar', 'tidak_tersedia', 'rekomendasi_ids', 'alternatif_ids',
            'jawaban', 'catatan_penilaian', 'slot_poli_b', 'koreksi_poli_b', 'error'], escape: '\\');
        foreach ($hasil as $h) {
            $s = $h->skenario;
            $slot = $h->debug['slot'] ?? null;
            fputcsv($csv, [
                $s->kode, $s->jenis_constraint, $s->tingkat, $s->pertanyaan, (int) $s->harus_tolak,
                implode(' ', $s->kunci_jadwal_ids ?? []), $h->model, $h->sistem, $h->run_ke,
                (int) $h->benar, (int) $h->constraint_ok, (int) $h->sesuai_db,
                $h->tolak_benar === null ? '' : (int) $h->tolak_benar, (int) $h->tidak_tersedia,
                $id($h->rekomendasi), $id($h->alternatif), $h->jawaban,
                implode('; ', $h->catatan_penilaian ?? []),
                $slot ? ($slot['poli_nama'] ?? ($slot['poli_tidak_dikenal'] ? "{$slot['poli_tidak_dikenal']} (tidak ada)" : '')) : '',
                isset($h->debug['koreksi_poli']) ? json_encode($h->debug['koreksi_poli'], JSON_UNESCAPED_UNICODE) : '',
                $h->error,
            ], escape: '\\');
        }
        rewind($csv);
        $nama = 'chatbot/detail'.($this->option('jenis') ? '_'.str_replace(',', '_', $this->option('jenis')) : '').'.csv';
        Storage::put($nama, stream_get_contents($csv));
        fclose($csv);

        $this->info("{$hasil->count()} baris. CSV: ".Storage::path($nama));

        return self::SUCCESS;
    }
}
