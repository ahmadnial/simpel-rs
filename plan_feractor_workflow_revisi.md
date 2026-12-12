# Rencana pengajuan ulang setelah revisi verifikasi

Ketika verifikator meminta revisi **kepada pengusul**, pengajuan ulang kembali ke **tahap yang meminta revisi**. Contoh: asesor menyetujui v1 di level 1, level 2 meminta perbaikan, lalu pengusul mengunggah v2. Setelah pengusul memeriksa preview dan menekan Ajukan, level 2 menerima v2. Riwayat tetap menunjukkan bahwa asesor memeriksa v1. Setelah level 2 menyetujui v2, alur maju sesuai template.

“Kembali ke level 2” berarti penugasan mengikuti aturan tahap tersebut (manual, peran, atau kelompok). Orang yang meminta revisi bisa berbeda dari petugas yang mendapat penugasan berikutnya. Tindakan **kembalikan ke verifikator sebelumnya** dan pengembalian oleh penandatangan memiliki alur tersendiri.

## Titik awal di repositori

- Di [DocumentService.php](app/Services/DocumentService.php), `mintaRevisi()` sudah menyimpan keputusan `STATUS_REVISI` pada tiket peminta beserta catatan, pelaku, dan waktu. Tiket tersebut merujuk ke versi dokumen dan tahap workflow.
- `getSubmissionContext()` sudah dipakai untuk menampilkan tujuan pada halaman detail dan menentukan tujuan di transaksi `ajukanDokumen()`. Saat dokumen berstatus revisi, fungsi ini mengambil keputusan revisi terakhir. Jika tiket atau relasi tahap hilang, ekspresi `??` memilih tahap pertama. Ini celah yang perlu ditutup.
- [RevisionPreviewRegressionTest.php](tests/Feature/RevisionPreviewRegressionTest.php) sudah menguji revisi level 2 otomatis dengan level 1 manual. Tes itu langsung mengajukan ulang setelah permintaan revisi. Tambahkan kasus pengusul benar-benar mengganti berkas sehingga versi aktif berubah.

## Urutan pengerjaan

1. **Periksa contoh dan data lama secara baca-saja.** Untuk contoh yang diduga salah antre, urutkan keputusan dan pengajuan berdasarkan waktu. Catat ID dokumen, versi yang diperiksa, tiket peminta, tahap, putaran, versi yang diajukan ulang, dan tahap tiket aktif. Bedakan permintaan revisi kepada pengusul dari keputusan eksplisit untuk turun ke verifikator sebelumnya.
2. **Perjelas pemilihan tujuan di `getSubmissionContext()`.** Draft pertama memakai tahap verifikasi pertama. Untuk dokumen revisi, gunakan tiket keputusan yang mengembalikan dokumen ke pengusul pada siklus terakhir. Cari lintas versi dokumen karena tiket peminta dapat berada di v1 sedangkan berkas perbaikan sudah v2. Cocokkan identitas tahap dengan template dokumen dan pastikan tipenya verifikasi. Jika keputusan terakhir atau tahapnya tidak dapat dipastikan, beri hasil “tujuan revisi perlu dikonfirmasi”. Jangan menebak dari angka level, memilih keputusan lama yang kebetulan lengkap, atau mengarahkan otomatis ke tahap pertama.
3. **Gunakan hasil yang sama pada formulir dan saat submit.** Pada [halaman detail](resources/views/dokumen/show.blade.php), tampilkan “Ajukan kembali ke [nama tahap]” dan catatan peminta. Tampilkan pemilihan petugas hanya jika tahap tujuan memang manual. Jika tujuan belum jelas, jelaskan penyebabnya dan arahkan pengusul menghubungi admin alur. Pada server, validasi lagi setelah dokumen dikunci. Tolak permintaan yang tidak valid sebelum mengubah status atau membuat tiket. Pertahankan validasi preview versi aktif, transaksi, penomoran putaran, serta mekanisme tiket dan notifikasi yang sudah ada.
4. **Batasi perubahan pada pengajuan ulang.** Gunakan relasi dan data keputusan yang sudah disimpan. Rencana ini tidak memerlukan tabel baru, persetujuan otomatis atas versi baru, menu koreksi admin baru, atau penulisan ulang histori.

## Perlakuan dokumen yang sudah ada

| Kondisi saat rilis | Tindakan |
|---|---|
| Masih direvisi pengusul, tahap peminta jelas | Terapkan aturan pada pengajuan ulang berikutnya. |
| Masih direvisi, keputusan hilang atau tahap tidak cocok | Pertahankan status revisi. Laporkan ID dokumen untuk pemeriksaan admin sebelum menentukan koreksi. |
| Sudah diajukan ulang dan diduga salah antre | Laporkan per kasus, beserta keputusan peminta dan tiket aktif. Koreksi operasional perlu keputusan tersendiri dan jejak audit. Jangan memindahkan tiket secara massal saat deploy. |
| Sedang berjalan sesuai tujuan, sudah disahkan, atau diarsipkan | Pertahankan penugasan, berkas, dan riwayat yang ada. |

## Kriteria penerimaan

- Draft baru masuk tahap awal. Jika level 1 sendiri meminta revisi, pengajuan ulang kembali ke level 1.
- Pada contoh v1 → v2 di atas, halaman menampilkan level 2, tiket dan notifikasi baru hanya untuk tahap level 2, dan tiket persetujuan asesor tetap merujuk ke v1. PDF versi yang sudah diperiksa tetap dapat dibuka.
- Jika kemudian level 3 meminta revisi, pengajuan ulang berikutnya masuk level 3. Revisi berulang pada satu tahap mengikuti keputusan terbaru dan catatannya.
- Jika tujuan tidak dapat dipastikan, formulir memberi penjelasan dan submit langsung ke endpoint juga ditolak. Status, tiket, dan histori tetap konsisten.
- Klik Ajukan dua kali menghasilkan satu pengajuan efektif. Pada tahap paralel boleh ada beberapa tiket sesuai aturan tahap, semuanya dalam putaran yang sama.
- Pengembalian eksplisit ke verifikator sebelumnya tetap mengikuti tujuan yang dipilih. Jalankan tes regresi preview dan verifikasi yang sudah ada, lalu uji skenario ganti berkas di staging sebelum rilis.
