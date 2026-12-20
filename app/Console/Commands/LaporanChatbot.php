<?php

namespace App\Console\Commands;

use App\Models\HasilUji;
use App\Models\SkenarioUji;
use App\Services\Chatbot\Penilai;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

// php artisan chatbot:laporan
// Ringkasan metrik Sistem A vs B (tabel metrik di research canvas) + uji McNemar.
// Tiap skenario dinilai dengan SUARA MAYORITAS dari semua run (misal benar di 2 dari 3 run).
// Juga menyimpan CSV per skenario ke storage/app/private/chatbot/ untuk diolah di Excel/Python.
class LaporanChatbot extends Command
{
    protected $signature = 'chatbot:laporan {--alpha=0.05} {--model= : Model yang dilaporkan (default: CHATBOT_LLM_MODEL di .env)}';

    protected $description = 'Ringkasan metrik Sistem A vs Sistem B dan uji McNemar';

    public function handle(): int
    {
        $skenario = SkenarioUji::orderBy('kode')->get()->keyBy('id');
        $model = $this->option('model') ?: (string) config('chatbot.llm.model');
        $hasil = HasilUji::where('model', $model)->get()->groupBy(['sistem', 'id_skenario']);

        if ($hasil->isEmpty()) {
            $ada = HasilUji::distinct()->pluck('model')->implode(', ');
            $this->error("Belum ada hasil untuk model {$model}.".($ada ? " Model yang punya hasil: {$ada}. Pakai --model=..." : ' Jalankan chatbot:evaluasi dulu.'));

            return self::FAILURE;
        }

        // Mayoritas per skenario per sistem
        $mayoritas = [];
        foreach (['A', 'B'] as $sistem) {
            foreach ($skenario as $id => $s) {
                $runs = $hasil[$sistem][$id] ?? collect();
                if ($runs->isEmpty()) {
                    continue;
                }
                $mayor = fn ($kolom) => $runs->filter(fn ($r) => $r->$kolom)->count() * 2 > $runs->count();
                $mayoritas[$sistem][$id] = [
                    'benar' => $mayor('benar'),
                    'constraint_ok' => $mayor('constraint_ok'),
                    'sesuai_db' => $mayor('sesuai_db'),
                    'tolak_benar' => $s->harus_tolak ? $mayor('tolak_benar') : null,
                    'latency' => $runs->avg('latency_ms'),
                    'berubah' => $runs->pluck('benar')->unique()->count() > 1,
                    'runs' => $runs->count(),
                    'model' => $runs->first()->model,
                ];
            }
        }

        $n = $skenario->count();
        $nTolak = $skenario->where('harus_tolak', true)->count();
        $hitung = fn ($s, $k) => collect($mayoritas[$s] ?? [])->filter(fn ($m) => $m[$k])->count();
        $sel = fn ($s, $k, $dari) => isset($mayoritas[$s]) ? $hitung($s, $k)."/{$dari} (".round($hitung($s, $k) / max(1, $dari) * 100, 1).'%)' : '-';
        $lat = fn ($s) => isset($mayoritas[$s]) ? number_format(collect($mayoritas[$s])->avg('latency') / 1000, 2).' dtk' : '-';

        $this->table(['Metrik', 'Chatbot A', 'Chatbot B'], [
            ['Akurasi rekomendasi', $sel('A', 'benar', $n), $sel('B', 'benar', $n)],
            ['Constraint terpenuhi', $sel('A', 'constraint_ok', $n), $sel('B', 'constraint_ok', $n)],
            ['Sesuai database', $sel('A', 'sesuai_db', $n), $sel('B', 'sesuai_db', $n)],
            ['Ketepatan menolak', $sel('A', 'tolak_benar', $nTolak), $sel('B', 'tolak_benar', $nTolak)],
            ['Waktu respons (rata-rata)', $lat('A'), $lat('B')],
            ['Skenario berubah antar run', $hitung('A', 'berubah'), $hitung('B', 'berubah')],
        ]);

        $this->line("Model: {$model}");

        // McNemar (hanya skenario yang punya hasil A dan B)
        if (isset($mayoritas['A'], $mayoritas['B'])) {
            $alpha = (float) $this->option('alpha');
            $this->newLine();
            $this->line('<options=bold>Uji McNemar (eksak, dua sisi)</>');
            $baris = [];
            foreach (['benar' => 'Akurasi', 'constraint_ok' => 'Constraint', 'sesuai_db' => 'Sesuai DB'] as $k => $label) {
                $b = $c = $aa = $bb = 0;
                foreach ($mayoritas['A'] as $id => $a) {
                    if (! isset($mayoritas['B'][$id])) {
                        continue;
                    }
                    $x = $a[$k];
                    $y = $mayoritas['B'][$id][$k];
                    match (true) {
                        $x && $y => $aa++,
                        $x && ! $y => $b++,
                        ! $x && $y => $c++,
                        default => $bb++,
                    };
                }
                $p = Penilai::mcnemar($b, $c);
                $baris[] = [$label, $aa, $b, $c, $bb, number_format($p, 4), $p < $alpha ? 'signifikan' : 'tidak signifikan'];
            }
            $this->table(['Metrik', 'A&B benar', 'A benar, B salah (b)', 'A salah, B benar (c)', 'A&B salah', 'p-value', "alpha {$alpha}"], $baris);
        }

        // Per jenis constraint
        $this->newLine();
        $perJenis = $skenario->groupBy('jenis_constraint')->map(function ($grup, $jenis) use ($mayoritas) {
            $nn = $grup->count();
            $f = fn ($s) => isset($mayoritas[$s]) ? $grup->filter(fn ($x) => $mayoritas[$s][$x->id]['benar'] ?? false)->count()."/{$nn}" : '-';
            $tolak = $grup->where('harus_tolak', true);
            $t = fn ($s) => isset($mayoritas[$s]) ? $tolak->filter(fn ($x) => $mayoritas[$s][$x->id]['tolak_benar'] ?? false)->count().'/'.$tolak->count() : '-';

            return [$jenis, $f('A'), $f('B'), $t('A'), $t('B')];
        })->values()->all();
        $this->table(['Jenis constraint', 'Akurasi A', 'Akurasi B', 'Tepat menolak A', 'Tepat menolak B'], $perJenis);

        // CSV per skenario
        $csv = fopen('php://temp', 'w+');
        fputcsv($csv, ['kode', 'jenis_constraint', 'tingkat', 'harus_tolak', 'benar_A', 'benar_B', 'constraint_A', 'constraint_B', 'sesuai_db_A', 'sesuai_db_B', 'tolak_benar_A', 'tolak_benar_B', 'latency_ms_A', 'latency_ms_B'], escape: '\\');
        foreach ($skenario as $id => $s) {
            $a = $mayoritas['A'][$id] ?? null;
            $b = $mayoritas['B'][$id] ?? null;
            $v = fn ($m, $k) => $m === null || $m[$k] === null ? '' : (int) $m[$k];
            fputcsv($csv, [
                $s->kode, $s->jenis_constraint, $s->tingkat, (int) $s->harus_tolak,
                $v($a, 'benar'), $v($b, 'benar'), $v($a, 'constraint_ok'), $v($b, 'constraint_ok'),
                $v($a, 'sesuai_db'), $v($b, 'sesuai_db'), $v($a, 'tolak_benar'), $v($b, 'tolak_benar'),
                $a ? round($a['latency']) : '', $b ? round($b['latency']) : '',
            ], escape: '\\');
        }
        rewind($csv);
        $namaCsv = 'chatbot/hasil_per_skenario_'.preg_replace('/[^A-Za-z0-9.-]+/', '-', $model).'.csv';
        Storage::put($namaCsv, stream_get_contents($csv));
        fclose($csv);
        $this->info('CSV per skenario: '.Storage::path($namaCsv));

        return self::SUCCESS;
    }
}
