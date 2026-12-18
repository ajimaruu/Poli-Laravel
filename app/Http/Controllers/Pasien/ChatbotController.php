<?php

namespace App\Http\Controllers\Pasien;

use App\Events\AntrianDiperbarui;
use App\Http\Controllers\Controller;
use App\Models\ChatLog;
use App\Services\Chatbot\BaselineChatbot;
use App\Services\Chatbot\ValidatedChatbot;
use App\Services\PendaftaranService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

// ENDPOINT CHATBOT (dipanggil widget chat lewat fetch)
class ChatbotController extends Controller
{
    // POST /pasien/chatbot/pesan  {pesan, sistem: A|B}
    public function pesan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pesan' => 'required|string|max:500',
            'sistem' => 'nullable|in:A,B',
        ]);

        // Saklar A/B hanya dihormati jika diizinkan di config (untuk demo)
        $sistem = config('chatbot.tampilkan_saklar') && isset($data['sistem'])
            ? $data['sistem']
            : config('chatbot.sistem_default');

        $chatbot = $sistem === 'A' ? app(BaselineChatbot::class) : app(ValidatedChatbot::class);
        $acuan = now(config('chatbot.timezone'));

        $hasil = $chatbot->jawab($data['pesan'], $acuan);

        ChatLog::create([
            'id_user' => Auth::id(),
            'session_id' => $request->session()->getId(),
            'sistem' => $hasil->sistem,
            'pesan' => $data['pesan'],
            'jawaban' => $hasil->jawaban,
            'rekomendasi' => ['rekomendasi' => $hasil->rekomendasi, 'alternatif' => $hasil->alternatif],
            'tidak_tersedia' => $hasil->tidakTersedia,
            'lolos_validasi' => $hasil->lolosValidasi,
            'pelanggaran' => $hasil->pelanggaran,
            'jumlah_revisi' => $hasil->jumlahRevisi,
            'jumlah_panggilan_llm' => $hasil->jumlahPanggilanLlm,
            'latency_ms' => $hasil->latencyMs,
            'debug' => $hasil->debug,
        ]);

        $respons = $hasil->toArray();

        // Mode debug (APP_DEBUG=true): tampilkan penyebab error di widget supaya mudah dicek
        if (config('app.debug') && isset($hasil->debug['error'])) {
            $respons['error'] = $hasil->debug['error'];
        }

        return response()->json($respons);
    }

    // POST /pasien/chatbot/daftar  {id_jadwal, keluhan}
    // Dipanggil saat pasien menekan tombol Konfirmasi di widget.
    // Pendaftaran TIDAK pernah dibuat langsung dari teks LLM.
    public function daftar(Request $request, PendaftaranService $pendaftaran): JsonResponse
    {
        $data = $request->validate([
            'id_jadwal' => 'required|integer|exists:jadwal_periksa,id',
            'keluhan' => 'required|string|max:1000',
        ], [
            'keluhan.required' => 'Keluhan wajib diisi.',
        ]);

        $hasil = $pendaftaran->daftar(Auth::id(), (int) $data['id_jadwal'], $data['keluhan']);

        if (is_string($hasil)) {
            return response()->json(['berhasil' => false, 'pesan' => $hasil], 422);
        }

        AntrianDiperbarui::kirim($hasil->id_jadwal);

        return response()->json([
            'berhasil' => true,
            'pesan' => "Pendaftaran berhasil. Nomor antrian Kakak: {$hasil->no_antrian}.",
            'no_antrian' => $hasil->no_antrian,
        ]);
    }
}
