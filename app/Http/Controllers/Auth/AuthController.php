<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Siswa;
use App\Models\Setting;
use App\Models\Rating;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

use App\Models\OtpVerification;
use App\Mail\OtpMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Carbon\Carbon;

class AuthController extends Controller
{
    private const MAX_OTP_ATTEMPTS = 5;
    private const OTP_RESEND_COOLDOWN_SECONDS = 60;

    /**
     * Dispatch OTP Email (SMTP, Log, or HTTPS API).
     */
    protected function dispatchOtpEmail(string $email, string $otp, string $name, string $role): array
    {
        $maskedEmail = preg_replace('/(^.).*(@.*$)/', '$1***$2', $email);
        Log::info("Mengirim OTP ({$role}) ke {$maskedEmail}");

        $mailSubject = ($role === 'reset_password' || str_starts_with($role, 'reset_'))
            ? 'Kode OTP Reset Kata Sandi - Paradise of Math'
            : 'Kode OTP Verifikasi - Paradise of Math';

        // 1. Cek apakah ada API Key Brevo (Kirim via HTTPS Port 443 - Bebas Blokir ISP)
        $brevoKey = config('services.brevo.key');
        if (!empty($brevoKey)) {
            try {
                $response = Http::timeout(10)->withHeaders([
                    'api-key' => $brevoKey,
                    'Content-Type' => 'application/json',
                ])->post('https://api.brevo.com/v3/smtp/email', [
                    'sender' => ['name' => 'Paradise of Math', 'email' => config('mail.from.address', 'noreply@paradiseofmath.com')],
                    'to' => [['email' => $email]],
                    'subject' => $mailSubject,
                    'htmlContent' => view('emails.otp', compact('otp', 'name', 'role'))->render(),
                ]);

                if ($response->successful()) {
                    return ['success' => true, 'message' => 'Email OTP berhasil dikirim ke ' . $email];
                } else {
                    Log::error('Brevo API Mail Error: ' . $response->status());
                }
            } catch (\Exception $ex) {
                Log::error('Brevo API Exception: ' . $ex->getMessage());
            }
        }

        // 2. Gunakan Mailer standar Laravel (SMTP atau Log)
        try {
            Mail::to($email)->send(new OtpMail($otp, $name, $role));
            return ['success' => true, 'message' => 'Kode OTP verifikasi telah dikirimkan ke email Anda (' . $email . '). Silakan periksa kotak masuk/spam.'];
        } catch (\Exception $e) {
            Log::error('Gagal mengirim email OTP: ' . $e->getMessage());
            if (app()->environment('local') && config('app.debug')) {
                return ['success' => false, 'message' => 'Peringatan SMTP lokal: Email tidak terkirim. Untuk pengujian lokal, Kode OTP Anda adalah: ' . $otp];
            }
            return ['success' => false, 'message' => 'Gagal mengirim email OTP. Silakan coba klik "Kirim Ulang OTP" beberapa saat lagi atau hubungi admin.'];
        }
    }
    public function information()
    {
        $youtubeLinks = \App\Models\YoutubeLink::orderBy('urutan', 'asc')->orderBy('id', 'desc')->get();
        $ratings = Rating::where('status', 'approved')->latest()->get();
        $avgRating = count($ratings) > 0 ? round($ratings->avg('rating'), 1) : 5.0;
        $totalRatings = count($ratings);
        return view('informasi.index', compact('youtubeLinks', 'ratings', 'avgRating', 'totalRatings'));
    }

    /**
     * Simpan rating dan ulasan pengunjung/siswa.
     */
    public function storeRating(Request $request)
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:100',
            'deskripsi' => 'required|string|max:1000',
            'rating' => 'required|integer|min:1|max:5',
        ], [
            'nama.required' => 'Nama lengkap wajib diisi.',
            'deskripsi.required' => 'Ulasan / deskripsi pengalaman Anda wajib diisi.',
            'rating.required' => 'Silakan beri nilai rating bintang (1-5).',
            'rating.min' => 'Rating minimal 1 bintang.',
            'rating.max' => 'Rating maksimal 5 bintang.',
        ]);

        Rating::create([
            'nama' => $validated['nama'],
            'deskripsi' => $validated['deskripsi'],
            'rating' => $validated['rating'],
            'status' => 'approved',
        ]);

        return redirect()->to(url('/#ulasan-rating'))->with('rating_success', 'Terima kasih! Ulasan dan rating bintang Anda berhasil dikirim.');
    }
    public function showLoginForm()
    {
        if (Auth::guard('siswa')->check()) {
            return redirect()->route('siswa.dashboard');
        }

        if (Auth::guard('web')->check()) {
            return $this->redirectUserBasedOnRole(Auth::guard('web')->user());
        }

        return view('login');
    }

    /**
     * Proses Login.
     */
    public function login(Request $request)
    {
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email'))),
        ]);

        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ], [
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'password.required' => 'Kata sandi wajib diisi.',
        ]);

        $remember = $request->has('remember');

        // 1. Coba login sebagai Siswa
        if (Auth::guard('siswa')->attempt($credentials, $remember)) {
            $request->session()->regenerate();

            $siswa = Auth::guard('siswa')->user();
            if ($siswa->status === 'rejected') {
                $siswa->status = 'pending';
                $siswa->save();
                return redirect()->route('siswa.biodata')
                    ->with('error', 'Pendaftaran Anda sebelumnya ditolak oleh Admin. Seluruh data registrasi telah dibersihkan. Silakan isi kembali biodata Anda dari awal.');
            }
            if ($siswa->status === 'pending') {
                if (empty($siswa->biodata) || !is_array($siswa->biodata) || count($siswa->biodata) === 0) {
                    return redirect()->route('siswa.biodata')
                        ->with('info', 'Selesaikan pendaftaran Anda dan lanjutkan progres pendaftaran! Silakan isi biodata terlebih dahulu.');
                } else {
                    return redirect()->route('siswa.register-kategori')
                        ->with('info', 'Selesaikan pendaftaran Anda dan lanjutkan progres pendaftaran! Silakan pilih paket belajar Anda.');
                }
            }
            if ($siswa->status === 'under_review') {
                return redirect()->route('siswa.pending');
            }

            return redirect()->route('siswa.dashboard')
                ->with('success', 'Selamat datang kembali, ' . $siswa->name . '!');
        }

        // 2. Coba login sebagai Guru atau Admin (tabel users)
        if (Auth::guard('web')->attempt($credentials, $remember)) {
            $request->session()->regenerate();
            $user = Auth::guard('web')->user();

            if ($user && $user->isGuru()) {
                $guruProfile = $user->getOrCreateGuruProfile();
                if (strtolower($guruProfile->status) === 'pending') {
                    Auth::guard('web')->logout();
                    return redirect()->route('guru.pending')
                        ->with('info', 'Akun Guru Anda (' . $user->name . ') saat ini masih dalam proses peninjauan dan menunggu persetujuan (approval) dari Admin.');
                } elseif (strtolower($guruProfile->status) === 'ditolak') {
                    Auth::guard('web')->logout();
                    return redirect()->route('login')
                        ->with('error', 'Maaf, pendaftaran akun Guru Anda (' . $user->name . ') ditolak oleh Admin.');
                }
            }

            return $this->redirectUserBasedOnRole($user)
                ->with('success', 'Selamat datang kembali, ' . $user->name . '!');
        }

        return back()
            ->withInput($request->only('email'))
            ->withErrors([
                'email' => 'Kredensial yang diberikan tidak cocok dengan catatan kami.',
            ]);
    }

    /**
     * Proses Registrasi Akun Baru (Siswa) - Tahap 1: Send OTP.
     */
    public function register(Request $request)
    {
        $email = strtolower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:siswa,email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.unique' => 'Email ini sudah terdaftar.',
            'password.required' => 'Kata sandi wajib diisi.',
            'password.min' => 'Kata sandi minimal harus 8 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        OtpVerification::updateOrCreate(
            ['email' => $email],
            [
                'role' => 'siswa',
                'name' => $request->name,
                'password' => Hash::make($request->password),
                'otp' => $otp,
                'expires_at' => Carbon::now()->addMinutes(10),
            ]
        );

        Cache::forget("otp_attempts:register:{$email}");
        Cache::put("otp_resend_cooldown:{$email}", true, self::OTP_RESEND_COOLDOWN_SECONDS);

        $this->dispatchOtpEmail($email, $otp, $request->name, 'siswa');

        $request->session()->put('otp_email', $email);

        return redirect()->route('verify.otp')
            ->with('success', 'Kode OTP verifikasi telah dikirim ke (' . $email . '). Silakan periksa kotak masuk/spam Anda.');
    }

    /**
     * Tampilkan form registrasi Guru.
     */
    public function showGuruRegisterForm()
    {
        if (Setting::get('guru_register_enabled', '1') === '0') {
            return redirect()->route('login')->with('error', 'Pendaftaran guru/tutor saat ini sedang nonaktif.');
        }
        return view('guru.register');
    }

    /**
     * Proses Registrasi Guru Baru - Tahap 1: Send OTP.
     */
    public function registerGuru(Request $request)
    {
        if (Setting::get('guru_register_enabled', '1') === '0') {
            return redirect()->route('login')->with('error', 'Pendaftaran guru/tutor saat ini sedang nonaktif.');
        }

        $email = strtolower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email', 'unique:siswa,email'],
            'phone' => ['required', 'string', 'max:20', 'regex:/^[0-9+\-\s()]+$/'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.unique' => 'Email ini sudah terdaftar.',
            'phone.required' => 'Nomor telepon wajib diisi.',
            'phone.max' => 'Nomor telepon maksimal 20 karakter.',
            'phone.regex' => 'Format nomor telepon tidak valid.',
            'password.required' => 'Kata sandi wajib diisi.',
            'password.min' => 'Kata sandi minimal harus 8 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        OtpVerification::updateOrCreate(
            ['email' => $email],
            [
                'role' => 'guru',
                'name' => $request->name,
                'phone' => $request->phone,
                'password' => Hash::make($request->password),
                'otp' => $otp,
                'expires_at' => Carbon::now()->addMinutes(10),
            ]
        );

        Cache::forget("otp_attempts:register:{$email}");
        Cache::put("otp_resend_cooldown:{$email}", true, self::OTP_RESEND_COOLDOWN_SECONDS);

        $this->dispatchOtpEmail($email, $otp, $request->name, 'guru');

        $request->session()->put('otp_email', $email);

        return redirect()->route('verify.otp')
            ->with('success', 'Kode OTP verifikasi telah dikirim ke (' . $email . '). Silakan periksa kotak masuk/spam.');
    }

    /**
     * Tampilkan Halaman Verifikasi OTP.
     */
    public function showVerifyOtp(Request $request)
    {
        $email = session('otp_email');

        if (!$email) {
            return redirect()->route('login')->with('error', 'Sesi verifikasi OTP tidak ditemukan. Silakan lakukan registrasi ulang.');
        }

        return view('auth.verify_otp', compact('email'));
    }

    /**
     * Proses Verifikasi Kode OTP.
     */
    public function verifyOtp(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email'],
            'otp' => ['required', 'string', 'digits:6'],
        ], [
            'email.required' => 'Alamat email tidak valid.',
            'otp.required' => 'Kode OTP wajib diisi.',
            'otp.digits' => 'Kode OTP harus berupa 6 digit angka.',
        ]);

        $sessionEmail = session('otp_email');
        $email = strtolower(trim((string) $request->input('email')));

        if (!$sessionEmail || $sessionEmail !== $email) {
            return redirect()->route('login')->with('error', 'Sesi verifikasi OTP tidak valid atau telah berakhir. Silakan daftar kembali.');
        }

        $otpRecord = OtpVerification::where('email', $email)
            ->whereIn('role', ['siswa', 'guru'])
            ->first();

        if (!$otpRecord) {
            return redirect()->route('login')->with('error', 'Data registrasi tidak ditemukan atau telah dikonfirmasi. Silakan daftar kembali.');
        }

        if ($otpRecord->isExpired()) {
            return back()->withInput()->with('error', 'Kode OTP sudah kadaluarsa (lebih dari 10 menit). Silakan klik "Kirim Ulang OTP".');
        }

        $attemptKey = "otp_attempts:register:{$email}";
        if (!hash_equals((string) $otpRecord->otp, (string) $request->otp)) {
            $attempts = Cache::increment($attemptKey);
            if ($attempts === 1) {
                Cache::put($attemptKey, 1, now()->addMinutes(15));
            }
            if ($attempts >= self::MAX_OTP_ATTEMPTS) {
                $otpRecord->delete();
                Cache::forget($attemptKey);
                $request->session()->forget('otp_email');
                return redirect()->route('login')->with('error', 'Terlalu banyak percobaan OTP yang salah. Demi keamanan, silakan lakukan registrasi ulang.');
            }
            $sisa = self::MAX_OTP_ATTEMPTS - $attempts;
            return back()->withInput()->with('error', "Kode OTP yang Anda masukkan salah. Sisa percobaan: {$sisa} kali.");
        }

        Cache::forget($attemptKey);

        // OTP Valid - Buat Akun berdasarkan Role
        if ($otpRecord->role === 'siswa') {
            $siswa = Siswa::create([
                'name' => $otpRecord->name,
                'email' => $otpRecord->email,
                'password' => $otpRecord->password, // Password sudah di-hash saat registrasi
            ]);

            $otpRecord->delete();
            $request->session()->forget('otp_email');

            Auth::guard('siswa')->login($siswa);
            $request->session()->regenerate();

            return redirect()->route('siswa.biodata')
                ->with('success', 'Verifikasi OTP berhasil! Akun Siswa Anda telah aktif. Silakan lengkapi biodata Anda.');
        } elseif ($otpRecord->role === 'guru') {
            $user = User::create([
                'name' => $otpRecord->name,
                'email' => $otpRecord->email,
                'phone' => $otpRecord->phone,
                'password' => $otpRecord->password,
                'role' => 'guru',
            ]);

            \App\Models\Guru::create([
                'user_id' => $user->id,
                'no_telp' => $otpRecord->phone,
                'status' => 'pending',
            ]);

            $otpRecord->delete();
            $request->session()->forget('otp_email');

            return redirect()->route('guru.pending')
                ->with('success', 'Verifikasi OTP berhasil! Pendaftaran Akun Guru Anda sedang dalam proses peninjauan dan menunggu persetujuan (approval) dari Admin.');
        }

        return redirect()->route('login');
    }

    /**
     * Kirim Ulang Kode OTP.
     */
    public function resendOtp(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = strtolower(trim((string) $request->input('email')));
        $allowedEmails = array_filter([session('otp_email'), session('reset_otp_email')]);

        if (!in_array($email, $allowedEmails, true)) {
            return redirect()->route('login')->with('error', 'Sesi OTP tidak valid. Silakan ulangi proses dari awal.');
        }

        $cooldownKey = "otp_resend_cooldown:{$email}";
        if (Cache::has($cooldownKey)) {
            return back()->with('error', 'Mohon tunggu 60 detik sebelum mengirim ulang kode OTP.');
        }

        $otpRecord = OtpVerification::where('email', $email)->first();

        if (!$otpRecord) {
            return redirect()->route('login')->with('error', 'Data registrasi tidak ditemukan. Silakan daftar kembali.');
        }

        $newOtp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpRecord->otp = $newOtp;
        $otpRecord->expires_at = Carbon::now()->addMinutes(10);
        $otpRecord->save();

        Cache::forget("otp_attempts:register:{$email}");
        Cache::forget("otp_attempts:reset:{$email}");
        Cache::put($cooldownKey, true, self::OTP_RESEND_COOLDOWN_SECONDS);

        $result = $this->dispatchOtpEmail($otpRecord->email, $newOtp, $otpRecord->name, $otpRecord->role);

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }

        return back()->with('info', $result['message']);
    }

    /**
     * Tampilkan halaman tunggu peninjauan (Pending) untuk Guru.
     */
    public function showGuruPending()
    {
        return view('guru.pending');
    }

    /**
     * Proses Logout.
     */
    public function logout(Request $request)
    {
        Auth::guard('siswa')->logout();
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('success', 'Anda telah berhasil keluar.');
    }

    /**
     * Tampilkan Halaman Lupa Password (Input Email).
     */
    public function showForgotPassword()
    {
        return view('auth.forgot_password');
    }

    /**
     * Kirim Kode OTP Reset Password ke Email.
     */
    public function sendResetOtp(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email'],
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
        ]);

        $email = strtolower(trim($request->email));
        $name = '';
        $role = '';

        // Cek di Siswa terlebih dahulu
        $siswa = Siswa::where('email', $email)->first();
        if ($siswa) {
            $name = $siswa->name;
            $role = 'siswa';
        } else {
            // Cek di User (Admin / Guru)
            $user = User::where('email', $email)->first();
            if ($user) {
                $name = $user->name;
                $role = $user->role ?? 'user';
            }
        }

        if (!$name) {
            return back()->withInput()->with('error', 'Alamat email (' . $email . ') belum terdaftar di sistem.');
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        OtpVerification::updateOrCreate(
            ['email' => $email],
            [
                'role' => 'reset_' . $role,
                'name' => $name,
                'phone' => '-',
                'password' => '-',
                'otp' => $otp,
                'expires_at' => Carbon::now()->addMinutes(10),
            ]
        );

        Cache::forget("otp_attempts:reset:{$email}");
        Cache::put("otp_resend_cooldown:{$email}", true, self::OTP_RESEND_COOLDOWN_SECONDS);

        $this->dispatchOtpEmail($email, $otp, $name, 'reset_password');

        $request->session()->put('reset_otp_email', $email);

        return redirect()->route('password.otp')
            ->with('success', 'Kode OTP reset kata sandi telah dikirimkan ke email (' . $email . '). Silakan cek kotak masuk/spam.');
    }

    /**
     * Tampilkan Halaman Form Verifikasi OTP & Password Baru.
     */
    public function showResetPasswordOtp(Request $request)
    {
        $email = session('reset_otp_email');

        if (!$email) {
            return redirect()->route('password.request')->with('error', 'Sesi reset kata sandi berakhir. Silakan masukkan email Anda kembali.');
        }

        return view('auth.reset_password_otp', compact('email'));
    }

    /**
     * Eksekusi Reset Password menggunakan OTP.
     */
    public function submitResetPassword(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email'],
            'otp' => ['required', 'string', 'digits:6'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'email.required' => 'Email tidak valid.',
            'otp.required' => 'Kode OTP wajib diisi.',
            'otp.digits' => 'Kode OTP harus 6 digit angka.',
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.min' => 'Kata sandi minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        $sessionEmail = session('reset_otp_email');
        $email = strtolower(trim((string) $request->email));

        if (!$sessionEmail || $sessionEmail !== $email) {
            return redirect()->route('password.request')->with('error', 'Sesi reset kata sandi tidak valid. Silakan ulangi permintaan.');
        }

        $otpRecord = OtpVerification::where('email', $email)
            ->where('role', 'like', 'reset_%')
            ->first();

        if (!$otpRecord) {
            return redirect()->route('password.request')->with('error', 'Permintaan reset kata sandi tidak ditemukan atau sudah diproses. Silakan minta OTP baru.');
        }

        if ($otpRecord->isExpired()) {
            return back()->withInput()->with('error', 'Kode OTP telah kadaluarsa (lebih dari 10 menit). Silakan klik "Kirim Ulang OTP".');
        }

        $attemptKey = "otp_attempts:reset:{$email}";
        if (!hash_equals((string) $otpRecord->otp, (string) $request->otp)) {
            $attempts = Cache::increment($attemptKey);
            if ($attempts === 1) {
                Cache::put($attemptKey, 1, now()->addMinutes(15));
            }
            if ($attempts >= self::MAX_OTP_ATTEMPTS) {
                $otpRecord->delete();
                Cache::forget($attemptKey);
                $request->session()->forget('reset_otp_email');
                return redirect()->route('password.request')->with('error', 'Terlalu banyak percobaan OTP yang salah. Silakan ajukan permintaan reset kata sandi baru.');
            }
            $sisa = self::MAX_OTP_ATTEMPTS - $attempts;
            return back()->withInput()->with('error', "Kode OTP yang Anda masukkan tidak sesuai. Sisa percobaan: {$sisa} kali.");
        }

        Cache::forget($attemptKey);

        // Update password di Siswa atau User
        $hashedPassword = Hash::make($request->password);
        $updated = false;

        $siswa = Siswa::where('email', $email)->first();
        if ($siswa) {
            $siswa->password = $hashedPassword;
            $siswa->save();
            $updated = true;
        }

        $user = User::where('email', $email)->first();
        if ($user) {
            $user->password = $hashedPassword;
            $user->save();
            $updated = true;
        }

        if (!$updated) {
            return back()->withInput()->with('error', 'Akun tidak ditemukan untuk memperbarui kata sandi.');
        }

        $otpRecord->delete();
        $request->session()->forget('reset_otp_email');

        return redirect()->route('login')->with('success', 'Kata sandi Anda berhasil diperbarui. Silakan masuk menggunakan kata sandi baru Anda.');
    }

    /**
     * Redirect user based on their role (for web guard).
     */
    protected function redirectUserBasedOnRole($user)
    {
        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard');
        } elseif ($user->isGuru()) {
            $guruProfile = $user->getOrCreateGuruProfile();
            if (strtolower($guruProfile->status) === 'pending') {
                Auth::guard('web')->logout();
                return redirect()->route('guru.pending')
                    ->with('info', 'Akun Guru Anda (' . $user->name . ') masih dalam proses peninjauan oleh Admin.');
            } elseif (strtolower($guruProfile->status) === 'ditolak') {
                Auth::guard('web')->logout();
                return redirect()->route('login')
                    ->with('error', 'Maaf, pendaftaran akun Guru Anda (' . $user->name . ') ditolak oleh Admin.');
            }
            return redirect()->route('guru.dashboard');
        }

        return redirect()->route('login');
    }
}
