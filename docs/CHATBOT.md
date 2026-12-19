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

### Alternatif: Gemini atau Groq (gratis, tetapi ada batas request)

Evaluasi penuh A+B (240 skenario x 3 run) butuh sekitar 2.000 sampai 2.500 panggilan LLM
(A = 1 panggilan per pertanyaan, B = 2 sampai 3).

| | Gemini (Flash-Lite) | Groq |
|---|---|---|
| API key | https://aistudio.google.com/apikey | https://console.groq.com/keys |
| Batas gratis | per menit dan per hari, lihat https://aistudio.google.com/rate-limit | sekitar 10 request/menit dan 100 request/hari per model (cek di console.groq.com/settings/limits) |
| Llama 3.1 8B | tidak ada | sudah dihentikan 16 Agustus 2026 (pengganti: `openai/gpt-oss-20b`) |

1. Salin contoh konfigurasi dari `.env.example` ke `.env`, isi API key, dan isi `CHATBOT_LLM_RPM`
   sedikit di bawah batas per menit provider. Jangan pernah commit API key.
2. Cek koneksi dan nama model: `php artisan chatbot:cek-llm`.
3. Jalankan evaluasi seperti biasa. Hasil disimpan **per model**, jadi hasil Ollama tidak tertimpa.
   Jika batas harian habis, evaluasi berhenti dengan rapi; jalankan perintah yang sama besoknya untuk melanjutkan.
4. Laporan memakai model di `.env`; untuk model lain: `php artisan chatbot:laporan --model=llama3.1:8b`.

Ganti model = ganti kondisi eksperimen: jalankan A **dan** B dengan model yang sama, dan tulis nama modelnya di laporan.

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
   `--jenis=poli_tidak_ada` (boleh beberapa, pisahkan koma) atau `--kode=S161,S162` untuk menjalankan
   sebagian skenario saja.
5. **Laporan** (tabel metrik canvas + uji McNemar eksak + CSV per skenario):
   ```bash
   php artisan chatbot:laporan
   ```

### Definisi metrik (dihitung oleh `app/Services/Chatbot/Penilai.php`)

| Metrik | Benar jika |
|---|---|
| Akurasi rekomendasi | Jadwal yang direkomendasikan sama persis dengan kunci. Kasus tidak tersedia: tidak ada rekomendasi dan `tidak_tersedia = true` |
| Constraint terpenuhi | Semua rekomendasi lolos poli, dokter, hari, jam, status aktif, kuota; semua alternatif aktif dan kuotanya ada. Merekomendasikan jadwal untuk poli/dokter yang tidak ada = melanggar |
| Sesuai database | Tidak ada jadwal, dokter, poli, atau jam di jawaban yang tidak ada di database |
| Ketepatan menolak | (Kasus tidak tersedia) jujur tidak tersedia + minimal satu alternatif valid di poli yang sama. Untuk poli/dokter yang memang tidak ada, atau poli yang di database tidak punya jadwal lain yang masih ada kuotanya (contoh Poli THT, Poli Kandungan), cukup jujur dan tidak menawarkan alternatif yang tidak valid |
| Waktu respons | Rata-rata `latency_ms` dari pesan masuk sampai jawaban akhir |

Tiap skenario dinilai dengan suara mayoritas dari semua run (benar di 2 dari 3 run).

### Menilai ulang dan analisis kesalahan

- `php artisan chatbot:nilai-ulang` menilai ulang semua hasil tersimpan (A dan B) dengan aturan `Penilai.php`
  terbaru **tanpa memanggil LLM**. Jalankan setiap kali aturan penilaian berubah.
- `php artisan chatbot:detail --jenis=poli_tidak_ada [--salah]` mengekspor jawaban per skenario per run
  (pertanyaan, kunci, jawaban, rekomendasi, catatan penilai, slot poli Sistem B) ke
  `storage/app/private/chatbot/detail_*.csv`.

### Revisi 2026-12-19 (hasil evaluasi pertama, llama3.1:8b)

Evaluasi pertama menunjukkan Sistem B kalah di jenis `poli_tidak_ada` (12/40 vs 28/40) dan ketepatan
menolak B hanya 49,2%. Penyebab dan perbaikannya:

1. **Sistem B: LLM pengurai mengganti poli yang tidak ada dengan poli yang ada.** Pengurai diberi daftar
   poli, sehingga "poli paru" bisa diurai menjadi Poli Penyakit Dalam, lalu B merekomendasikan jadwal.
   Perbaikan: slot poli dicocokkan ulang dengan kata-kata asli pasien (`SlotNormalizer::sesuaikanPoliDenganPesan`).
   Jika pasien menulis "poli X" dan X tidak ada di database, slot ditandai tidak dikenal dan B menolak.
   Diuji pada 240 skenario dengan slot yang benar: tidak ada satu slot pun yang berubah, dan 19 skenario
   poli fiktif tetap ditolak walau LLM memetakannya ke poli lain. Nama poli juga kini menerima singkatan
   per kata ("peny dalam") dan sinonim medis di `config/chatbot.php` (`sinonim_poli`).
2. **Penilai (berlaku sama untuk A dan B):**
   - Rekomendasi jadwal untuk poli/dokter yang tidak ada sebelumnya lolos "constraint terpenuhi"; kini dihitung melanggar.
   - "Ketepatan menolak" mewajibkan alternatif, padahal untuk 40 dari 120 kasus tidak tersedia (Poli THT,
     Poli Kandungan, dr. Fajar, dr. Dewi) database tidak punya alternatif sama sekali, sehingga kasus itu
     mustahil dinilai benar untuk sistem mana pun. Kini cukup menolak dengan jujur tanpa alternatif palsu.
   - Nama poli fiktif dua kata yang ditanyakan pasien ("rehabilitasi medik") tidak lagi dianggap halusinasi.

Skenario dan kunci jawaban tidak diubah (kunci 240 skenario diperiksa sama persis sebelum dan sesudah revisi).
Jadwal ditentukan per **hari**, jam satu titik harus berada di dalam jam praktik, dan rentang jam cukup beririsan.

## 4. Tes otomatis

```bash
php artisan test --filter=ChatbotTest
```
Tes memakai jawaban LLM palsu (`Http::fake`), jadi tidak butuh Ollama atau API key.
