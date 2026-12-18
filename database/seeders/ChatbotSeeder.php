<?php

namespace Database\Seeders;

use App\Models\DaftarPoli;
use App\Models\JadwalPeriksa;
use App\Models\Kuota;
use App\Models\Poli;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

// DATA DUMMY UNTUK CHATBOT & PENGUJIAN 240 SKENARIO
// Jalankan dari database kosong supaya hasil pengujian bisa diulang:
//   php artisan migrate:fresh --seed
//   php artisan db:seed --class=ChatbotSeeder
//
// Ukuran: 6 poli, 11 dokter, 20 jadwal (11 aktif, 9 tidak aktif), 4 jadwal dengan kuota penuh.
// Aturan aplikasi: satu dokter hanya punya SATU jadwal aktif. Jadwal tidak aktif sengaja
// dibuat sebagai "jebakan" (contoh: drg. Rina punya jadwal Kamis sore yang TIDAK aktif).
// Dokter Budi, Sari, dan Andi memakai email & hari yang sama dengan DemoSeeder,
// jadi kedua seeder aman dijalankan bersama.
// Semua akun memakai password: password123. Tidak ada data medis nyata.
class ChatbotSeeder extends Seeder
{
    public function run(): void
    {
        $password = Hash::make('password123');

        $poli = [];
        foreach ([
            ['Poli Umum', 'Pemeriksaan umum'],
            ['Poli Gigi', 'Pemeriksaan gigi dan mulut'],
            ['Poli Anak', 'Pemeriksaan anak'],
            ['Poli Penyakit Dalam', 'Pemeriksaan penyakit dalam'],
            ['Poli Kandungan', 'Pemeriksaan kehamilan dan kandungan'],
            ['Poli THT', 'Pemeriksaan telinga, hidung, tenggorokan'],
        ] as [$nama, $ket]) {
            $poli[$nama] = Poli::firstOrCreate(['nama_poli' => $nama], ['keterangan' => $ket]);
        }

        // [nama, email, poli, [[hari, mulai, selesai, aktif, batas kuota, jumlah antrian terisi], ...]]
        $dokter = [
            ['dr. Budi Santoso', 'budi@poli.test', 'Poli Umum', [
                ['Senin', '08:00', '12:00', true, 10, 10],   // penuh
                ['Kamis', '13:00', '16:00', false, 20, 0],
            ]],
            ['dr. Rudi Hartono', 'rudi@poli.test', 'Poli Umum', [
                ['Selasa', '13:00', '17:00', true, 15, 5],
                ['Sabtu', '08:00', '11:00', false, 20, 0],
            ]],
            ['dr. Maya Kusuma', 'maya@poli.test', 'Poli Umum', [
                ['Sabtu', '08:00', '12:00', true, 20, 3],
                ['Senin', '16:00', '20:00', false, 20, 0],
            ]],
            ['drg. Sari Lestari', 'sari@poli.test', 'Poli Gigi', [
                ['Rabu', '08:00', '12:00', true, 12, 4],
                ['Senin', '08:00', '11:00', false, 12, 0],
            ]],
            ['drg. Rina Wulandari', 'rina.drg@poli.test', 'Poli Gigi', [
                ['Senin', '13:00', '16:00', true, 10, 2],
                ['Kamis', '15:00', '18:00', false, 10, 0],  // jebakan: Kamis sore TIDAK aktif
            ]],
            ['dr. Andi Wijaya, Sp.A', 'andi@poli.test', 'Poli Anak', [
                ['Jumat', '08:00', '12:00', true, 15, 6],
                ['Sabtu', '13:00', '16:00', false, 15, 0],
            ]],
            ['dr. Sinta Dewi, Sp.A', 'sinta@poli.test', 'Poli Anak', [
                ['Sabtu', '08:00', '11:00', true, 12, 8],
                ['Rabu', '13:00', '16:00', false, 12, 0],
            ]],
            ['dr. Hendra Gunawan, Sp.PD', 'hendra@poli.test', 'Poli Penyakit Dalam', [
                ['Kamis', '17:00', '20:00', true, 8, 8],     // penuh
                ['Selasa', '08:00', '12:00', false, 8, 0],
            ]],
            ['dr. Lina Marlina, Sp.PD', 'lina@poli.test', 'Poli Penyakit Dalam', [
                ['Selasa', '08:00', '12:00', true, 10, 1],
            ]],
            ['dr. Dewi Anggraini, Sp.OG', 'dewi@poli.test', 'Poli Kandungan', [
                ['Rabu', '16:00', '20:00', true, 10, 10],    // penuh
                ['Jumat', '13:00', '16:00', false, 10, 0],
            ]],
            ['dr. Fajar Nugroho, Sp.THT', 'fajar@poli.test', 'Poli THT', [
                ['Jumat', '13:00', '16:00', true, 6, 6],     // penuh
            ]],
        ];

        $nomorPasien = 0;

        foreach ($dokter as $i => [$nama, $email, $namaPoli, $jadwal]) {
            $d = User::firstOrCreate(['email' => $email], [
                'nama' => $nama,
                'alamat' => 'Semarang',
                'no_ktp' => '3374010000001'.str_pad($i, 3, '0', STR_PAD_LEFT),
                'no_hp' => '081200001'.str_pad($i, 3, '0', STR_PAD_LEFT),
                'role' => 'dokter',
                'id_poli' => $poli[$namaPoli]->id,
                'password' => $password,
            ]);

            foreach ($jadwal as [$hari, $mulai, $selesai, $aktif, $batas, $terisi]) {
                $j = JadwalPeriksa::updateOrCreate(
                    ['id_dokter' => $d->id, 'hari' => $hari],
                    ['jam_mulai' => $mulai, 'jam_selesai' => $selesai, 'status' => $aktif],
                );
                Kuota::updateOrCreate(['id_jadwal' => $j->id], ['batas_pasien' => $batas]);

                // Isi antrian dummy sampai jumlah "terisi" (satu pasien = satu antrian aktif)
                $sudah = DaftarPoli::aktif()->where('id_jadwal', $j->id)->count();
                for ($n = $sudah; $n < $terisi; $n++) {
                    $nomorPasien++;
                    $p = User::firstOrCreate(['email' => "pasien{$nomorPasien}@dummy.test"], [
                        'nama' => "Pasien Dummy {$nomorPasien}",
                        'alamat' => 'Semarang',
                        'no_ktp' => '3374029'.str_pad($nomorPasien, 9, '0', STR_PAD_LEFT),
                        'no_hp' => '0857'.str_pad($nomorPasien, 8, '0', STR_PAD_LEFT),
                        'no_rm' => 'DUMMY-'.str_pad($nomorPasien, 3, '0', STR_PAD_LEFT),
                        'role' => 'pasien',
                        'password' => $password,
                    ]);
                    DaftarPoli::create([
                        'id_pasien' => $p->id,
                        'id_jadwal' => $j->id,
                        'keluhan' => 'Data dummy',
                        'no_antrian' => $n + 1,
                    ]);
                }
            }
        }
    }
}
