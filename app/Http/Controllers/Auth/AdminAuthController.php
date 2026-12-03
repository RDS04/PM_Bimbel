<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AdminAuthController extends Controller
{
    /**
     * Pastikan registrasi admin hanya bisa diakses saat setup awal (belum ada admin)
     * atau oleh Admin/Master yang sedang login.
     */
    protected function canAccessAdminRegistration(): bool
    {
        $hasAdmin = User::whereIn('role', ['admin', 'master'])->exists();
        if (!$hasAdmin) {
            return true;
        }

        $currentUser = Auth::guard('web')->user();
        return $currentUser && $currentUser->isAdmin();
    }

    /**
     * Tampilkan form registrasi Admin.
     */
    public function showRegistrationForm()
    {
        if (!$this->canAccessAdminRegistration()) {
            return redirect()->route('login')
                ->with('error', 'Pendaftaran Admin dinonaktifkan untuk publik. Hanya Admin yang dapat menambahkan akun Admin baru.');
        }

        return view('admin.regis');
    }

    /**
     * Proses Registrasi Admin baru.
     */
    public function register(Request $request)
    {
        if (!$this->canAccessAdminRegistration()) {
            abort(403, 'Akses ditolak. Pendaftaran Admin tidak tersedia untuk publik.');
        }

        $email = strtolower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email', 'unique:siswa,email'],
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

        // Buat data di tabel users dengan role 'admin'
        User::create([
            'name' => $request->name,
            'email' => $email,
            'password' => Hash::make($request->password),
            'role' => 'admin',
        ]);

        return redirect()->route('login')
            ->with('success', 'Akun Administrator berhasil dibuat! Silakan masuk dengan email dan kata sandi Anda.')
            ->with('active_tab', 'login');
    }
}
