# Analisis Kebutuhan dan Desain Sistem Klinik Hewan

## 1. Masalah dan Tujuan

Pencatatan kertas berisiko rusak, hilang, lambat dicari, dan tidak memiliki jejak audit kunjungan. Sistem ini menyediakan pencatatan digital internal, pencarian pemilik/hewan, riwayat kunjungan, antrean triage, pembatalan tanpa penghapusan, serta bantuan ringkas AI.

## 2. Aktor

- **Staf klinik:** login, mendaftarkan kunjungan, menjalankan pencarian, mengubah status, membatalkan kunjungan, dan mengubah usulan urgensi.
- **Sistem AI:** merangkum keluhan dan mengusulkan urgensi; tidak melakukan diagnosis atau menyarankan obat.

Pemilik hewan tidak memiliki akun dan tidak mengakses aplikasi.

## 3. Kebutuhan Fungsional

1. Staff dapat login dengan username dan password.
2. Staff dapat mencatat nama pemilik, nomor HP, nama hewan, jenis, ras, umur, keluhan, dan urgensi.
3. Pencarian dilakukan berdasarkan nama hewan atau nomor HP pemilik.
4. Hasil pencarian menampilkan profil hewan, pemilik, dan seluruh riwayat kunjungan.
5. Kunjungan baru berstatus menunggu.
6. Staff dapat mengubah status menunggu menjadi diperiksa, kemudian selesai.
7. Darurat selalu ditampilkan di atas antrean aktif; kunjungan lain mengikuti urutan kedatangan.
8. Selesai dan batal tidak ditampilkan pada antrean aktif.
9. AI menghasilkan ringkasan 1–2 kalimat dan urgensi rendah/sedang/darurat.
10. Staff dapat mengubah atau mengabaikan usulan AI.
11. AI gagal atau offline: sistem menggunakan fallback lokal berbasis kata darurat/moderat.
12. Pembatalan hanya mengubah status menjadi batal dan menyimpan alasan serta riwayat.

## 4. Model Data

- `staff`: akun staf dan kata sandi ter-hash.
- `owners`: pemilik dengan nomor telepon.
- `pets`: hewan yang terhubung ke pemilik beserta jenis, ras, dan umur.
- `visits`: keluhan, ringkasan, urgensi, sumber urgensi, status, nomor antrean, alasan batal, tanggal, dan petugas.

Tidak ada endpoint penghapusan kunjungan. Setiap kunjungan dan pembatalannya tetap tersimpan.

## 5. Aturan Status dan Antrean

```text
menunggu -> diperiksa -> selesai
menunggu/belum selesai -> batal
```

Antrean aktif hanya berisi `menunggu` atau `diperiksa`. Urutan darurat paling atas, kemudian kunjungan darurat dan kunjungan biasa menurut waktu kedatangan.

## 6. API

| Metode | Endpoint | Fungsi |
|---|---|---|
| POST | `/api/auth/login` | Login staf |
| POST | `/api/auth/logout` | Logout |
| GET | `/api/auth/me` | Cek sesi |
| POST | `/api/ai/analyze` | Ringkas keluhan dan usulkan urgensi |
| POST | `/api/patients/register` | Daftarkan pemilik/hewan kunjungan |
| GET | `/api/queue` | Ambil antrean aktif |
| PATCH | `/api/visits/{id}/status` | Ubah status kunjungan |
| POST | `/api/visits/{id}/cancel` | Tandai kunjungan batal |
| GET | `/api/search?q={kata}` | Cari berdasarkan nama hewan atau HP |

## 7. AI dan Fallback

AI dipanggil dari server PHP melalui OmniRoute, sehingga API key tidak pernah dikirim ke browser. Prompt dilarang diagnosis dan penyebutan obat. Respons harus JSON berisi ringkasan dan urgensi. Fallback lokal hanya mengubah urutan triase berdasarkan kata kunci darurat/moderat dan tetap mencantumkan sumber `fallback`.

## 8. Keamanan

- Password memakai `password_hash()` dan `password_verify()`.
- Database memakai PDO prepared statements.
- Sesi PHP menggunakan cookie HttpOnly, SameSite=Lax, dan Secure saat HTTPS.
- Semua endpoint data menggunakan pemeriksaan sesi staf.
- Input divalidasi pada panjang, format status, serta nilai urgensi.
- Konfigurasi rahasia berada di `.env`, tidak disimpan di browser.
- Untuk produksi, gunakan HTTPS, batasi jaringan, gunakan akun database khusus, dan ganti password admin bawaan.

## 9. Di Luar Cakupan Tahap Ini

- Pembayaran QR dan struk digital.
- Laporan keuangan bulanan.
- Integrasi WhatsApp/notifikasi otomatis.
- Akses pemilik hewan.

Pembayaran tetap diproses melalui mesin kasir yang sudah ada.
