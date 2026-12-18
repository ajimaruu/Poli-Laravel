{{-- WIDGET CHATBOT PENDAFTARAN (hanya untuk pasien) --}}
{{-- Semua teks dari server dirender dengan textContent (bukan innerHTML) supaya aman dari XSS. --}}
<div id="chatbot" class="fixed bottom-5 right-5 z-50 flex flex-col items-end gap-3">

    <div id="chatbot-panel"
        class="hidden w-[22rem] max-w-[calc(100vw-2.5rem)] h-[32rem] max-h-[calc(100vh-7rem)] bg-white rounded-2xl shadow-2xl border border-slate-200 flex-col overflow-hidden">

        <div class="px-4 py-3 bg-primary text-primary-content flex items-center justify-between">
            <div>
                <p class="font-bold text-sm"><i class="fas fa-robot mr-1"></i> Asisten Pendaftaran</p>
                <p class="text-xs opacity-80">Cari jadwal dokter &amp; daftar poli</p>
            </div>
            <div class="flex items-center gap-2">
                @if(config('chatbot.tampilkan_saklar'))
                <select id="chatbot-sistem" title="Sistem A = tanpa validasi, Sistem B = dengan validasi"
                    class="text-xs rounded-md px-1 py-0.5 text-slate-700 bg-white">
                    <option value="B" @selected(config('chatbot.sistem_default') === 'B')>Sistem B</option>
                    <option value="A" @selected(config('chatbot.sistem_default') === 'A')>Sistem A</option>
                </select>
                @endif
                <button type="button" id="chatbot-tutup" class="text-lg leading-none" aria-label="Tutup">&times;</button>
            </div>
        </div>

        <div id="chatbot-pesan" class="flex-1 overflow-y-auto p-3 space-y-2 bg-slate-50 text-sm"></div>

        <form id="chatbot-form" class="p-2 border-t border-slate-200 flex gap-2 bg-white">
            <input id="chatbot-input" type="text" maxlength="500" autocomplete="off"
                placeholder="Contoh: poli gigi hari Kamis sore ada?"
                class="flex-1 px-3 py-2 rounded-lg border border-slate-300 focus:outline-none focus:border-primary text-sm">
            <button type="submit" class="btn btn-primary btn-sm h-auto" aria-label="Kirim">
                <i class="fas fa-paper-plane"></i>
            </button>
        </form>
    </div>

    <button type="button" id="chatbot-buka"
        class="btn btn-primary btn-circle btn-lg shadow-lg" aria-label="Buka chatbot">
        <i class="fas fa-comments"></i>
    </button>
</div>

<script>
(() => {
    const URL_PESAN = @json(route('pasien.chatbot.pesan'));
    const URL_DAFTAR = @json(route('pasien.chatbot.daftar'));
    const CSRF = @json(csrf_token());

    const panel = document.getElementById('chatbot-panel');
    const daftarPesan = document.getElementById('chatbot-pesan');
    const form = document.getElementById('chatbot-form');
    const input = document.getElementById('chatbot-input');
    const sistem = document.getElementById('chatbot-sistem');
    let sudahSapa = false;

    const el = (tag, kelas, teks) => {
        const e = document.createElement(tag);
        if (kelas) e.className = kelas;
        if (teks !== undefined) e.textContent = teks;
        return e;
    };

    const gulir = () => { daftarPesan.scrollTop = daftarPesan.scrollHeight; };

    function gelembung(teks, dari) {
        const baris = el('div', dari === 'pasien' ? 'flex justify-end' : 'flex justify-start');
        const isi = el('div', (dari === 'pasien'
            ? 'bg-primary text-primary-content'
            : 'bg-white border border-slate-200 text-slate-800') + ' rounded-2xl px-3 py-2 max-w-[85%] whitespace-pre-line', teks);
        baris.appendChild(isi);
        daftarPesan.appendChild(baris);
        gulir();
        return isi;
    }

    function kartuJadwal(j, label) {
        const kartu = el('div', 'bg-white border border-slate-200 rounded-xl p-2 ml-0 mr-6 text-xs');
        kartu.appendChild(el('p', 'font-semibold text-slate-800', `${j.dokter} · ${j.poli}`));
        const jam = `${j.hari}, ${j.jam_mulai}–${j.jam_selesai}`;
        const sisa = j.sisa_kuota !== null && j.sisa_kuota !== undefined ? ` · sisa kuota ${j.sisa_kuota}` : '';
        kartu.appendChild(el('p', 'text-slate-500', jam + sisa));

        if (j.jadwal_id) {
            const tombol = el('button', 'btn btn-xs btn-outline btn-primary mt-1', label);
            tombol.type = 'button';
            tombol.addEventListener('click', () => formDaftar(kartu, tombol, j));
            kartu.appendChild(tombol);
        } else {
            kartu.appendChild(el('p', 'text-red-600 mt-1', 'Jadwal ini tidak ditemukan di database.'));
        }
        daftarPesan.appendChild(kartu);
        gulir();
    }

    // Konfirmasi pendaftaran: ringkasan + isi keluhan + tombol Konfirmasi/Batal
    function formDaftar(kartu, tombol, j) {
        tombol.remove();
        const wadah = el('div', 'mt-2 space-y-1');
        const keluhan = el('textarea', 'w-full border border-slate-300 rounded-lg p-1 text-xs');
        keluhan.rows = 2;
        keluhan.maxLength = 1000;
        keluhan.placeholder = 'Tulis keluhan Kakak (wajib)';
        const aksi = el('div', 'flex gap-1');
        const ok = el('button', 'btn btn-xs btn-primary', 'Konfirmasi');
        const batal = el('button', 'btn btn-xs btn-ghost', 'Batal');
        ok.type = batal.type = 'button';
        aksi.append(ok, batal);
        wadah.append(keluhan, aksi);
        kartu.appendChild(wadah);
        keluhan.focus();

        batal.addEventListener('click', () => { wadah.remove(); kartu.appendChild(tombol); });

        ok.addEventListener('click', async () => {
            if (!keluhan.value.trim()) { keluhan.focus(); return; }
            ok.disabled = true;
            try {
                const res = await fetch(URL_DAFTAR, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                    body: JSON.stringify({ id_jadwal: j.jadwal_id, keluhan: keluhan.value.trim() }),
                });
                const data = await res.json();
                wadah.remove();
                gelembung(data.pesan || data.message || 'Pendaftaran gagal.', 'bot');
            } catch (e) {
                ok.disabled = false;
                gelembung('Maaf, pendaftaran gagal dikirim. Coba lagi.', 'bot');
            }
        });
    }

    async function kirim(teks) {
        gelembung(teks, 'pasien');
        const menunggu = gelembung('Sedang mencari jadwal…', 'bot');
        input.disabled = true;

        try {
            const res = await fetch(URL_PESAN, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: JSON.stringify({ pesan: teks, sistem: sistem ? sistem.value : undefined }),
            });
            if (res.status === 429) throw new Error('Terlalu banyak pesan. Tunggu sebentar ya, Kak.');
            if (!res.ok) {
                // Di mode debug Laravel mengirim pesan error; tampilkan supaya penyebabnya terlihat
                const err = await res.json().catch(() => ({}));
                throw new Error('Maaf, chatbot sedang gangguan. Coba lagi.' + (err.message ? `\n(Detail: ${err.message})` : ''));
            }
            const data = await res.json();
            menunggu.textContent = data.jawaban + (data.error ? `\n(Detail: ${data.error})` : '');
            (data.rekomendasi || []).forEach(j => kartuJadwal(j, 'Daftar jadwal ini'));
            (data.alternatif || []).forEach(j => kartuJadwal(j, 'Daftar alternatif ini'));
        } catch (e) {
            menunggu.textContent = e.message;
        } finally {
            input.disabled = false;
            input.focus();
        }
    }

    document.getElementById('chatbot-buka').addEventListener('click', () => {
        panel.classList.toggle('hidden');
        panel.classList.toggle('flex');
        if (!sudahSapa) {
            gelembung('Halo Kak! Mau periksa ke poli apa dan kapan? Saya bantu carikan jadwal dokternya.', 'bot');
            sudahSapa = true;
        }
        input.focus();
    });
    document.getElementById('chatbot-tutup').addEventListener('click', () => {
        panel.classList.add('hidden');
        panel.classList.remove('flex');
    });

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        const teks = input.value.trim();
        if (!teks || input.disabled) return;
        input.value = '';
        kirim(teks);
    });
})();
</script>
