<?php

namespace App\Console\Commands;

use App\Models\SkenarioUji;
use App\Services\Chatbot\Penilai;
use Illuminate\Console\Command;

// php artisan chatbot:impor-skenario database/data/skenario_uji.csv
// Kolom CSV: kode,pertanyaan,jenis_constraint,tingkat,tanggal_acuan,poli,dokter,hari,jam_dari,jam_sampai,penulis
// Kolom poli..jam_sampai = maksud pasien yang SEBENARNYA, ditulis manual oleh tim.
// Kunci jawaban dihitung dari query database berdasarkan kolom tersebut.
class ImporSkenario extends Command
{
    protected $signature = 'chatbot:impor-skenario {file : Path file CSV} {--hapus : Hapus semua skenario lama dulu}';

    protected $description = 'Impor skenario uji chatbot dari CSV dan hitung kunci jawabannya dari database';

    public function handle(Penilai $penilai): int
    {
        $file = $this->argument('file');
        if (! is_readable($file)) {
            $this->error("File tidak ditemukan: {$file}");

            return self::FAILURE;
        }

        if ($this->option('hapus')) {
            SkenarioUji::query()->delete();
        }

        $fh = fopen($file, 'r');
        $header = array_map(fn ($h) => trim(strtolower(preg_replace('/^\xEF\xBB\xBF/', '', $h))), fgetcsv($fh, escape: '\\'));
        $wajib = ['kode', 'pertanyaan', 'jenis_constraint', 'tingkat', 'tanggal_acuan', 'poli', 'dokter', 'hari', 'jam_dari', 'jam_sampai'];
        if ($kurang = array_diff($wajib, $header)) {
            $this->error('Kolom CSV kurang: '.implode(', ', $kurang));

            return self::FAILURE;
        }

        $jumlah = 0;
        $peringatan = 0;
        while (($baris = fgetcsv($fh, escape: '\\')) !== false) {
            if ($baris === [null] || count($baris) < count($wajib)) {
                continue;
            }
            $r = array_map(fn ($v) => trim((string) $v), array_combine($header, array_pad($baris, count($header), '')));

            $data = [
                'pertanyaan' => $r['pertanyaan'],
                'jenis_constraint' => $r['jenis_constraint'],
                'tingkat' => $r['tingkat'],
                'tanggal_acuan' => $r['tanggal_acuan'],
                'slot_poli' => $r['poli'] ?: null,
                'slot_dokter' => $r['dokter'] ?: null,
                'slot_hari' => $r['hari'] ?: null,
                'slot_jam_dari' => $r['jam_dari'] ?: null,
                'slot_jam_sampai' => $r['jam_sampai'] ?: ($r['jam_dari'] ?: null),
                'penulis' => $r['penulis'] ?? null,
            ];

            $slot = $penilai->slotSkenario($data);
            if ($slot['poli_tidak_dikenal'] && $r['jenis_constraint'] !== 'poli_tidak_ada') {
                $this->warn("{$r['kode']}: poli \"{$r['poli']}\" tidak ada di database. Periksa ejaannya.");
                $peringatan++;
            }
            if ($slot['dokter_tidak_dikenal']) {
                $this->warn("{$r['kode']}: dokter \"{$r['dokter']}\" tidak ditemukan / ambigu.");
                $peringatan++;
            }

            $kunci = $penilai->kunci($slot);
            SkenarioUji::updateOrCreate(['kode' => $r['kode']], $data + [
                'kunci_jadwal_ids' => $kunci,
                'harus_tolak' => $kunci === [],
            ]);
            $jumlah++;
        }
        fclose($fh);

        $tolak = SkenarioUji::where('harus_tolak', true)->count();
        $total = SkenarioUji::count();
        $this->info("{$jumlah} skenario diimpor. Total di database: {$total} ({$tolak} kasus \"tidak tersedia\").");
        if ($peringatan) {
            $this->warn("{$peringatan} peringatan, periksa sebelum menjalankan evaluasi.");
        }

        return self::SUCCESS;
    }
}
