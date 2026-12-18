<?php

namespace Tests\Feature;

use App\Models\JadwalPeriksa;
use App\Models\SkenarioUji;
use App\Models\User;
use App\Services\Chatbot\BaselineChatbot;
use App\Services\Chatbot\Penilai;
use App\Services\Chatbot\SlotNormalizer;
use App\Services\Chatbot\ValidatedChatbot;
use Database\Seeders\ChatbotSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('Connection refused'));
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
