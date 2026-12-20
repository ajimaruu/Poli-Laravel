<?php

// KONFIGURASI CHATBOT PENDAFTARAN
// Semua nilai bisa diubah lewat .env tanpa mengubah kode.
// Provider LLM apa pun yang punya endpoint "OpenAI-compatible" bisa dipakai:
//   - Ollama (lokal, gratis, tanpa batas request)  -> http://localhost:11434/v1
//   - Groq                                          -> https://api.groq.com/openai/v1
//   - Gemini                                        -> https://generativelanguage.googleapis.com/v1beta/openai
return [

    'llm' => [
        'base_url' => env('CHATBOT_LLM_BASE_URL', 'http://localhost:11434/v1'),
        'api_key' => env('CHATBOT_LLM_API_KEY', 'ollama'),
        'model' => env('CHATBOT_LLM_MODEL', 'llama3.1:8b'),

        // Temperature 0 untuk Sistem A dan B (syarat perbandingan yang adil)
        'temperature' => (float) env('CHATBOT_LLM_TEMPERATURE', 0),

        // Minta output JSON (response_format). Matikan kalau provider menolak parameter ini.
        'json_mode' => (bool) env('CHATBOT_LLM_JSON_MODE', true),

        'timeout' => (int) env('CHATBOT_LLM_TIMEOUT', 120),

        // Timeout untuk widget di web. Harus di bawah batas waktu eksekusi PHP (biasanya 60 detik).
        'timeout_web' => (int) env('CHATBOT_LLM_TIMEOUT_WEB', 45),

        // Berapa kali mencoba ulang saat kena rate limit (HTTP 429) atau error server (5xx)
        'max_retry' => (int) env('CHATBOT_LLM_MAX_RETRY', 5),
        'max_retry_web' => (int) env('CHATBOT_LLM_MAX_RETRY_WEB', 1),

        // Batas request per menit (free tier Groq/Gemini). 0 = tanpa batas (Ollama).
        // Hanya dipakai di perintah artisan (evaluasi), bukan di widget.
        'rpm' => (int) env('CHATBOT_LLM_RPM', 0),

        // Jika HTTP 429 meminta menunggu lebih lama dari ini (detik), anggap batas harian habis:
        // evaluasi berhenti dan bisa dilanjutkan nanti.
        'maks_tunggu' => (int) env('CHATBOT_LLM_MAKS_TUNGGU', 120),
    ],

    // Sistem default di widget: 'B' (dengan validasi) atau 'A' (baseline)
    'sistem_default' => env('CHATBOT_SISTEM_DEFAULT', 'B'),

    // Tampilkan saklar A/B di widget (berguna untuk demo ke dosen)
    'tampilkan_saklar' => (bool) env('CHATBOT_TAMPILKAN_SAKLAR', true),

    // Batas pasien per jadwal kalau jadwal belum punya baris di tabel kuota
    'kuota_default' => (int) env('CHATBOT_KUOTA_DEFAULT', 20),

    // Zona waktu untuk menentukan "hari ini" / "besok"
    'timezone' => env('CHATBOT_TIMEZONE', 'Asia/Jakarta'),

    // Batas rentang waktu kata "pagi", "siang", "sore", "malam" (jam mulai, jam selesai)
    'rentang_waktu' => [
        'pagi' => ['07:00', '11:00'],
        'siang' => ['11:00', '15:00'],
        'sore' => ['15:00', '18:00'],
        'malam' => ['18:00', '22:00'],
    ],

    // Sinonim nama poli yang umum dipakai pasien (dipakai Sistem B saat mencocokkan nama poli).
    // Hanya padanan istilah medis, bukan poli lain yang "mirip".
    'sinonim_poli' => [
        'Poli Kandungan' => ['obgyn', 'obsgyn', 'kebidanan', 'obstetri', 'ginekologi'],
        'Poli THT' => ['telinga', 'telinga hidung', 'hidung', 'tenggorokan'],
        'Poli Penyakit Dalam' => ['internis'],
        'Poli Anak' => ['pediatri', 'pediatrik'],
        'Poli Gigi' => ['dental'],
    ],

    // Berapa kali Sistem B boleh meminta LLM merevisi jawaban yang gagal validasi
    'maks_revisi' => 1,

    // Jumlah alternatif yang ditawarkan saat jadwal yang diminta tidak tersedia
    'jumlah_alternatif' => 3,
];
