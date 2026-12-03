# Dokumentasi Audit & Perbaikan Keamanan + Performa
**Proyek:** Paradise of Math (POM)  
**Tanggal:** 3 Desember 2026  

Dokumen ini merangkum seluruh temuan audit keamanan (Login, Registrasi, OTP, Otorisasi, SQL Injection, Upload File, Chat) serta perbaikan performa yang telah diterapkan ke dalam codebase.

---

## Ringkasan Perubahan File

| File | Jenis Perubahan | Tujuan Utama |
| :--- | :--- | :--- |
| `app/Http/Middleware/EnsureUserIsAdmin.php` | File Baru | Middleware khusus untuk memastikan hanya role `admin` / `master` yang bisa mengakses route Admin. |
| `bootstrap/app.php` | Dimodifikasi | Mendaftarkan alias middleware `admin`. |
| `routes/web.php` | Dimodifikasi | Menambahkan proteksi `admin` pada `/admin/*` dan `/clear-cache`, serta rate limiting (`throttle`) pada endpoint auth, OTP, chat, dan device log. |
| `app/Http/Controllers/Auth/AdminAuthController.php` | Dimodifikasi | Menutup registrasi admin publik apabila akun admin sudah ada di database. |
| `app/Http/Controllers/Auth/AuthController.php` | Dimodifikasi | Memperketat alur login, registrasi, OTP (attempt lockout, cooldown server-side, `hash_equals`, isolasi sesi), dan pengiriman email. |
| `config/services.php` | Dimodifikasi | Menambahkan konfigurasi `services.brevo.key` agar kompatibel dengan `php artisan config:cache`. |
| `config/mail.php` | Dimodifikasi | Menghapus bypass verifikasi SSL (`verify_peer => false`) pada konfigurasi SMTP. |
| `app/Http/Controllers/Chat/ChatController.php` | Dimodifikasi | Mencegah pemalsuan role `admin` dari endpoint chat publik serta membatasi panjang pesan dan jumlah data. |
| `app/Http/Controllers/DeviceLogController.php` | Dimodifikasi | Mengganti `file_get_contents()` tanpa timeout dengan `Http::timeout(2)->get()` agar tidak memblokir worker PHP. |
| `app/Http/Controllers/Siswa/SiswaController.php` | Dimodifikasi | Mensterilkan nama file upload bukti transfer/pembayaran dan menggunakan permission folder `0755`. |
| `app/Models/Setting.php` | Dimodifikasi | Menambahkan caching in-memory dan Laravel `Cache` pada `Setting::get()` / `Setting::set()`. |
| `public/uploads/.htaccess` | File Baru | Memblokir eksekusi script PHP/CGI di dalam direktori `public/uploads/`. |
| `resources/views/layout/app.blade.php` | Dimodifikasi | Mengoptimalkan interval polling notifikasi global (4s -> 15s) dan menjeda polling saat tab tidak aktif (`document.hidden`). |
| `public/js/informasi.js` | Dimodifikasi | Mengoptimalkan interval polling chat pengunjung (1.5s -> 3.5s) dan menjeda polling saat tab tidak aktif (`document.hidden`). |
| `tests/Feature/AuthAndSecurityTest.php` | File Baru | Suite pengujian otomatis (Pest) untuk memverifikasi seluruh perbaikan keamanan. |

---

## Detail Perubahan per Komponen

### 1. Proteksi Akses Admin & Route Sensitif
* **`app/Http/Middleware/EnsureUserIsAdmin.php` & `bootstrap/app.php`**:
  * Sebelumnya, group route `/admin/*` hanya memakai `middleware('auth:web')`. Karena akun `Guru` juga login menggunakan guard `web`, proteksi level route belum membedakan Admin dan Guru.
  * Kini didaftarkan alias middleware `admin` yang memeriksa `$user->isAdmin()`, dan diterapkan pada seluruh group route admin serta `/clear-cache` di `routes/web.php`.
* **`app/Http/Controllers/Auth/AdminAuthController.php`**:
  * Sebelumnya, `GET /admin/register` dan `POST /admin/register` terbuka untuk siapa saja di internet.
  * Kini dibatasi lewat `canAccessAdminRegistration()`: hanya dapat diakses jika **belum ada** user ber-role `admin`/`master` (setup awal), atau jika user yang mengakses sedang login sebagai `admin`/`master`. Selain itu juga ditambahkan normalisasi email dan pengecekan `unique` di kedua tabel (`users` dan `siswa`).

### 2. Keamanan Login, Registrasi, OTP, & Reset Password
* **Rate Limiting di `routes/web.php`**:
  * `POST /login`: maksimal `10` percobaan per menit (`throttle:10,1`).
  * `POST /register`, `POST /guru/register`, `POST /forgot-password`, `POST /admin/register`, `POST /rating/store`: maksimal `5` percobaan per menit (`throttle:5,1`).
  * `POST /verify-otp` & `POST /reset-password-otp`: maksimal `10` percobaan per menit (`throttle:10,1`).
  * `POST /resend-otp`: maksimal `3` percobaan per menit (`throttle:3,1`).
  * `GET /chat/messages`: `throttle:60,1`; `POST /chat/send`: `throttle:20,1`; `POST /api/device-log/store`: `throttle:30,1`.
* **Perbaikan di `app/Http/Controllers/Auth/AuthController.php`**:
  1. **Batas Percobaan OTP (Max 5x)**: Jika salah memasukkan OTP sebanyak 5 kali pada `verifyOtp()` atau `submitResetPassword()`, record `OtpVerification` langsung dihapus dan sesi OTP di-reset agar tidak bisa di-brute-force.
  2. **Perbandingan Aman (`hash_equals`)**: Mengganti `!==` dengan `hash_equals()` untuk mencegah *timing attack*.
  3. **Cooldown Resend OTP di Server (60 detik)**: Sebelumnya cooldown 60 detik hanya ada di JavaScript (`verify_otp.blade.php`). Kini dikunci juga di server menggunakan `Cache::has("otp_resend_cooldown:{$email}")`.
  4. **Isolasi Sesi & Role OTP**:
     * `showVerifyOtp()` dan `showResetPasswordOtp()` hanya membaca email dari `session('otp_email')` / `session('reset_otp_email')`, tidak lagi menerima `?email=` dari query string URL.
     * `verifyOtp()` memfilter `whereIn('role', ['siswa', 'guru'])`, sedangkan `submitResetPassword()` memfilter `where('role', 'like', 'reset_%')`.
     * Menambahkan `$request->session()->regenerate()` setelah `Auth::guard('siswa')->login($siswa)`.
  5. **Penghapusan Kebocoran OTP**:
     * Menghapus `Log::info("KODE OTP ...: {$otp}")` dan menggantinya dengan log email yang disamarkan (`s***@domain.com`) tanpa isi OTP.
     * Pesan fallback error SMTP tidak lagi menampilkan kode OTP ke pengguna pada environment produksi (hanya muncul jika `app()->environment('local') && config('app.debug')`).
  6. **Validasi Pendaftaran Guru & Email Ganda**:
     * `registerGuru()` kini juga memeriksa `Setting::get('guru_register_enabled', '1') === '0'` pada request `POST` (bukan hanya `GET`).
     * Pendaftaran Siswa maupun Guru kini memeriksa keunikan email pada **kedua** tabel (`siswa` dan `users`) serta menormalisasi email dengan `strtolower(trim(...))`.
  7. **Konfigurasi Email & Brevo**:
     * Menggunakan `config('services.brevo.key')` dan `config('mail.from.address')` menggantikan `env(...)` agar tetap berfungsi saat `php artisan config:cache` aktif di server hosting.
     * Menambahkan `Http::timeout(10)` pada request ke API Brevo.
* **`config/mail.php`**:
  * Menghapus blok `stream.ssl` (`allow_self_signed => true`, `verify_peer => false`, `verify_peer_name => false`) agar verifikasi sertifikat TLS SMTP berjalan normal.

### 3. Keamanan Upload File & Chat
* **`public/uploads/.htaccess`**:
  * Menonaktifkan directory listing (`Options -Indexes -ExecCGI`), mematikan PHP engine (`php_flag engine off`), dan menolak akses eksekusi file ber-ekstensi script (`.php`, `.phtml`, `.phar`, `.sh`, `.py`, dll.).
* **`app/Http/Controllers/Siswa/SiswaController.php`**:
  * Pada `submitBuktiBayar()` dan `submitInvoicePayment()`, nama file tidak lagi memakai `getClientOriginalName()` secara mentah, melainkan dibuat aman menggunakan `$file->guessExtension()` dan random hex (`bin2hex(random_bytes(4))`), serta direktori dibuat dengan izin `0755`.
* **`app/Http/Controllers/Chat/ChatController.php`**:
  * Pada `sendMessage()`, pengunjung publik tidak lagi diizinkan mengirim `sender_role = 'admin'` atau memaksa `$role = 'admin'` melalui nama pengirim `'Admin'` / `'Customer Service PM'` / `'System Bot'`.
  * Menambahkan batas panjang validasi (`session_id` max 100, `sender_name` max 100, `message` max 2000) dan `limit(200)` pada `getMessages()`.

### 4. Performa & Stabilitas Server (Anti-Crash & Anti-Ngelag)
* **`app/Http/Controllers/DeviceLogController.php`**:
  * Mengganti `@file_get_contents("https://ipwhois.app/json/{$rawIp}")` (yang bisa memblokir worker PHP hingga 60 detik jika API eksternal lambat) dengan `Http::timeout(2)->get(...)`, serta memastikan hanya IP publik valid (`FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`) yang di-lookup.
* **`app/Models/Setting.php`**:
  * Menambahkan `$memoryCache` statis per-request dan `Cache::remember("app_setting:{$key}", 300, ...)` agar `Setting::get()` tidak terus-menerus mengeksekusi `Schema::hasTable('settings')` dan query SQL di setiap halaman.
* **`resources/views/layout/app.blade.php` & `public/js/informasi.js`**:
  * Memperlambat polling notifikasi global dari `4000ms` menjadi `15000ms` dan polling chat halaman utama dari `1500ms` menjadi `3500ms`.
  * Menambahkan pengecekan `if (document.hidden) return;` agar browser yang tab-nya sedang tidak dibuka tidak terus-menerus membebani server hosting.

---

## Verifikasi Pengujian

Seluruh perubahan telah diverifikasi menggunakan:
1. **PHP Syntax Check (`php -l`)**: Lulus tanpa error pada seluruh file yang dimodifikasi.
2. **Pest Feature Test (`tests/Feature/AuthAndSecurityTest.php`)**:
   ```bash
   php artisan test tests/Feature/AuthAndSecurityTest.php
   ```
   Hasil: **6 passed (36 assertions)**.

---

## Catatan Penting untuk Hosting Online (Agar Foto & Data Tidak Hilang)

1. **Jangan Simpan File Penting di Filesystem Ephemeral**: Jika memakai layanan cloud berbasis container (Railway, Render, Fly.io, Heroku) tanpa *Persistent Volume*, file di `public/uploads/` dan `storage/app/` akan terhapus setiap kali container restart atau redeploy. Gunakan *Persistent Volume* atau Object Storage (S3 / Cloudflare R2).
2. **Cek Document Root pada Shared Hosting / cPanel**: Pastikan domain mengarah langsung ke folder `public/` milik Laravel agar `public_path('uploads/...')` sama dengan lokasi URL `/uploads/...` yang diakses browser.
3. **Pastikan `.env` Produksi Menggunakan MySQL**: Pastikan `DB_CONNECTION=mysql`, `APP_ENV=production`, dan `APP_DEBUG=false` di server online, lalu jalankan `php artisan config:cache` dan `php artisan route:cache` setelah deploy.
