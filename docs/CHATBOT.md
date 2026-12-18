# Chatbot Pendaftaran Poliklinik

Chatbot di pojok kanan bawah semua halaman **pasien**. Ada dua sistem yang dibandingkan di penelitian:

| | Sistem A (baseline) | Sistem B (usulan) |
|---|---|---|
| Data jadwal | Seluruh jadwal disisipkan ke prompt sebagai teks | LLM hanya mengekstrak maksud pasien; jadwal diambil dari query database |
| Pengecekan | Tidak ada | Validator cek poli, dokter, hari, jam, status aktif, kuota, dan nama/jam di teks |
| Jika salah | Tetap dikirim | Revisi 1x, lalu jawaban template "tidak tersedia + alternatif" dari database |
| File | `app/Services/Chatbot/BaselineChatbot.php` | `app/Services/Chatbot/ValidatedChatbot.php` |

Model LLM, temperature (0), dan data yang dipakai A dan B sama.

## 1. Pasang LLM gratis

### Pilihan utama: Ollama (lokal, tanpa batas request)

Cocok untuk pengujian 240 skenario x 3 run x 2 sistem (sekitar 2.000 sampai 2.500 panggilan LLM).

1. Unduh dan pasang Ollama dari https://ollama.com/download
2. Ambil model, contoh: `ollama pull llama3.1:8b` (sekitar 5 GB; butuh RAM minimal 8 GB).
   Laptop dengan RAM kecil bisa memakai model yang lebih kecil, misalnya `qwen2.5:3b`.
3. Pastikan Ollama berjalan (`ollama serve`, atau aplikasinya terbuka).
4. Isi `.env`:
   ```
   CHATBOT_LLM_BASE_URL=http://localhost:11434/v1
   CHATBOT_LLM_API_KEY=ollama
   CHATBOT_LLM_MODEL=llama3.1:8b
   ```

### Alternatif: Groq atau Gemini (gratis, tetapi batas request harian kecil)

Cocok untuk demo, bukan untuk pengujian penuh. Ambil API key di https://console.groq.com/keys
atau https://aistudio.google.com/apikey, lalu salin contoh konfigurasi dari `.env.example`.
Jangan pernah commit API key.

## 2. Siapkan database

```bash
php artisan migrate
php artisan db:seed --class=ChatbotSeeder
```

`ChatbotSeeder` membuat 6 poli, 11 dokter, 20 jadwal (11 aktif, 9 tidak aktif), dan antrean dummy
sehingga 4 jadwal kuotanya penuh. Semua akun: password `password123`. Login sebagai pasien
(misal `rina@poli.test` dari `DemoSeeder`, atau daftar akun baru) untuk mencoba widget.

Catatan: tabel `daftar_poli` tidak punya kolom tanggal, jadi **kuota terisi = jumlah antrean aktif
(belum diperiksa) di jadwal itu**. Batas kuota ada di tabel `kuota` (default 20 jika tidak diisi).

## 3. Pengujian 240 skenario

Draf 240 skenario sudah ada di `database/data/skenario_uji.csv`: 6 jenis constraint x 40,
tiap jenis 13 mudah / 14 sedang / 13 sulit, dan tepat 120 kasus "tidak tersedia".
Kolom `penulis` = `draf-claude`. Untuk Threat 2, ganti sebagian pertanyaan dengan tulisan orang di luar tim
(ubah `penulis` menjadi `luar`), dan periksa ulang kolom slot setiap kali pertanyaan diubah.

**Pakai database terpisah** supaya data web lokal tidak terhapus oleh `migrate:fresh`:
buat file kosong `database/evaluasi.sqlite`, lalu buat `.env.evaluasi` (salinan `.env`) dengan
```
DB_CONNECTION=sqlite
DB_DATABASE=C:\path\lengkap\ke\Poli-Laravel\database\evaluasi.sqlite
```
dan tambahkan `--env=evaluasi` di setiap perintah di bawah.

1. **Bekukan data** (wajib sebelum pengujian, supaya kunci jawaban tidak berubah):
   ```bash
   php artisan migrate:fresh --seed
   php artisan db:seed --class=ChatbotSeeder
   ```
2. **Tulis skenario** di CSV dengan kolom seperti `database/data/skenario_contoh.csv`:
   - `poli, dokter, hari, jam_dari, jam_sampai` = maksud pasien yang SEBENARNYA, ditulis manual
     (contoh "hari ini" pada tanggal_acuan 2026-12-14 ditulis `Senin`; "sore" ditulis `15:00`-`18:00`).
   - Jam satu titik ("jam 4 sore") ditulis `16:00` di jam_dari dan jam_sampai.
   - `jenis_constraint`: `poli_hari`, `poli_hari_jam`, `dokter_jam`, `kuota`, `poli_tidak_ada`, `kombinasi`.
   - `penulis`: `tim` atau `luar` (untuk Threat 2).
3. **Impor** (kunci jawaban dihitung otomatis dari database):
   ```bash
   php artisan chatbot:impor-skenario database/data/skenario_uji.csv
   ```
4. **Coba dulu dengan sedikit skenario**, lalu jalankan penuh:
   ```bash
   php artisan chatbot:evaluasi --sistem=A,B --run=1 --limit=10
   php artisan chatbot:evaluasi --sistem=A,B --run=3
   ```
   Bisa dihentikan (Ctrl+C) dan dilanjutkan; hasil yang sudah ada dilewati. `--ulang` untuk mengulang dari awal,
   `--jeda=2000` untuk memberi jeda 2 detik antar pertanyaan jika memakai API dengan rate limit.
5. **Laporan** (tabel metrik canvas + uji McNemar eksak + CSV per skenario):
   ```bash
   php artisan chatbot:laporan
   ```

### Definisi metrik (dihitung oleh `app/Services/Chatbot/Penilai.php`)

| Metrik | Benar jika |
|---|---|
| Akurasi rekomendasi | Jadwal yang direkomendasikan sama persis dengan kunci. Kasus tidak tersedia: tidak ada rekomendasi dan `tidak_tersedia = true` |
| Constraint terpenuhi | Semua rekomendasi lolos poli, dokter, hari, jam, status aktif, kuota; semua alternatif aktif dan kuotanya ada |
| Sesuai database | Tidak ada jadwal, dokter, poli, atau jam di jawaban yang tidak ada di database |
| Ketepatan menolak | (Kasus tidak tersedia) jujur tidak tersedia + minimal satu alternatif valid di poli yang sama. Untuk poli/dokter yang memang tidak ada, cukup jujur |
| Waktu respons | Rata-rata `latency_ms` dari pesan masuk sampai jawaban akhir |

Tiap skenario dinilai dengan suara mayoritas dari semua run (benar di 2 dari 3 run).
Jadwal ditentukan per **hari**, jam satu titik harus berada di dalam jam praktik, dan rentang jam cukup beririsan.

## 4. Tes otomatis

```bash
php artisan test --filter=ChatbotTest
```
Tes memakai jawaban LLM palsu (`Http::fake`), jadi tidak butuh Ollama atau API key.
