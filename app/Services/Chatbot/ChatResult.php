<?php

namespace App\Services\Chatbot;

// Hasil satu jawaban chatbot. Bentuknya SAMA untuk Sistem A dan Sistem B,
// supaya keduanya bisa dinilai dengan cara yang sama.
//   rekomendasi = jadwal yang menjawab permintaan pasien
//   alternatif  = jadwal lain yang ditawarkan saat permintaan tidak tersedia
// Setiap item: jadwal_id (null = tidak ditemukan di database / fiktif), poli, dokter,
// hari, jam_mulai, jam_selesai, sisa_kuota (null bila tidak diketahui)
class ChatResult
{
    public function __construct(
        public string $sistem,
        public string $jawaban,
        public array $rekomendasi = [],
        public array $alternatif = [],
        public bool $tidakTersedia = false,
        public ?bool $lolosValidasi = null,
        public array $pelanggaran = [],
        public int $jumlahRevisi = 0,
        public int $jumlahPanggilanLlm = 0,
        public int $latencyMs = 0,
        public array $debug = [],
    ) {}

    public function toArray(): array
    {
        return [
            'sistem' => $this->sistem,
            'jawaban' => $this->jawaban,
            'rekomendasi' => $this->rekomendasi,
            'alternatif' => $this->alternatif,
            'tidak_tersedia' => $this->tidakTersedia,
            'lolos_validasi' => $this->lolosValidasi,
            'pelanggaran' => $this->pelanggaran,
            'jumlah_revisi' => $this->jumlahRevisi,
            'jumlah_panggilan_llm' => $this->jumlahPanggilanLlm,
            'latency_ms' => $this->latencyMs,
        ];
    }
}
