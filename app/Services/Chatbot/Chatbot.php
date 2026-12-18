<?php

namespace App\Services\Chatbot;

use Carbon\CarbonInterface;

interface Chatbot
{
    // $acuan = tanggal "hari ini" (dibuat tetap saat pengujian supaya hasil bisa diulang)
    public function jawab(string $pesan, CarbonInterface $acuan): ChatResult;
}
