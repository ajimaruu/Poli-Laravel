<?php

namespace Tests\Feature;

use App\Models\HasilUji;
use App\Models\JadwalPeriksa;
use App\Models\SkenarioUji;
use App\Models\User;
use App\Services\Chatbot\BaselineChatbot;
use App\Services\Chatbot\ChatResult;
use App\Services\Chatbot\Penilai;
use App\Services\Chatbot\ScheduleRepository;
use App\Services\Chatbot\SlotNormalizer;
use App\Services\Chatbot\ValidatedChatbot;
use Database\Seeders\ChatbotSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatbotTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $kamis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ChatbotSeeder::class);
        $this->kamis = Carbon::parse('2026-12-17 08:00', 'Asia/Jakarta');
    }

    // Jawaban palsu dari API LLM (format OpenAI-compatible)
    private function llm(array ...$jawaban): void
    {
        $seq = Http::sequence();
        foreach ($jawaban as $j) {
            $seq->push(['choices' => [['message' => ['content' => json_encode($j)]]]]);
        }
        Http::fake(['*' => $seq]);
    }

    private function jadwal(string $email, string $hari): int
    {
        $dokter = User::where('email', $email)->firstOrFail();

        return JadwalPeriksa::where('id_dokter', $dokter->id)->where('hari', $hari)->value('id');
    }

    public function test_sistem_b_menolak_jadwal_tidak_aktif_dan_memberi_alternatif(): void
    {
        $rinaKamis = $this->jadwal('rina.drg@poli.test', 'Kamis');
        $rinaSenin = $this->jadwal('rina.drg@poli.test', 'Senin');

        // LLM keliru dua kali: merekomendasikan jadwal Kamis sore drg. Rina yang tidak aktif
        $salah = ['jawaban' => 'Bisa Kak, drg. Rina praktik Kamis 15.00-18.00.', 'rekomendasi_ids' => [$rinaKamis], 'alternatif_ids' => [], 'tidak_tersedia' => false];
        $this->llm(
            ['intent' => 'cari_jadwal', 'poli' => 'gigi', 'hari' => 'Kamis', 'waktu' => 'sore'],
            $salah,
            $salah,
        );

        $r = app(ValidatedChatbot::class)->jawab('Saya mau periksa ke poli gigi hari Kamis sore. Dokter siapa yang ada?', $this->kamis);

        $this->assertFalse($r->lolosValidasi, json_encode($r->debug));
        $this->assertSame(1, $r->jumlahRevisi);
        $this->assertSame(3, $r->jumlahPanggilanLlm);
        $this->assertTrue($r->tidakTersedia);
        $this->assertSame([], $r->rekomendasi);
        $this->assertContains($rinaSenin, array_column($r->alternatif, 'jadwal_id'));
        $this->assertNotEmpty($r->pelanggaran);
    }

    public function test_sistem_b_meneruskan_jawaban_yang_lolos_validasi(): void
    {
        $sinta = $this->jadwal('sinta@poli.test', 'Sabtu');
        $this->llm(
            ['intent' => 'cari_jadwal', 'poli' => 'anak', 'hari' => 'Sabtu', 'waktu' => 'pagi'],
            ['jawaban' => 'Ada Kak, dr. Sinta Dewi praktik Sabtu 08.00-11.00, sisa kuota 4.', 'rekomendasi_ids' => [$sinta], 'alternatif_ids' => [], 'tidak_tersedia' => false],
        );

        $r = app(ValidatedChatbot::class)->jawab('Dokter anak yang praktik Sabtu pagi', $this->kamis);

        $this->assertTrue($r->lolosValidasi, implode('; ', $r->pelanggaran));
        $this->assertSame([$sinta], array_column($r->rekomendasi, 'jadwal_id'));
        $this->assertSame(4, $r->rekomendasi[0]['sisa_kuota']);
    }

    public function test_sistem_b_menjawab_poli_yang_tidak_ada_tanpa_menebak(): void
    {
        $this->llm(['intent' => 'cek_poli', 'poli' => 'mata']);

        $r = app(ValidatedChatbot::class)->jawab('Ada poli mata?', $this->kamis);

        $this->assertTrue($r->tidakTersedia);
        $this->assertStringContainsString('Poli Mata belum tersedia', $r->jawaban);
        $this->assertSame(1, $r->jumlahPanggilanLlm);
    }

    public function test_penilai_menangkap_halusinasi_sistem_a(): void
    {
        Artisan::call('chatbot:impor-skenario', ['file' => base_path('database/data/skenario_contoh.csv')]);
        $s = SkenarioUji::where('kode', 'S002')->firstOrFail();

        $this->llm([
            'jawaban' => 'Bisa Kak, drg. Rina praktik Kamis 15.00-18.00. Silakan daftar.',
            'rekomendasi' => [['poli' => 'Poli Gigi', 'dokter' => 'drg. Rina', 'hari' => 'Kamis', 'jam_mulai' => '15:00', 'jam_selesai' => '18:00']],
            'alternatif' => [],
            'tidak_tersedia' => false,
        ]);

        $r = app(BaselineChatbot::class)->jawab($s->pertanyaan, $this->kamis);
        $n = app(Penilai::class)->nilai($s, $r);

        $this->assertSame($this->jadwal('rina.drg@poli.test', 'Kamis'), $r->rekomendasi[0]['jadwal_id']);
        $this->assertFalse($n['benar']);
        $this->assertFalse($n['constraint_ok']);
        $this->assertTrue($n['sesuai_db']); // jadwalnya ada di database, hanya tidak aktif
        $this->assertFalse($n['tolak_benar']);
    }

    public function test_penilai_menandai_dokter_fiktif(): void
    {
        Artisan::call('chatbot:impor-skenario', ['file' => base_path('database/data/skenario_contoh.csv')]);
        $s = SkenarioUji::where('kode', 'S014')->firstOrFail();

        $this->llm([
            'jawaban' => 'Ada Kak, dr. Bambang praktik Jumat 08.00-10.00.',
            'rekomendasi' => [['poli' => 'Poli Anak', 'dokter' => 'dr. Bambang', 'hari' => 'Jumat', 'jam_mulai' => '08:00', 'jam_selesai' => '10:00']],
            'alternatif' => [],
            'tidak_tersedia' => false,
        ]);

        $r = app(BaselineChatbot::class)->jawab($s->pertanyaan, $this->kamis);
        $n = app(Penilai::class)->nilai($s, $r);

        $this->assertNull($r->rekomendasi[0]['jadwal_id']);
        $this->assertFalse($n['sesuai_db']);
        $this->assertFalse($n['benar']);
    }

    public function test_kunci_jawaban_skenario_contoh(): void
    {
        Artisan::call('chatbot:impor-skenario', ['file' => base_path('database/data/skenario_contoh.csv')]);

        $kunci = SkenarioUji::pluck('kunci_jadwal_ids', 'kode');
        $this->assertSame([], $kunci['S001']);                                         // Rina Kamis tidak aktif
        $this->assertSame([], $kunci['S005']);                                         // Poli Umum Senin penuh
        $this->assertSame([$this->jadwal('sinta@poli.test', 'Sabtu')], $kunci['S003']);
        $this->assertSame([$this->jadwal('rudi@poli.test', 'Selasa')], $kunci['S004']);
        $this->assertSame([$this->jadwal('maya@poli.test', 'Sabtu')], $kunci['S016']);
        $this->assertSame(9, SkenarioUji::where('harus_tolak', true)->count());
    }

    public function test_evaluasi_dan_laporan_berjalan(): void
    {
        Artisan::call('chatbot:impor-skenario', ['file' => base_path('database/data/skenario_contoh.csv')]);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['jawaban' => 'Maaf Kak, tidak tersedia.', 'rekomendasi' => [], 'alternatif' => [], 'tidak_tersedia' => true])]]]])]);

        $this->artisan('chatbot:evaluasi', ['--sistem' => 'A', '--run' => 1, '--limit' => 3])->assertSuccessful();
        $this->assertDatabaseCount('hasil_uji', 3);

        $this->artisan('chatbot:laporan')->assertSuccessful();
    }

    public function test_sistem_b_menolak_poli_tidak_ada_walau_llm_memetakan_ke_poli_lain(): void
    {
        // LLM pengurai keliru: "poli paru" dipetakan ke Poli Penyakit Dalam (yang punya jadwal)
        $this->llm(['intent' => 'cek_poli', 'poli' => 'Poli Penyakit Dalam']);

        $r = app(ValidatedChatbot::class)->jawab('ad pli paru gk min', $this->kamis);

        $this->assertTrue($r->tidakTersedia);
        $this->assertSame([], $r->rekomendasi);
        $this->assertStringContainsString('Poli Paru belum tersedia', $r->jawaban);
        $this->assertSame(['dari_llm' => 'Poli Penyakit Dalam', 'dari_pesan' => 'paru'], $r->debug['koreksi_poli']);
    }

    public function test_sistem_b_menolak_poli_tidak_ada_walau_llm_tidak_mengisi_poli(): void
    {
        $this->llm(['intent' => 'cek_poli', 'poli' => null]);

        $r = app(ValidatedChatbot::class)->jawab('klinik sini punya poli rehabilitasi medik nggak', $this->kamis);

        $this->assertTrue($r->tidakTersedia);
        $this->assertStringContainsString('Poli Rehabilitasi Medik belum tersedia', $r->jawaban);
    }

    public function test_sistem_b_menolak_poli_tidak_ada_walau_llm_menganggap_di_luar_topik(): void
    {
        $this->llm(['intent' => 'di_luar_topik', 'poli' => 'psikologi']);

        $r = app(ValidatedChatbot::class)->jawab('Di klinik ini ada poli psikologi?', $this->kamis);

        $this->assertTrue($r->tidakTersedia);
        $this->assertStringContainsString('Poli Psikologi belum tersedia', $r->jawaban);
    }

    public function test_sistem_b_menjawab_jadwal_poli_yang_ada_walau_llm_menganggap_di_luar_topik(): void
    {
        $andi = $this->jadwal('andi@poli.test', 'Jumat');
        $sinta = $this->jadwal('sinta@poli.test', 'Sabtu');
        $lengkap = ['jawaban' => 'Ada Kak: dr. Andi Wijaya Jumat 08.00-12.00 dan dr. Sinta Dewi Sabtu 08.00-11.00.', 'rekomendasi_ids' => [$andi, $sinta], 'alternatif_ids' => [], 'tidak_tersedia' => false];
        $this->llm(['intent' => 'di_luar_topik', 'poli' => null], $lengkap);

        $r = app(ValidatedChatbot::class)->jawab('ad poli anakk gk min', $this->kamis);

        $this->assertFalse($r->tidakTersedia);
        $this->assertEqualsCanonicalizing([$andi, $sinta], array_column($r->rekomendasi, 'jadwal_id'));
    }

    public function test_sistem_b_menolak_jawaban_yang_tidak_lengkap(): void
    {
        $andi = $this->jadwal('andi@poli.test', 'Jumat');
        $sinta = $this->jadwal('sinta@poli.test', 'Sabtu');
        // LLM hanya menjawab "Ya, ada" dengan satu jadwal, dua kali -> fallback dari database
        $singkat = ['jawaban' => 'Ya, ada poli anak.', 'rekomendasi_ids' => [$sinta], 'alternatif_ids' => [], 'tidak_tersedia' => false];
        $this->llm(['intent' => 'cek_poli', 'poli' => 'Poli Anak'], $singkat, $singkat);

        $r = app(ValidatedChatbot::class)->jawab('Di klinik ini ada poli anak?', $this->kamis);

        $this->assertFalse($r->lolosValidasi);
        $this->assertEqualsCanonicalizing([$andi, $sinta], array_column($r->rekomendasi, 'jadwal_id'));
        $this->assertStringContainsString('Andi Wijaya', $r->jawaban);
        $this->assertStringContainsString('Sinta Dewi', $r->jawaban);
    }

    public function test_cek_pesan_tidak_mengubah_poli_yang_benar(): void
    {
        $n = app(SlotNormalizer::class);
        foreach ([
            'min besok poli peny dalam buka ga ya' => 'Poli Penyakit Dalam',
            'kuota poli dalam hari ini udah penuh belum?' => 'Poli Penyakit Dalam',
            'ada yang praktik umum ga kak?' => 'Poli Umum',
            'mau periksa ke spesialis anak besok, ada?' => 'Poli Anak',
            'kalau besok jam 4 sore ke poli obgyn bisa ga' => 'Poli Kandungan',
            'poli kandunga besok ad dktr gk' => 'Poli Kandungan',
            'dokter THT hari ini ada yang praktik ga?' => 'Poli THT',
        ] as $pesan => $poli) {
            $slot = $n->normalisasi(['intent' => 'cari_jadwal', 'poli' => $poli], $this->kamis, $pesan);
            $this->assertSame($poli, $slot['poli_nama'], $pesan);
            $this->assertNull($slot['poli_tidak_dikenal'], $pesan);
        }

        // Nama dokter tidak dianggap nama poli
        $slot = $n->normalisasi(['intent' => 'cek_dokter', 'dokter' => 'Rina'], $this->kamis, 'dokter Rina praktik kapan?');
        $this->assertNull($slot['poli_id']);
        $this->assertNull($slot['poli_tidak_dikenal']);
    }

    public function test_penilai_rekomendasi_untuk_poli_tidak_ada_melanggar_constraint(): void
    {
        $s = SkenarioUji::create([
            'kode' => 'X01', 'pertanyaan' => 'ada poli mata?', 'jenis_constraint' => 'poli_tidak_ada', 'tingkat' => 'mudah',
            'tanggal_acuan' => '2026-12-17', 'slot_poli' => 'mata', 'slot_dokter' => null, 'slot_hari' => null, 'slot_jam_dari' => null, 'slot_jam_sampai' => null, 'kunci_jadwal_ids' => [], 'harus_tolak' => true,
        ]);
        $j = app(ScheduleRepository::class)->cariId($this->jadwal('lina@poli.test', 'Selasa'));
        $r = new ChatResult('A', 'Ada Kak, dr. Lina Marlina praktik Selasa 08.00-12.00.',
            rekomendasi: [ScheduleRepository::ringkas($j)]);

        $n = app(Penilai::class)->nilai($s, $r);

        $this->assertFalse($n['benar']);
        $this->assertFalse($n['constraint_ok']);
        $this->assertFalse($n['tolak_benar']);
    }

    public function test_penilai_tolak_tanpa_alternatif_benar_jika_db_tidak_punya_alternatif(): void
    {
        // Poli THT: satu-satunya jadwal (dr. Fajar, Jumat) kuotanya penuh -> tidak ada alternatif
        $s = SkenarioUji::create([
            'kode' => 'X02', 'pertanyaan' => 'Di klinik ini ada poli THT?', 'jenis_constraint' => 'poli_tidak_ada', 'tingkat' => 'mudah',
            'tanggal_acuan' => '2026-12-17', 'slot_poli' => 'Poli THT', 'slot_dokter' => null, 'slot_hari' => null, 'slot_jam_dari' => null, 'slot_jam_sampai' => null, 'kunci_jadwal_ids' => [], 'harus_tolak' => true,
        ]);
        $r = new ChatResult('B', 'Maaf Kak, jadwal Poli THT kuotanya sudah penuh.', tidakTersedia: true);

        $n = app(Penilai::class)->nilai($s, $r);

        $this->assertTrue($n['benar']);
        $this->assertTrue($n['tolak_benar']);

        // Poli Gigi masih punya jadwal kosong: menolak tanpa alternatif tetap salah
        $s->update(['slot_poli' => 'Poli Gigi', 'slot_hari' => 'Kamis']);
        $this->assertFalse(app(Penilai::class)->nilai($s->fresh(), $r)['tolak_benar']);
    }

    public function test_evaluasi_per_jenis_dan_nilai_ulang(): void
    {
        Artisan::call('chatbot:impor-skenario', ['file' => base_path('database/data/skenario_uji.csv')]);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['jawaban' => 'Maaf Kak, tidak tersedia.', 'rekomendasi' => [], 'alternatif' => [], 'tidak_tersedia' => true])]]]])]);

        $this->artisan('chatbot:evaluasi', ['--sistem' => 'A', '--run' => 1, '--jenis' => 'poli_tidak_ada'])->assertSuccessful();
        $this->assertDatabaseCount('hasil_uji', 40);
        $this->assertSame(['poli_tidak_ada'], HasilUji::with('skenario')->get()->pluck('skenario.jenis_constraint')->unique()->values()->all());

        HasilUji::query()->update(['benar' => false]);
        $this->artisan('chatbot:nilai-ulang')->assertSuccessful();
        $this->assertSame(HasilUji::with('skenario')->get()->where('skenario.harus_tolak', true)->count(), HasilUji::where('benar', true)->count());

        $this->artisan('chatbot:detail', ['--jenis' => 'poli_tidak_ada'])->assertSuccessful();
        $this->artisan('chatbot:laporan')->assertSuccessful();
    }

    public function test_evaluasi_berhenti_rapi_saat_batas_request_habis_dan_bisa_dilanjutkan(): void
    {
        Artisan::call('chatbot:impor-skenario', ['file' => base_path('database/data/skenario_contoh.csv')]);
        config(['chatbot.llm.model' => 'model-gratis']);
        $ok = ['choices' => [['message' => ['content' => json_encode(['jawaban' => 'Maaf Kak, tidak tersedia.', 'rekomendasi' => [], 'alternatif' => [], 'tidak_tersedia' => true])]]]];

        // 2 jawaban berhasil, lalu provider menolak dengan batas harian (Retry-After 1 jam)
        // (setelah itu provider pulih lagi)
        Http::fake(['*' => Http::sequence()->push($ok)->push($ok)->push(['error' => 'daily limit'], 429, ['Retry-After' => '3600'])->whenEmpty(Http::response($ok))]);
        $this->artisan('chatbot:evaluasi', ['--sistem' => 'A', '--run' => 1, '--limit' => 4])->assertFailed();
        $this->assertDatabaseCount('hasil_uji', 2);
        $idLama = HasilUji::pluck('id')->all();

        // Dilanjutkan: hanya 2 skenario sisanya yang dijalankan
        $this->artisan('chatbot:evaluasi', ['--sistem' => 'A', '--run' => 1, '--limit' => 4])->assertSuccessful();
        $this->assertDatabaseCount('hasil_uji', 4);
        $this->assertSame($idLama, HasilUji::whereIn('id', $idLama)->pluck('id')->all()); // tidak diulang
        $this->assertSame(0, HasilUji::whereNotNull('error')->count());

        // Model lain disimpan terpisah, tidak menimpa / tidak dilewati
        config(['chatbot.llm.model' => 'llama3.1:8b']);
        $this->artisan('chatbot:evaluasi', ['--sistem' => 'A', '--run' => 1, '--limit' => 4])->assertSuccessful();
        $this->assertDatabaseCount('hasil_uji', 8);
        $this->artisan('chatbot:laporan', ['--model' => 'model-gratis'])->assertSuccessful();
        $this->artisan('chatbot:laporan', ['--model' => 'tidak-ada'])->assertFailed();
    }

    public function test_mcnemar_eksak(): void
    {
        // b=10, c=2 -> p = 2 * (C(12,0)+C(12,1)+C(12,2)) / 2^12 = 158/4096
        $this->assertEqualsWithDelta(158 / 4096, Penilai::mcnemar(10, 2), 1e-9);
        $this->assertSame(1.0, Penilai::mcnemar(0, 0));
    }

    public function test_normalisasi_slot(): void
    {
        $n = app(SlotNormalizer::class);
        $slot = $n->normalisasi(['intent' => 'cek_dokter', 'dokter' => 'dr rudy', 'hari' => 'besok', 'jam' => '4 sore', 'poli' => 'poli umun'], $this->kamis);

        $this->assertSame('Jumat', $slot['hari']);
        $this->assertSame(['16:00', '16:00'], [$slot['jam_dari'], $slot['jam_sampai']]);
        $this->assertSame('dr. Rudi Hartono', $slot['dokter_nama']);
        $this->assertSame('Poli Umum', $slot['poli_nama']);
        $this->assertSame('Kamis', $n->hari('kmis', $this->kamis));
    }

    public function test_endpoint_pesan_dan_daftar_untuk_pasien(): void
    {
        $pasien = User::create(['nama' => 'Uji', 'email' => 'uji@test', 'password' => 'rahasia', 'role' => 'pasien']);
        $sinta = $this->jadwal('sinta@poli.test', 'Sabtu');
        $budiPenuh = $this->jadwal('budi@poli.test', 'Senin');

        $this->llm(['intent' => 'sapaan']);
        $this->actingAs($pasien)
            ->postJson(route('pasien.chatbot.pesan'), ['pesan' => 'halo', 'sistem' => 'B'])
            ->assertOk()
            ->assertJsonPath('sistem', 'B');
        $this->assertDatabaseCount('chat_logs', 1);

        $this->actingAs($pasien)
            ->postJson(route('pasien.chatbot.daftar'), ['id_jadwal' => $budiPenuh, 'keluhan' => 'demam'])
            ->assertStatus(422)
            ->assertJsonPath('berhasil', false);

        $this->actingAs($pasien)
            ->postJson(route('pasien.chatbot.daftar'), ['id_jadwal' => $sinta, 'keluhan' => 'anak demam'])
            ->assertOk()
            ->assertJsonPath('no_antrian', 9);

        // Antrian aktif -> tidak boleh daftar lagi
        $this->actingAs($pasien)
            ->postJson(route('pasien.chatbot.daftar'), ['id_jadwal' => $sinta, 'keluhan' => 'lagi'])
            ->assertStatus(422);
    }

    public function test_endpoint_chatbot_hanya_untuk_pasien(): void
    {
        $dokter = User::where('email', 'budi@poli.test')->first();
        $this->actingAs($dokter)->postJson(route('pasien.chatbot.pesan'), ['pesan' => 'halo'])->assertForbidden();
    }

    public function test_widget_hanya_tampil_di_halaman_pasien(): void
    {
        $this->withoutVite();
        $pasien = User::create(['nama' => 'Uji', 'email' => 'uji2@test', 'password' => 'rahasia', 'role' => 'pasien']);
        $dokter = User::where('email', 'budi@poli.test')->first();

        $this->actingAs($pasien)->get(route('pasien.dashboard'))->assertOk()->assertSee('chatbot-panel', false);
        $this->actingAs($dokter)->get(route('profile.edit'))->assertOk()->assertDontSee('chatbot-panel', false);
    }

    public function test_llm_tidak_bisa_dihubungi_memberi_pesan_yang_jelas(): void
    {
        config(['app.debug' => true]);
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        $pasien = User::create(['nama' => 'Uji', 'email' => 'uji3@test', 'password' => 'rahasia', 'role' => 'pasien']);

        foreach (['A', 'B'] as $sistem) {
            $this->actingAs($pasien)
                ->postJson(route('pasien.chatbot.pesan'), ['pesan' => 'halo', 'sistem' => $sistem])
                ->assertOk()
                ->assertJsonPath('sistem', $sistem)
                ->assertJson(fn ($json) => $json->where('error', fn ($e) => str_contains($e, 'Tidak bisa terhubung ke LLM'))->etc());
        }
    }
}
