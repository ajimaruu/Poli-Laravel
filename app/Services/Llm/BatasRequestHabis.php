<?php

namespace App\Services\Llm;

use RuntimeException;

// Dilempar saat provider LLM terus menolak karena rate limit (HTTP 429), misalnya
// batas request HARIAN free tier sudah habis. Evaluasi berhenti dengan rapi tanpa
// menyimpan hasil, sehingga bisa dilanjutkan nanti dengan perintah yang sama.
class BatasRequestHabis extends RuntimeException {}
