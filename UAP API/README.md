# Sistem Klinik Hewan

Aplikasi web internal untuk pencatatan pemilik dan hewan, kunjungan, triage, serta antrean klinik.

## Persyaratan

- PHP 8.1 atau lebih baru dengan ekstensi `pdo_mysql`, `curl`, dan `mbstring`
- MySQL 8 atau MariaDB
- OmniRoute API (opsional untuk fitur AI)

## Konfigurasi

1. Buat database dan tabel:

   ```bash
   mysql -u root -p < schema.sql
   ```

2. Salin `.env.example` menjadi `.env`, lalu sesuaikan koneksi MySQL dan konfigurasi OmniRoute.

3. Buat akun staf awal:

   ```bash
   php seed.php
   ```

4. Jalankan aplikasi:

   ```bash
   php -S 127.0.0.1:8000 router.php
   ```

5. Buka `http://127.0.0.1:8000`.

Akun awal: `admin` / `Admin123!`. Ganti password segera setelah demonstrasi atau instalasi.

## Integrasi OmniRoute

Triage AI dikirim dari server PHP melalui cURL ke endpoint OpenAI-compatible `/v1/chat/completions`. API key tidak pernah dikirim ke browser. Salin `.env.example` menjadi `.env`, lalu isi:

```dotenv
OMNIROUTE_API_URL=https://omni.ib-center.com/v1/chat/completions
OMNIROUTE_API_KEY=isi_api_key_dari_dashboard_omniroute
OMNIROUTE_MODEL=isi_model_id_yang_tersedia_di_akun
OMNIROUTE_CA_BUNDLE=
```

Gunakan model ID persis seperti yang tertera pada akun OmniRoute. `OMNIROUTE_API_URL` dapat berupa host API atau endpoint lengkap; backend menormalkannya ke `/v1/chat/completions`. Jangan menaruh API key di JavaScript, HTML, atau repositori.

Untuk mengecek konfigurasi dari PHP CLI tanpa menampilkan nilai rahasia, jalankan dari folder proyek:

```powershell
C:\xampp\php\php.exe -r "require 'config.php'; echo json_encode(ai_config_status(), JSON_PRETTY_PRINT), PHP_EOL;"
```

Hasil hanya berisi status boolean, panjang nilai, dan sumber (`.env`, `getenv()`, `$_ENV`, `$_SERVER`, atau `missing`). Helper ini menolak dijalankan melalui web.

Jika cURL melaporkan masalah sertifikat SSL pada Windows/XAMPP, jangan menonaktifkan verifikasi SSL. Perbarui konfigurasi `curl.cainfo` di `php.ini` menggunakan CA bundle resmi, atau isi `OMNIROUTE_CA_BUNDLE` dengan path lokal berkas CA yang valid, lalu restart Apache. Backend tetap memverifikasi sertifikat dan mencatat alasan kegagalan, status HTTP, serta detail cURL yang sudah disanitasi.

Jika key/model kosong atau placeholder, layanan gagal, timeout, atau respons tidak valid, endpoint mengembalikan alasan terstruktur dan ringkasan/urgensi fallback lokal. Aturan fallback mengutamakan kata kunci darurat, lalu sedang, dan default rendah. Staf tetap dapat meninjau dan mengubah hasil sebelum menyimpan.

## Asisten AI

Widget chat mengambang **Asisten AI** tersedia untuk staf yang sudah login. Endpoint `POST /api/chat` menerima JSON `{"message":"..."}` dan mengembalikan JSON `{"reply":"..."}`. Chat hanya membahas informasi klinik hewan, gejala awal, dan alur pendaftaran; respons gejala bukan diagnosis atau pengganti pemeriksaan dokter hewan.

Chatbot menggunakan pengaturan server `OMNIROUTE_API_KEY`, `OMNIROUTE_MODEL`, serta `OMNIROUTE_API_URL` yang sama dengan fitur triage. API key tidak pernah dikirim ke browser. Jika konfigurasi belum tersedia, koneksi gagal, timeout, atau respons tidak valid, endpoint memberikan balasan fallback yang ramah.
