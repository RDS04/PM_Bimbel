<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;

use App\Models\Guru;
use App\Models\Mapel;
use App\Models\PaketBelajar;
use App\Models\Rekening;
use App\Models\Siswa;
use App\Models\KategoriSoal;
use App\Models\BankSoal;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Validation\Rule;
use App\Models\RiwayatPembayaran;
use App\Models\YoutubeLink;
use App\Models\Rating;
use App\Models\User;
use App\Models\Chat;
use App\Models\OtpVerification;
use App\Models\HasilUjian;
use App\Models\LandingMedia;

class AdminController extends Controller
{
    /**
     * Tampilkan Dashboard Admin.
     */
    public function index(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $filter = $request->input('filter', 'monthly');
        $year = (int) $request->input('year', now()->year);
        $year = $year > 0 ? $year : now()->year;

        $revenueData = $this->getRevenueChartData($filter, $year);

        return view('admin.dashboard', array_merge(
            compact('filter', 'year'),
            $revenueData
        ));
    }

    /**
     * Ambil data chart pendapatan yang dapat digunakan di dashboard dan laporan.
     */
    private function getRevenueChartData(string $filter, int $year): array
    {
        // 1. Fetch approved transactions from RiwayatPembayaran
        $riwayatQuery = RiwayatPembayaran::with(['siswa.paket'])
            ->where('status', 'approved');

        if ($filter === 'monthly') {
            $riwayatQuery->whereYear('created_at', $year);
        }

        $riwayatPayments = $riwayatQuery->get();

        // Fallback: If no approved records in RiwayatPembayaran, check active Siswa with initial registration
        if ($riwayatPayments->isEmpty()) {
            $initialSiswaQuery = Siswa::with('paket')
                ->where('status', 'active');
            if ($filter === 'monthly') {
                $initialSiswaQuery->whereYear('created_at', $year);
            }
            $activeSiswas = $initialSiswaQuery->get();

            foreach ($activeSiswas as $s) {
                $p = $s->paket;
                $bio = $s->biodata ?? [];
                $jSesi = $bio['jumlah_pertemuan'] ?? 4;
                $det = '';
                if ($s->tipe_paket && $p) {
                    if (str_contains($s->tipe_paket, $p->detail_1)) $det = $p->detail_1;
                    elseif (str_contains($s->tipe_paket, $p->detail_2)) $det = $p->detail_2;
                    elseif (str_contains($s->tipe_paket, $p->detail_3)) $det = $p->detail_3;
                    elseif (str_contains($s->tipe_paket, $p->detail_4)) $det = $p->detail_4;
                }
                $hSesi = $this->extractPrice($det, $p ? $p->harga_max : 450000);
                $tot = $hSesi * ($jSesi ?: 1);

                $riwayatPayments->push((object) [
                    'id'               => $s->id,
                    'siswa'            => $s,
                    'paket'            => $p,
                    'total_harga'      => $tot,
                    'created_at'       => $s->updated_at ?? $s->created_at,
                ]);
            }
        }

        $availableYears = RiwayatPembayaran::where('status', 'approved')
            ->selectRaw('YEAR(created_at) as year')
            ->distinct()
            ->orderByDesc('year')
            ->pluck('year');

        if ($availableYears->isEmpty()) {
            $availableYears = Siswa::where('status', 'active')
                ->selectRaw('YEAR(created_at) as year')
                ->distinct()
                ->pluck('year');
        }

        if ($availableYears->isEmpty()) {
            $availableYears = collect([now()->year]);
        }

        $monthlyLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $monthlyTotals = array_fill(0, 12, 0);
        $yearlyData = [];

        $totalRevenue = 0;
        $paymentCount = 0;

        foreach ($riwayatPayments as $r) {
            $totalHarga = $r->total_harga ?? 0;
            $paymentDate = $r->created_at ? \Carbon\Carbon::parse($r->created_at) : now();
            $monthIndex = (int) $paymentDate->format('n') - 1;
            $paymentYear = (int) $paymentDate->format('Y');

            if ($filter === 'monthly' && $paymentYear === $year && isset($monthlyTotals[$monthIndex])) {
                $monthlyTotals[$monthIndex] += $totalHarga;
            }

            if ($filter === 'yearly') {
                $yearlyData[$paymentYear] = ($yearlyData[$paymentYear] ?? 0) + $totalHarga;
            }

            $totalRevenue += $totalHarga;
            $paymentCount++;
        }

        if ($filter === 'yearly') {
            ksort($yearlyData);
            if (empty($yearlyData)) {
                $yearlyData[now()->year] = 0;
            }
            $chartLabels = array_map('strval', array_keys($yearlyData));
            $chartData = array_values($yearlyData);
        } else {
            $chartLabels = $monthlyLabels;
            $chartData = $monthlyTotals;
        }

        return [
            'availableYears' => $availableYears,
            'chartLabels' => $chartLabels,
            'chartData' => $chartData,
            'totalRevenue' => $totalRevenue,
            'paymentCount' => $paymentCount,
        ];
    }

    /**
     * Tampilkan form kelola harga paket belajar.
     */
    public function inputPrice()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }
        $packages = PaketBelajar::all();
        return view('admin.inputPrice', compact('packages'));
    }

    /**
     * Simpan perubahan paket belajar.
     */
    public function updatePrice(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $paket = PaketBelajar::findOrFail($id);

        $request->validate([
            'nama_paket' => ['required', 'string', 'max:255'],
            'kategori' => ['required', 'string', 'max:255'],
            'deskripsi' => ['required', 'string'],
            'harga_min' => ['required', 'integer', 'min:0'],
            'harga_max' => ['required', 'integer', 'min:0'],
            'detail_1' => ['nullable', 'string', 'max:255'],
            'detail_2' => ['nullable', 'string', 'max:255'],
            'detail_3' => ['nullable', 'string', 'max:255'],
            'detail_4' => ['nullable', 'string', 'max:255'],
            'detail_5' => ['nullable', 'string', 'max:255'],
            'jam_mulai' => ['nullable', 'string', 'max:10'],
        ]);

        // If this package is marked as popular, remove popularity from other packages
        if ($request->has('is_populer')) {
            PaketBelajar::where('id', '!=', $id)->update(['is_populer' => false]);
            $paket->is_populer = true;
        } else {
            $paket->is_populer = false;
        }

        $paket->update([
            'nama_paket' => $request->nama_paket,
            'kategori' => $request->kategori,
            'deskripsi' => $request->deskripsi,
            'harga_min' => $request->harga_min,
            'harga_max' => $request->harga_max,
            'detail_1' => $request->detail_1,
            'detail_2' => $request->detail_2,
            'detail_3' => $request->detail_3,
            'detail_4' => $request->detail_4,
            'detail_5' => $request->detail_5,
            'jam_mulai' => $request->jam_mulai ?? '15:30',
        ]);

        return back()->with('success', 'Paket ' . $paket->nama_paket . ' berhasil diupdate!');
    }

    /**
     * Tampilkan form kelola rekening / e-wallet.
     */
    public function inputRekening()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }
        $rekening = Rekening::all();
        return view('admin.inputRekening', compact('rekening'));
    }

    /**
     * Simpan rekening / e-wallet baru.
     */
    public function storeRekening(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'tipe' => ['required', 'in:bank,ewallet'],
            'nama_bank' => ['required', 'string', 'max:255'],
            'nomor_rekening' => ['required', 'string', 'max:255'],
            'atas_nama' => ['required', 'string', 'max:255'],
        ]);

        Rekening::create([
            'tipe' => $request->tipe,
            'nama_bank' => $request->nama_bank,
            'nomor_rekening' => $request->nomor_rekening,
            'atas_nama' => $request->atas_nama,
        ]);

        return back()->with('success', 'Rekening baru berhasil disimpan!');
    }

    /**
     * Update data rekening / e-wallet yang ada.
     */
    public function updateRekening(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $rekening = Rekening::findOrFail($id);

        $request->validate([
            'tipe' => ['required', 'in:bank,ewallet'],
            'nama_bank' => ['required', 'string', 'max:255'],
            'nomor_rekening' => ['required', 'string', 'max:255'],
            'atas_nama' => ['required', 'string', 'max:255'],
        ]);

        $rekening->update([
            'tipe' => $request->tipe,
            'nama_bank' => $request->nama_bank,
            'nomor_rekening' => $request->nomor_rekening,
            'atas_nama' => $request->atas_nama,
        ]);

        return back()->with('success', 'Rekening ' . $rekening->nama_bank . ' berhasil diupdate!');
    }

    /**
     * Hapus rekening / e-wallet.
     */
    public function deleteRekening($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $rekening = Rekening::findOrFail($id);
        $rekening->delete();

        return back()->with('success', 'Rekening berhasil dihapus!');
    }

    /**
     * Tampilkan Halaman Persetujuan Bukti Transfer Siswa.
     */
    /**
     * Tampilkan Halaman Persetujuan Bukti Transfer & Pendaftaran Siswa Baru.
     */
    public function approvSiswa()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        // Fetch ONLY new student registrations requiring approval (status: 'pending' or 'under_review')
        $students = Siswa::whereIn('status', ['pending', 'under_review'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Fetch active teachers/tutors list for selection in modal
        $gurus = \App\Models\User::where('role', 'guru')->orderBy('name', 'asc')->get();

        return view('admin.approvSiswa', compact('students', 'gurus'));
    }

    /**
     * Setujui pendaftaran dan pembayaran siswa beserta pengalokasian jadwal & tutor.
     */
    public function submitApprovSiswa(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $siswa = Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];

        // Save tipe_paket if provided by Admin in modal
        $tipePaketInput = $request->input('tipe_paket');
        if ($tipePaketInput) {
            $siswa->tipe_paket = $tipePaketInput;
        }

        // Save hari_per_mapel if provided by Admin in modal
        if ($request->has('hari_per_mapel')) {
            $biodata['hari_per_mapel'] = $request->input('hari_per_mapel', []);
        }

        // Save jam_per_mapel if provided by Admin in modal
        if ($request->has('jam_per_mapel')) {
            $biodata['jam_per_mapel'] = $request->input('jam_per_mapel', []);
        }

        // Save tutor_per_mapel if provided by Admin in modal
        if ($request->has('tutor_per_mapel')) {
            $biodata['tutor_per_mapel'] = $request->input('tutor_per_mapel', []);
        }

        // Process any pending mapels if present
        $pendingMapels = $biodata['pending_mapel_jadwal'] ?? [];
        $pendingSesi   = $biodata['pending_sesi_per_mapel'] ?? [];

        if (!empty($pendingMapels)) {
            $activeMapels = $biodata['mapel_jadwal'] ?? [];
            $activeSesi   = $biodata['sesi_per_mapel'] ?? [];

            foreach ($pendingMapels as $idx => $mapelName) {
                if (!in_array($mapelName, $activeMapels)) {
                    $activeMapels[] = $mapelName;
                    $activeSesi[]   = isset($pendingSesi[$idx]) ? (int) $pendingSesi[$idx] : 4;
                }
            }

            $biodata['mapel_jadwal'] = array_values($activeMapels);
            $biodata['sesi_per_mapel'] = array_values($activeSesi);
            $biodata['jumlah_pertemuan'] = array_sum($activeSesi);
            unset($biodata['pending_mapel_jadwal'], $biodata['pending_sesi_per_mapel'], $biodata['pending_hari_per_mapel'], $biodata['pending_tanggal_mulai_per_mapel'], $biodata['pending_jumlah_pertemuan']);
        }

        $siswa->biodata = $biodata;
        $siswa->save();

        return redirect()->route('admin.siswa.approve.index')
            ->with('success', 'Jadwal & pengalokasian bimbingan untuk siswa ' . $siswa->name . ' berhasil disimpan. Siswa kini dapat melanjutkan ke proses pembayaran.');
    }

    /**
     * Tampilkan daftar request tambah mapel untuk siswa aktif.
     */
    public function requestTambahMapel()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $students = Siswa::where('status', 'active')
            ->whereNotNull('biodata')
            ->get()
            ->filter(function ($student) {
                $biodata = $student->biodata ?? [];
                return !empty($biodata['pending_mapel_jadwal']);
            });

        return view('admin.requestTambahMapel', compact('students'));
    }

    /**
     * Set jadwal hari bimbingan untuk permintaan tambah mapel baru oleh Admin.
     */
    public function setJadwalTambahMapel(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $siswa = Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];
        $pendingMapels = $biodata['pending_mapel_jadwal'] ?? [];

        if (empty($pendingMapels)) {
            return back()->with('error', 'Tidak ada permintaan tambah mapel aktif.');
        }

        $hariPerMapelInput = $request->input('hari_per_mapel', []);
        $pendingHari = [];

        foreach ($pendingMapels as $idx => $mName) {
            $pendingHari[$idx] = isset($hariPerMapelInput[$idx]) ? (array) $hariPerMapelInput[$idx] : [];
        }

        $biodata['pending_hari_per_mapel'] = $pendingHari;
        $biodata['pending_mapel_status']   = 'menunggu_pembayaran_siswa';

        $siswa->biodata = $biodata;
        $siswa->save();

        return redirect()->route('admin.siswa.requests.index')
            ->with('success', 'Hari bimbingan untuk mapel baru siswa ' . $siswa->name . ' berhasil ditentukan! Siswa dapat melanjutkan ke tahap pembayaran.');
    }

    /**
     * Approve request tambah mapel tanpa mereset status akun.
     */
    public function approveRequestTambahMapel($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $siswa = Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];

        $biodata = $this->mergePendingBiodata($biodata);
        $siswa->update(['biodata' => $biodata]);

        RiwayatPembayaran::where('siswa_id', $siswa->id)
            ->where('status', 'under_review')
            ->update(['status' => 'approved', 'approved_at' => now()]);

        return back()->with('success', 'Request tambah mapel siswa ' . $siswa->name . ' berhasil disetujui.');
    }

    /**
     * Merge pending schedule & lesson data into active biodata.
     */
    protected function mergePendingBiodata(array $biodata): array
    {
        $pendingMapels = $biodata['pending_mapel_jadwal'] ?? [];
        $pendingSesi = $biodata['pending_sesi_per_mapel'] ?? [];
        $pendingHari = $biodata['pending_hari_per_mapel'] ?? [];
        $pendingTanggal = $biodata['pending_tanggal_mulai_per_mapel'] ?? [];

        if (!empty($pendingMapels)) {
            $activeMapels = $biodata['mapel_jadwal'] ?? [];
            $activeSesi = $biodata['sesi_per_mapel'] ?? [];
            $activeHari = $biodata['hari_per_mapel'] ?? [];
            $activeTanggal = $biodata['tanggal_mulai_per_mapel'] ?? [];

            foreach ($pendingMapels as $idx => $mapelName) {
                if (!in_array($mapelName, $activeMapels)) {
                    $activeMapels[] = $mapelName;
                    $activeSesi[] = isset($pendingSesi[$idx]) ? (int) $pendingSesi[$idx] : 4;
                    $activeHari[] = $pendingHari[$idx] ?? [];
                    $activeTanggal[] = $pendingTanggal[$idx] ?? null;
                }
            }

            $biodata['mapel_jadwal'] = array_values($activeMapels);
            $biodata['sesi_per_mapel'] = array_values($activeSesi);
            $biodata['hari_per_mapel'] = array_values($activeHari);
            $biodata['tanggal_mulai_per_mapel'] = array_values($activeTanggal);
            $biodata['jumlah_pertemuan'] = array_sum($activeSesi);
            unset(
                $biodata['pending_mapel_jadwal'], 
                $biodata['pending_sesi_per_mapel'], 
                $biodata['pending_hari_per_mapel'], 
                $biodata['pending_tanggal_mulai_per_mapel'], 
                $biodata['pending_jumlah_pertemuan'],
                $biodata['pending_mapel_status']
            );
        }

        return $biodata;
    }

    /**
     * Reject request tambah mapel untuk siswa aktif.
     */
    public function rejectRequestTambahMapel($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $siswa = Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];

        unset($biodata['pending_mapel_jadwal'], $biodata['pending_sesi_per_mapel'],$biodata['pending_hari_per_mapel'], $biodata['pending_tanggal_mulai_per_mapel'], $biodata['pending_jumlah_pertemuan']);
        $siswa->update(['biodata' => $biodata]);

         RiwayatPembayaran::where('siswa_id', $siswa->id)
        ->where('status', 'under_review')
        ->update(['status' => 'rejected']);

        return back()->with('success', 'Request tambah mapel siswa ' . $siswa->name . ' berhasil ditolak.');
    }

    /**
     * Tolak pendaftaran dan pembayaran siswa.
     */
    public function rejectSiswa($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $siswa = Siswa::findOrFail($id);

        RiwayatPembayaran::where('siswa_id', $siswa->id)
        ->where('status', 'under_review')
        ->update(['status' => 'rejected']);


        // Reset all registration data EXCEPT email & password
        $siswa->update([
            'paket_id' => null,
            'tipe_paket' => null,
            'whatsapp' => null,
            'sekolah' => null,
            'bukti_transfer' => null,
            'biodata' => null,
            'status' => 'rejected',
        ]);

        return back()->with('success', 'Pendaftaran siswa ' . $siswa->name . ' berhasil ditolak! Semua data registrasi & biodata telah dihapus (kecuali akun email & password) sehingga siswa dapat mendaftar ulang dari awal.');
    }

    /**
     * Tampilkan Halaman Detail Data Registrasi Siswa.
     */
    public function detailSiswa($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $student = Siswa::findOrFail($id);
        $paket = PaketBelajar::find($student->paket_id);
        $gurusList = Guru::with('user')->get();

        $biodata = $student->biodata ?? [];
        $tutorPerMapel = $biodata['tutor_per_mapel'] ?? [];
        $currentGurus = $biodata['tutor_names'] ?? [];

        if (empty($currentGurus) && $student->tipe_paket && preg_match('/Guru:\s*([^|)]+)/i', $student->tipe_paket, $matches)) {
            $currentGurus = array_map('trim', explode(',', $matches[1]));
        }

        $mapelJadwal = $biodata['mapel_jadwal'] ?? [];
        if (empty($mapelJadwal) && $student->tipe_paket && preg_match('/Mapel:\s*([^)|]+)/i', $student->tipe_paket, $matches)) {
            $mapelJadwal = array_map('trim', explode(',', $matches[1]));
        }

        return view('admin.detailData', compact('student', 'paket', 'gurusList', 'currentGurus', 'mapelJadwal', 'tutorPerMapel'));
    }

    /**
     * Atur / assign guru pendamping untuk siswa (dapat diatur per mata pelajaran).
     */
    public function assignTutor(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $siswa = Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];

        $tutorFormattedParts = [];
        $tutorNamesFlat = [];

        // Case 1: Assign per-mapel (e.g. ['Fisika' => 'Guru A', 'Kimia' => 'Guru B'])
        if ($request->has('tutor_per_mapel') && is_array($request->tutor_per_mapel)) {
            $tutorPerMapel = [];
            foreach ($request->tutor_per_mapel as $mapel => $guru) {
                $guruClean = trim($guru);
                if (!empty($guruClean)) {
                    $tutorPerMapel[$mapel] = $guruClean;
                    $tutorFormattedParts[] = $mapel . ': ' . $guruClean;
                    $tutorNamesFlat[] = $guruClean;
                }
            }
            $biodata['tutor_per_mapel'] = $tutorPerMapel;
        }

        // Case 2: Assign general tutors[] checkboxes (legacy/fallback)
        if ($request->has('tutors') && is_array($request->tutors)) {
            $tutorsSelected = array_filter(array_map('trim', $request->tutors));
            $biodata['tutor_names'] = $tutorsSelected;
            if (empty($tutorNamesFlat)) {
                $tutorNamesFlat = $tutorsSelected;
            }
        }

        // Build tutors string for tipe_paket descriptor
        $tutorsStr = !empty($tutorFormattedParts) ? implode(', ', $tutorFormattedParts) : implode(', ', array_unique($tutorNamesFlat));
        if (empty($tutorsStr)) {
            $tutorsStr = 'Belum ditentukan';
        }

        // Update tipe_paket descriptor (e.g. "Guru: Fisika: Guru A, Kimia: Guru B")
        if ($siswa->tipe_paket) {
            if (preg_match('/Guru:\s*([^|)]+)/i', $siswa->tipe_paket)) {
                $newTipePaket = preg_replace('/Guru:\s*([^|)]+)/i', 'Guru: ' . $tutorsStr, $siswa->tipe_paket);
            } else {
                $newTipePaket = $siswa->tipe_paket . ' | Guru: ' . $tutorsStr;
            }
            $siswa->tipe_paket = trim($newTipePaket);
        } else {
            $siswa->tipe_paket = 'Guru: ' . $tutorsStr;
        }

        $siswa->update([
            'biodata' => $biodata,
            'tipe_paket' => $siswa->tipe_paket,
        ]);

        $quotaWarning = [];
        $uniqueAssignedNames = array_unique($tutorNamesFlat);
        foreach ($uniqueAssignedNames as $tName) {
            $gObj = Guru::whereHas('user', function($q) use ($tName) {
                $q->where('name', $tName);
            })->first();
            if ($gObj && $gObj->max_siswa !== null) {
                $countCurrent = Siswa::where('status', 'active')
                    ->where(function($q) use ($tName) {
                        $q->where('tipe_paket', 'LIKE', '%' . $tName . '%')
                          ->orWhereJsonContains('biodata->tutor_names', $tName)
                          ->orWhereJsonContains('biodata->tutor_per_mapel', $tName);
                    })->count();
                if ($countCurrent > $gObj->max_siswa) {
                    $quotaWarning[] = $tName . ' (' . $countCurrent . '/' . $gObj->max_siswa . ' Siswa)';
                }
            }
        }

        $msg = 'Guru pendamping untuk ' . $siswa->name . ' berhasil diatur: ' . $tutorsStr;
        if (!empty($quotaWarning)) {
            $msg .= '. (Perhatian: Guru ' . implode(', ', $quotaWarning) . ' telah melebihi batas kuota siswa!)';
        }

        return back()->with('success', $msg);
    }

    /**
     * Update / Kelola daftar mata pelajaran siswa (tambah / hapus mapel)
     * dan otomatis bersihkan data tutor & jadwal jika mapel dihapus (anti-bug).
     */
    public function updateMapelSiswa(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $siswa = Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];

        // Ambil daftar mapel baru dari request (bisa array string)
        $newMapels = $request->input('mapel_jadwal', []);
        if (is_string($newMapels)) {
            $newMapels = array_map('trim', explode(',', $newMapels));
        }
        $newMapels = array_values(array_unique(array_filter($newMapels)));

        $oldMapels = $biodata['mapel_jadwal'] ?? [];
        if (empty($oldMapels) && $siswa->tipe_paket && preg_match('/Mapel:\s*([^)|]+)/i', $siswa->tipe_paket, $matches)) {
            $oldMapels = array_map('trim', explode(',', $matches[1]));
        }

        // Cari mapel mana saja yang dihapus oleh Admin
        $deletedMapels = array_diff($oldMapels, $newMapels);

        // Update mapel_jadwal di biodata
        $biodata['mapel_jadwal'] = $newMapels;

        // Clean up tutor_per_mapel dan tutor_names jika mapel dihapus (Anti-Bug Guru Nempel)
        $tutorPerMapel = $biodata['tutor_per_mapel'] ?? [];
        if (!empty($deletedMapels)) {
            foreach ($deletedMapels as $dMapel) {
                if (isset($tutorPerMapel[$dMapel])) {
                    unset($tutorPerMapel[$dMapel]);
                }
            }
        }
        $biodata['tutor_per_mapel'] = $tutorPerMapel;
        $biodata['tutor_names'] = array_values(array_unique(array_filter($tutorPerMapel)));

        // Update tipe_paket descriptor string
        $mapelStr = !empty($newMapels) ? implode(', ', $newMapels) : 'Belum dipilih';
        $tutorParts = [];
        foreach ($tutorPerMapel as $mName => $gName) {
            $tutorParts[] = $mName . ': ' . $gName;
        }
        $tutorStr = !empty($tutorParts) ? implode(', ', $tutorParts) : (!empty($biodata['tutor_names']) ? implode(', ', $biodata['tutor_names']) : 'Belum ditentukan');

        if ($siswa->tipe_paket) {
            $tp = $siswa->tipe_paket;
            if (preg_match('/Mapel:\s*([^)|]+)/i', $tp)) {
                $tp = preg_replace('/Mapel:\s*([^)|]+)/i', 'Mapel: ' . $mapelStr, $tp);
            } else {
                $tp .= ' | Mapel: ' . $mapelStr;
            }
            if (preg_match('/Guru:\s*([^|)]+)/i', $tp)) {
                $tp = preg_replace('/Guru:\s*([^|)]+)/i', 'Guru: ' . $tutorStr, $tp);
            }
            $siswa->tipe_paket = trim($tp);
        } else {
            $siswa->tipe_paket = 'Mapel: ' . $mapelStr . ' | Guru: ' . $tutorStr;
        }

        $siswa->update([
            'biodata' => $biodata,
            'tipe_paket' => $siswa->tipe_paket,
        ]);

        return back()->with('success', 'Daftar mata pelajaran untuk ' . $siswa->name . ' berhasil diperbarui!');
    }

    /**
     * Update jenjang, tingkat kelas, dan paket belajar siswa.
     */
    public function updateJenjangSiswa(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'kelas' => ['required', 'string', 'max:255'],
            'jurusan' => ['nullable', 'string', 'max:255'],
            'paket_id' => ['nullable', 'exists:paket_belajar,id'],
        ]);

        $siswa = Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];
        
        $biodata['kelas'] = trim($request->input('kelas'));
        if ($request->has('jurusan')) {
            $biodata['jurusan'] = trim($request->input('jurusan')) ?: '— Tidak berlaku / pilih jurusan —';
        }

        $updateData = ['biodata' => $biodata];

        if ($request->filled('paket_id')) {
            $updateData['paket_id'] = $request->input('paket_id');
        }

        $siswa->update($updateData);

        return back()->with('success', 'Jenjang dan tingkat kelas untuk siswa ' . $siswa->name . ' berhasil diperbarui!');
    }

    /**
     * Update hari bimbingan / bimbel siswa.
     */
    public function updateBimbelDays(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'hari_per_mapel' => ['nullable', 'array'],
            'hari_per_mapel.*' => ['array'],
            'hari_per_mapel.*.*' => ['string', 'in:Senin,Selasa,Rabu,Kamis,Jumat,Sabtu,Minggu'],
        ]);

        $siswa = Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];
        $biodata['hari_per_mapel'] = $request->input('hari_per_mapel', []);

        $siswa->update([
            'biodata' => $biodata,
        ]);

        return back()->with('success', 'Jadwal hari bimbingan per mata pelajaran untuk ' . $siswa->name . ' berhasil diperbarui!');
    }

    /**
     * Update jam mulai dan jam berakhir bimbel siswa per mata pelajaran.
     */
    public function updateJamBimbel(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'jam_per_mapel'             => ['nullable', 'array'],
            'jam_per_mapel.*.jam_mulai' => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
        ]);

        $siswa = Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];

        $durasiMenit = 90; // Semua mata pelajaran durasinya 90 menit
        $jamPerMapelInput = $request->input('jam_per_mapel', []);
        $jamPerMapelFinal = [];

        foreach ($jamPerMapelInput as $idx => $item) {
            $jamMulai = $item['jam_mulai'] ?? null;

            if ($jamMulai) {
                $jamSelesai = date('H:i', strtotime($jamMulai . " + {$durasiMenit} minutes"));
            } else {
                $jamSelesai = null;
            }

            $jamPerMapelFinal[$idx] = [
                'jam_mulai'   => $jamMulai,
                'jam_selesai' => $jamSelesai,
            ];
        }

        $biodata['jam_per_mapel'] = $jamPerMapelFinal;

        $siswa->update([
            'biodata' => $biodata,
        ]);

        return back()->with('success', 'Jam bimbingan per mata pelajaran untuk ' . $siswa->name . ' berhasil diperbarui! Jam berakhir otomatis dihitung +90 menit dari jam mulai.');
    }

    /**
     * Update tanggal mulai bimbel siswa per mata pelajaran.
     */
    public function updateTanggalMulai(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'tanggal_mulai_per_mapel' => ['nullable', 'array'],
            'tanggal_mulai_per_mapel.*' => ['nullable', 'date'],
        ]);

        $siswa = Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];

        $tanggalInput = $request->input('tanggal_mulai_per_mapel', []);
        $biodata['tanggal_mulai_per_mapel'] = $tanggalInput;

        $filtered = array_filter($tanggalInput);
        if (!empty($filtered)) {
            $biodata['tanggal_mulai'] = min($filtered);
        }

        $siswa->update([
            'biodata' => $biodata,
        ]);

        return back()->with('success', 'Tanggal mulai bimbingan per mata pelajaran untuk ' . $siswa->name . ' berhasil diperbarui!');
    }

    /**
     * Tampilkan Halaman Kalender Master Admin untuk seluruh jadwal siswa.
     */
    public function showKalender()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $allStudents = Siswa::whereIn('status', ['active', 'pending', 'under_review'])->get();
        $gurusList   = Guru::with('user')->get();

        $allSessions = [];
        $dayMap = [
            'minggu' => 0, 'senin' => 1, 'selasa' => 2, 'rabu' => 3,
            'kamis' => 4, 'jumat' => 5, 'sabtu' => 6,
            'sunday' => 0, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3,
            'thursday' => 4, 'friday' => 5, 'saturday' => 6
        ];

        foreach ($allStudents as $siswa) {
            $biodata = $siswa->biodata ?? [];

            $mapelJadwal     = $biodata['mapel_jadwal'] ?? [];
            $sesiPerMapel    = $biodata['sesi_per_mapel'] ?? [];
            $hariPerMapel    = $biodata['hari_per_mapel'] ?? [];
            $tanggalPerMapel = $biodata['tanggal_mulai_per_mapel'] ?? [];
            $tutorPerMapel   = $biodata['tutor_per_mapel'] ?? [];

            if (empty($mapelJadwal) && $siswa->tipe_paket) {
                if (preg_match('/Mapel:\s*([^)|]+)/i', $siswa->tipe_paket, $matches)) {
                    $mapelJadwal = array_map('trim', explode(',', $matches[1]));
                }
            }

            if (empty($mapelJadwal)) {
                $mapelJadwal = ['Bimbingan Belajar'];
            }

            $paket = $siswa->paket;
            $jamMulai = $paket ? ($paket->jam_mulai ?? '15:30') : '15:30';
            $durationMinutes = 90;
            if ($paket && preg_match('/(\d+)\s*menit/i', $paket->detail_5 ?? '', $dMatches)) {
                $durationMinutes = (int) $dMatches[1];
            }
            $jamSelesai = date('H:i', strtotime($jamMulai . " + {$durationMinutes} minutes"));

            // Parsed current tutors
            $currentGurus = [];
            if ($siswa->tipe_paket && preg_match('/Guru:\s*([^|)]+)/i', $siswa->tipe_paket, $m)) {
                $currentGurus = array_map('trim', explode(',', $m[1]));
            }

            foreach ($mapelJadwal as $mIdx => $mapelName) {
                $hariList = [];
                $tglMulai = null;
                $limitSesi = 0;

                if (isset($hariPerMapel[$mIdx])) {
                    $rawH = $hariPerMapel[$mIdx];
                    $hariList = is_array($rawH) ? array_values(array_filter($rawH)) : [];
                    $tglMulai = $tanggalPerMapel[$mIdx] ?? ($biodata['tanggal_mulai'] ?? null);
                    $limitSesi = (int)($sesiPerMapel[$mIdx] ?? ($biodata['jumlah_pertemuan'] ?? 0));
                } else {
                    $hariList = $biodata['hari_pertemuan'] ?? [];
                    $tglMulai = $biodata['tanggal_mulai'] ?? null;
                    $limitSesi = (int)($biodata['jumlah_pertemuan'] ?? 0);
                }

                // Fallbacks
                if (empty($hariList) && $siswa->tipe_paket && preg_match('/Hari:\s*([^)|]+)/i', $siswa->tipe_paket, $m)) {
                    $hariList = array_map('trim', explode(',', $m[1]));
                }
                if ($limitSesi === 0 && $siswa->tipe_paket) {
                    if (preg_match('/Total Sesi:\s*(\d+)x/i', $siswa->tipe_paket, $m)) {
                        $limitSesi = (int)$m[1];
                    } elseif (preg_match('/Sesi:\s*(\d+)x/i', $siswa->tipe_paket, $m)) {
                        $limitSesi = (int)$m[1];
                    }
                }
                if (!$tglMulai && $siswa->tipe_paket && preg_match('/Mulai:\s*([\d\-]+)/i', $siswa->tipe_paket, $m)) {
                    $d = trim($m[1]);
                    if (preg_match('/(\d{2})-(\d{2})-(\d{4})/', $d, $dM)) {
                        $tglMulai = $dM[3] . '-' . $dM[2] . '-' . $dM[1];
                    } else {
                        $tglMulai = $d;
                    }
                }
                if (!$tglMulai && $siswa->created_at) {
                    $tglMulai = $siswa->created_at->format('Y-m-d');
                }

                // Tutor assigned for this mapel
                $tutorName = $tutorPerMapel[$mapelName] ?? null;
                if (!$tutorName && !empty($currentGurus)) {
                    foreach ($currentGurus as $cg) {
                        if (str_contains(strtolower($cg), strtolower($mapelName))) {
                            $tutorName = preg_replace('/^(math|english|ipa|ips|fisika|kimia|biologi|matematika):\s*/i', '', $cg);
                        }
                    }
                    if (!$tutorName) {
                        $tutorName = implode(', ', $currentGurus);
                    }
                }
                if (!$tutorName) {
                    $tutorName = 'Belum ditentukan';
                }

                $scheduledDayNums = [];
                foreach ($hariList as $h) {
                    $normH = strtolower(trim($h));
                    if (isset($dayMap[$normH])) {
                        $scheduledDayNums[] = $dayMap[$normH];
                    }
                }

                if ($limitSesi > 0 && !empty($scheduledDayNums) && $tglMulai) {
                    try {
                        $startDate = \Carbon\Carbon::parse($tglMulai);
                        $tempDate = $startDate->copy();
                        $studentSessionCount = 0;

                        for ($d = 0; $d < 730; $d++) {
                            if ($studentSessionCount >= $limitSesi) {
                                break;
                            }
                            $dayOfWeek = $tempDate->dayOfWeek;
                            if (in_array($dayOfWeek, $scheduledDayNums)) {
                                $studentSessionCount++;
                                $dateStr = $tempDate->format('Y-m-d');
                                $allSessions[] = [
                                    'dateStr' => $dateStr,
                                    'student_id' => $siswa->id,
                                    'student_name' => $siswa->name,
                                    'sekolah' => $siswa->sekolah ?? 'Sekolah',
                                    'whatsapp' => $siswa->whatsapp ?? '',
                                    'subject' => $mapelName,
                                    'tutor' => $tutorName,
                                    'time' => $jamMulai . ' - ' . $jamSelesai,
                                    'session_index' => $studentSessionCount,
                                    'total_sessions' => $limitSesi,
                                ];
                            }
                            $tempDate->addDay();
                        }
                    } catch (\Exception $e) {
                        // Ignore errors
                    }
                }
            }
        }

        return view('admin.kalender', compact('allSessions', 'gurusList', 'allStudents'));
    }

    /**
     * Tampilkan Halaman Daftar Siswa Keseluruhan.
     */
    public function daftarSiswa(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $search = $request->input('search');

        $students = Siswa::when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('whatsapp', 'like', "%{$search}%")
                    ->orWhere('sekolah', 'like', "%{$search}%")
                    ->orWhere('biodata->nama_panggilan', 'like', "%{$search}%");
                });
            })
            ->orderBy('created_at', 'desc')
            ->get();

        return view('admin.daftarSiswa', compact('students', 'search'));
    }

    public function toggleStatusSiswa($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $siswa = Siswa::findOrFail($id);

        if ($siswa->status === 'active') {
            $siswa->update(['status' => 'nonaktif']);
            $message = 'Akun siswa ' . $siswa->name . ' berhasil DINONAKTIFKAN.';
        } elseif ($siswa->status === 'nonaktif') {
            $siswa->update(['status' => 'active']);
            $message = 'Akun siswa ' . $siswa->name . ' berhasil DIAKTIFKAN kembali.';
        } else {
            return back()->with('error', 'Status siswa ini (' . $siswa->status . ') tidak dapat diubah dari sini. Gunakan halaman Persetujuan untuk status tersebut.');
        }

        return back()->with('success', $message);
    }

    /**
     * Hapus Permanen Data Siswa oleh Admin/Master.
     */
    public function deleteSiswa($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        try {
            $siswa = Siswa::findOrFail($id);
            $name = $siswa->name;

            // Hapus file bukti transfer jika ada
            if ($siswa->bukti_transfer) {
                LandingMedia::deleteByPath($siswa->bukti_transfer);
                $buktiPath = public_path('uploads/bukti_transfer/' . basename($siswa->bukti_transfer));
                if (file_exists($buktiPath) && is_file($buktiPath)) {
                    @unlink($buktiPath);
                }
            }

            // Hapus pas foto dari biodata jika ada
            if (isset($siswa->biodata['pas_foto']) && $siswa->biodata['pas_foto']) {
                LandingMedia::deleteByPath($siswa->biodata['pas_foto']);
            }

            // Hapus riwayat chat siswa jika ada
            Chat::where('session_id', 'LIKE', '%_' . $siswa->id . '_%')
                ->orWhere('session_id', 'LIKE', 'sg_' . $siswa->id . '_%')
                ->orWhere('session_id', 'LIKE', 'siswa_' . $siswa->id)
                ->orWhere('sender_name', $siswa->name)
                ->delete();

            // Hapus OTP pending jika ada
            if (!empty($siswa->email)) {
                OtpVerification::where('email', $siswa->email)->delete();
            }

            // Hapus riwayat ujian dan pembayaran terkait
            HasilUjian::where('siswa_id', $siswa->id)->delete();
            RiwayatPembayaran::where('siswa_id', $siswa->id)->delete();

            // Hapus data siswa
            $siswa->delete();

            return redirect()->back()->with('success', 'Data siswa "' . $name . '" berhasil dihapus secara permanen dari sistem.');
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Gagal menghapus data siswa: ' . $e->getMessage());
        }
    }

    /**
     * Tampilkan Halaman Daftar Guru/Tutor Keseluruhan.
     */
    public function daftarGuru()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        // Fetch all tutors with their user details
        $gurus = Guru::with('user')->orderBy('created_at', 'desc')->get();
        $guruRegisterEnabled = Setting::get('guru_register_enabled', '1') !== '0';

        $allActiveSiswa = Siswa::where('status', 'active')->get();

        foreach ($gurus as $guru) {
            $gName = $guru->user->name ?? '';
            $gNameNorm = strtolower(trim($gName));
            if ($gNameNorm) {
                $guru->total_siswa_bimbingan = $allActiveSiswa->filter(function($siswa) use ($gNameNorm) {
                    $tpe = strtolower($siswa->tipe_paket ?? '');
                    if (str_contains($tpe, $gNameNorm)) {
                        return true;
                    }
                    $biodata = $siswa->biodata ?? [];
                    if (isset($biodata['tutor_names']) && is_array($biodata['tutor_names'])) {
                        foreach ($biodata['tutor_names'] as $tn) {
                            if (strtolower(trim($tn)) === $gNameNorm) {
                                return true;
                            }
                        }
                    }
                    if (isset($biodata['tutor_per_mapel']) && is_array($biodata['tutor_per_mapel'])) {
                        foreach ($biodata['tutor_per_mapel'] as $tn) {
                            if (strtolower(trim($tn)) === $gNameNorm) {
                                return true;
                            }
                        }
                    }
                    return false;
                })->count();
            } else {
                $guru->total_siswa_bimbingan = 0;
            }
        }

        return view('admin.daftarGuru', compact('gurus', 'guruRegisterEnabled'));
    }

    /**
     * Toggle status aktif/nonaktif tampilan pendaftaran guru di login.
     */
    public function toggleGuruRegisterStatus(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $current = Setting::get('guru_register_enabled', '1');
        $newStatus = ($current === '0') ? '1' : '0';
        Setting::set('guru_register_enabled', $newStatus);

        $msg = ($newStatus === '1')
            ? 'Tampilan link pendaftaran guru ("Ingin bergabung sebagai pengajar? Daftar sebagai Guru") berhasil DIAKTIFKAN.'
            : 'Tampilan link pendaftaran guru ("Ingin bergabung sebagai pengajar? Daftar sebagai Guru") berhasil DINONAKTIFKAN.';

        return redirect()->back()->with('success', $msg);
    }

    /**
     * Update batas maksimal siswa yang bisa diajar oleh guru.
     */
    public function updateMaxSiswa(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'max_siswa' => ['nullable', 'integer', 'min:0'],
        ]);

        $guru = Guru::findOrFail($id);
        $guru->max_siswa = $request->filled('max_siswa') && $request->max_siswa !== '' ? (int)$request->max_siswa : null;
        $guru->save();

        return redirect()->back()->with('success', 'Batas maksimal siswa untuk ' . ($guru->user->name ?? 'Guru') . ' berhasil diperbarui!');
    }

    /**
     * Setujui (Approve) pendaftaran akun guru.
     */
    public function approveGuru($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $guru = Guru::with('user')->findOrFail($id);
        $guru->status = 'aktif';
        $guru->save();

        return redirect()->back()->with('success', 'Akun Guru ' . ($guru->user->name ?? '') . ' berhasil DISETUJUI (AKTIF). Guru tersebut dapat login kembali sekarang.');
    }

    /**
     * Tolak (Reject) pendaftaran akun guru.
     */
    public function rejectGuru($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $guru = Guru::with('user')->findOrFail($id);
        $guru->status = 'ditolak';
        $guru->save();

        return redirect()->back()->with('success', 'Pendaftaran akun Guru ' . ($guru->user->name ?? '') . ' telah DITOLAK.');
    }

    /**
     * Nonaktifkan / Aktifkan Kembali Akun Guru (Status Toggle).
     */
    public function deleteGuru($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        try {
            $guru = Guru::with('user')->findOrFail($id);
            $name = $guru->user->name ?? 'Guru';

            if (strtolower($guru->status ?? '') === 'nonaktif') {
                $guru->status = 'aktif';
                $guru->save();
                $msg = 'Akun Guru (' . $name . ') berhasil DIAKTIFKAN kembali.';
            } else {
                $guru->status = 'nonaktif';
                $guru->save();
                $msg = 'Akun Guru (' . $name . ') berhasil DINONAKTIFKAN.';
            }

            return redirect()->back()->with('success', $msg);
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Gagal memproses status akun guru: ' . $e->getMessage());
        }
    }

    /**
     * Hapus Permanen Data Tutor / Guru oleh Admin/Master.
     */
    public function destroyGuru($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        try {
            $guru = Guru::with('user')->findOrFail($id);
            $user = $guru->user;
            $name = $user->name ?? 'Tutor';

            // Hapus file foto profil jika ada
            if ($guru->foto) {
                LandingMedia::deleteByPath($guru->foto);
            }

            // Hapus pesan chat terkait tutor jika ada
            if ($user) {
                Chat::where('session_id', 'LIKE', '%_' . $user->id)
                    ->orWhere('session_id', 'LIKE', 'guru_' . $user->id)
                    ->orWhere('sender_name', $user->name)
                    ->delete();

                // Hapus OTP pending jika ada
                if (!empty($user->email)) {
                    OtpVerification::where('email', $user->email)->delete();
                }
            }

            // Bersihkan nama tutor dari biodata siswa jika sebelumnya ditugaskan
            if (!empty($name)) {
                $allSiswa = Siswa::all();
                foreach ($allSiswa as $st) {
                    $bio = $st->biodata ?? [];
                    $isChanged = false;
                    if (isset($bio['tutor_names']) && is_array($bio['tutor_names'])) {
                        $filtered = array_values(array_filter($bio['tutor_names'], function ($tn) use ($name) {
                            return strtolower(trim($tn)) !== strtolower(trim($name));
                        }));
                        if (count($filtered) !== count($bio['tutor_names'])) {
                            $bio['tutor_names'] = $filtered;
                            $isChanged = true;
                        }
                    }
                    if (isset($bio['tutor_per_mapel']) && is_array($bio['tutor_per_mapel'])) {
                        foreach ($bio['tutor_per_mapel'] as $mKey => $tVal) {
                            if (strtolower(trim($tVal)) === strtolower(trim($name))) {
                                unset($bio['tutor_per_mapel'][$mKey]);
                                $isChanged = true;
                            }
                        }
                    }
                    if ($isChanged) {
                        $st->biodata = $bio;
                        $st->save();
                    }
                }
            }

            // Hapus data guru dan user terkait (foreign key cascade juga akan membersihkan gurus dan fcm_tokens)
            $guru->delete();
            if ($user) {
                $user->delete();
            }

            return redirect()->back()->with('success', 'Data tutor (' . $name . ') berhasil dihapus secara permanen dari sistem.');
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Gagal menghapus data tutor: ' . $e->getMessage());
        }
    }

    /**
     * Tampilkan Halaman Persetujuan (Approval) Pendaftaran Guru.
     */
    public function approvGuru()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        // Hanya ambil data guru yang berstatus 'pending' (menunggu approval)
        $pendingGurus = Guru::with('user')
            ->where('status', 'pending')
            ->orderBy('created_at', 'desc')
            ->get();

        return view('admin.approvGuru', compact('pendingGurus'));
    }

    /**
     * Tampilkan Halaman Detail Guru/Tutor.
     */
    public function detailGuru($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $guru = Guru::with('user')->findOrFail($id);
        
        $gName = $guru->user->name ?? '';
        $siswaBimbingan = [];
        if ($gName) {
            $siswaBimbingan = Siswa::where('tipe_paket', 'LIKE', '%' . $gName . '%')
                ->orWhereJsonContains('biodata->tutor_names', $gName)
                ->get();
        }

        return view('guru.detail', compact('guru', 'siswaBimbingan'));
    }


    public function inputMapel()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }
        $mapels = Mapel::all();
        return view('admin.inputMapel', compact('mapels'));
    }

    public function storeMapel(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'nama_mapel' => ['required', 'string', 'max:255'],
            'shift' => ['required', 'integer', 'min:1'],
        ]);

        Mapel::create([
            'nama_mapel' => $request->nama_mapel,
            'shift' => $request->shift,
        ]);

        return back()->with('success', 'Mata Pelajaran baru berhasil disimpan!');
    }

    public function updateMapel(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $mapel = Mapel::findOrFail($id);

        $request->validate([
            'nama_mapel' => ['required', 'string', 'max:255'],
            'shift' => ['required', 'integer', 'min:1'],
        ]);

        $mapel->update([
            'nama_mapel' => $request->nama_mapel,
            'shift' => $request->shift,
        ]);

        return back()->with('success', 'Mata Pelajaran ' . $mapel->nama_mapel . ' berhasil diupdate!');
    }

    public function deleteMapel($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $mapel = Mapel::findOrFail($id);
        $mapel->delete();

        return back()->with('success', 'Mata Pelajaran berhasil dihapus!');
    }

    public function inputHargaBuku()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $mapels = Mapel::orderBy('nama_mapel', 'asc')->get();
        return view('admin.inputHargaBuku', compact('mapels'));
    }

    public function updateHargaBuku(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'harga_buku' => 'required|array',
            'harga_buku.*' => 'nullable|numeric|min:0',
        ]);

        $hargaBukuInput = $request->input('harga_buku', []);
        foreach ($hargaBukuInput as $mapelId => $harga) {
            $mapel = Mapel::find($mapelId);
            if ($mapel) {
                $mapel->update([
                    'harga_buku' => (int) $harga
                ]);
            }
        }

        return back()->with('success', 'Harga buku mata pelajaran berhasil diperbarui!');
    }

    public function tambahSiswa()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        return view('admin.tambahSiswa');
    }

    /**
     * Simpan token FCM dari Admin browser.
     */
    public function saveFcmToken(Request $request)
    {
        $request->validate([
            'token' => ['required', 'string'],
        ]);

        if (Auth::check() && Auth::user()->isAdmin()) {
            \Illuminate\Support\Facades\DB::table('fcm_tokens')->updateOrInsert(
                ['user_id' => Auth::id(), 'token' => $request->token],
                ['updated_at' => now(), 'created_at' => now()]
            );
            return response()->json(['message' => 'FCM Token berhasil disimpan']);
        }

        return response()->json(['error' => 'Akses ditolak'], 403);
    }

    /**
     * Ambil daftar notifikasi untuk header navbar Admin.
     */
    public function getNotifications()
    {
        if (!Auth::check() || !Auth::user()->isAdmin()) {
            return response()->json(['error' => 'Akses ditolak'], 403);
        }

        $notifications = \Illuminate\Support\Facades\DB::table('notifications')
            ->orderBy('created_at', 'desc')
            ->take(10)
            ->get();

        $unreadCount = \Illuminate\Support\Facades\DB::table('notifications')
            ->where('is_read', false)
            ->count();

        return response()->json([
            'notifications' => $notifications,
            'unread_count' => $unreadCount
        ]);
    }

    /**
     * Tandai semua notifikasi telah dibaca.
     */
    public function markNotificationsRead()
    {
        if (!Auth::check() || !Auth::user()->isAdmin()) {
            return response()->json(['error' => 'Akses ditolak'], 403);
        }

        \Illuminate\Support\Facades\DB::table('notifications')
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json(['message' => 'Notifikasi ditandai telah dibaca']);
    }

    /**
     * Tampilkan Semua Riwayat Transaksi Pembayaran Siswa.
     */
    public function allRiwayatPayment()
    {
        if (!Auth::check() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $riwayatList = \App\Models\RiwayatPembayaran::with(['siswa', 'paket'])
            ->orderBy('created_at', 'desc')
            ->get();

        $payments = $riwayatList->map(function ($riwayat) {
            $siswa = $riwayat->siswa;
            $paket = $riwayat->paket;

            $jumlahSesi  = $riwayat->jumlah_sesi ?: 1;
            $hargaPerSesi = $jumlahSesi > 0 ? intdiv($riwayat->total_harga, $jumlahSesi) : $riwayat->total_harga;

            // Mapping status histori -> label status yang sudah dikenal blade (active/under_review/rejected)
            $displayStatus = match ($riwayat->status) {
                'approved'     => 'active',
                'rejected'     => 'rejected',
                default        => 'under_review',
            };

            return (object) [
                'id'               => $riwayat->id, // ← sekarang ID transaksi asli, bukan ID siswa
                'name'             => $siswa->name ?? '(Siswa terhapus)',
                'email'            => $siswa->email ?? '-',
                'whatsapp'         => $siswa->whatsapp ?? null,
                'nama_paket'       => $paket ? $paket->nama_paket : 'Pendaftaran Bimbel',
                'tipe_paket'       => $riwayat->tipe_paket_snapshot,
                'total_bayar'      => $riwayat->total_harga,
                'harga_sesi'       => $hargaPerSesi,
                'jumlah_pertemuan' => $jumlahSesi,
                'bukti_transfer'   => $riwayat->bukti_transfer,
                'status'           => $displayStatus,
                'tanggal'          => $riwayat->created_at->format('d M Y H:i'),
            ];
        });

        return view('admin.allRiwayatPayment', compact('payments'));
    }

    /**
     * Tampilkan Halaman Persetujuan (Approve) Pembayaran Bulanan / SPP Siswa.
     */
    public function approvePembayaranPage()
    {
        if (!Auth::check() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $pendingPayments = \App\Models\RiwayatPembayaran::with(['siswa', 'paket'])
            ->where('status', 'under_review')
            ->where('tipe_paket_snapshot', 'NOT LIKE', '%Tambah Mapel%')
            ->orderBy('created_at', 'desc')
            ->get();

        return view('admin.approvePembayaran', compact('pendingPayments'));
    }

    /**
     * Tampilkan Laporan Pendapatan Pembayaran Siswa.
     */
    public function laporanPendapatan(Request $request)
    {
        if (!Auth::check() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }
        $filter = $request->input('filter', 'monthly');
        $year = (int) $request->input('year', now()->year);
        $year = $year > 0 ? $year : now()->year;

        // Fetch ALL approved transactions from RiwayatPembayaran
        $riwayatQuery = \App\Models\RiwayatPembayaran::with(['siswa.paket'])
            ->where('status', 'approved');

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $riwayatQuery->whereBetween('created_at', [$request->start_date . ' 00:00:00', $request->end_date . ' 23:59:59']);
        } elseif ($filter === 'monthly') {
            $riwayatQuery->whereYear('created_at', $year);
        }

        $riwayatPayments = $riwayatQuery->orderBy('created_at', 'desc')->get();

        // Fallback: If no records in RiwayatPembayaran, include active Siswa with initial registration proof
        if ($riwayatPayments->isEmpty()) {
            $initialSiswa = Siswa::with('paket')
                ->whereNotNull('bukti_transfer')
                ->where('bukti_transfer', '!=', '')
                ->where('status', 'active');
            if ($filter === 'monthly') {
                $initialSiswa->whereYear('updated_at', $year);
            }
            $activeSiswas = $initialSiswa->get();

            foreach ($activeSiswas as $s) {
                $p = $s->paket;
                $bio = $s->biodata ?? [];
                $jSesi = $bio['jumlah_pertemuan'] ?? 4;
                $det = '';
                if ($s->tipe_paket && $p) {
                    if (str_contains($s->tipe_paket, $p->detail_1)) $det = $p->detail_1;
                    elseif (str_contains($s->tipe_paket, $p->detail_2)) $det = $p->detail_2;
                    elseif (str_contains($s->tipe_paket, $p->detail_3)) $det = $p->detail_3;
                    elseif (str_contains($s->tipe_paket, $p->detail_4)) $det = $p->detail_4;
                }
                $hSesi = $this->extractPrice($det, $p ? $p->harga_max : 450000);
                $tot = $hSesi * ($jSesi ?: 1);

                $riwayatPayments->push((object) [
                    'id'               => $s->id,
                    'siswa'            => $s,
                    'paket'            => $p,
                    'tipe_paket_snapshot' => $s->tipe_paket ?: 'Pendaftaran Bimbel',
                    'total_harga'      => $tot,
                    'jumlah_sesi'      => $jSesi,
                    'payment_method'   => 'Transfer Bank',
                    'created_at'       => $s->updated_at ?? $s->created_at,
                    'approved_at'      => $s->updated_at ?? $s->created_at,
                ]);
            }
        }

        $availableYears = \App\Models\RiwayatPembayaran::where('status', 'approved')
            ->selectRaw('YEAR(created_at) as year')
            ->distinct()
            ->orderByDesc('year')
            ->pluck('year');

        if ($availableYears->isEmpty()) {
            $availableYears = collect([now()->year]);
        }

        $monthlyLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $monthlyTotals = array_fill(0, 12, 0);
        $yearlyData = [];

        $totalRevenue = 0;
        $paymentCount = 0;

        $packageTotals = [];
        $tutorTotals = [];

        foreach ($riwayatPayments as $r) {
            $siswa = $r->siswa;
            $paket = $r->paket ?? ($siswa ? $siswa->paket : null);
            $biodata = $siswa ? ($siswa->biodata ?? []) : [];
            $totalHarga = $r->total_harga;
            $jumlahSesi = $r->jumlah_sesi ?? 1;

            $paymentDate = $r->created_at;
            $monthIndex = $paymentDate ? ((int) $paymentDate->format('n') - 1) : null;
            $paymentYear = $paymentDate ? (int) $paymentDate->format('Y') : now()->year;

            if ($filter === 'monthly' && $paymentYear === $year && $monthIndex !== null) {
                $monthlyTotals[$monthIndex] += $totalHarga;
            }

            if ($filter === 'yearly') {
                $yearlyData[$paymentYear] = ($yearlyData[$paymentYear] ?? 0) + $totalHarga;
            }

            $totalRevenue += $totalHarga;
            $paymentCount++;

            // Package aggregate
            $pname = $paket ? $paket->nama_paket : ($r->tipe_paket_snapshot ?: 'Umum');
            if (!isset($packageTotals[$pname])) {
                $packageTotals[$pname] = ['revenue' => 0, 'count' => 0];
            }
            $packageTotals[$pname]['revenue'] += $totalHarga;
            $packageTotals[$pname]['count'] += 1;

            // Tutor aggregate
            $tutors = $biodata['tutor_names'] ?? [];
            if (empty($tutors) && $siswa && $siswa->tipe_paket) {
                if (preg_match('/Guru:\s*([^|]+)/i', $siswa->tipe_paket, $m)) {
                    $tutors = array_map('trim', explode(',', $m[1]));
                }
            }
            if (empty($tutors)) {
                $tutors = ['Belum Ditentukan'];
            }

            $tutorCount = count($tutors) ?: 1;
            foreach ($tutors as $t) {
                if (!isset($tutorTotals[$t])) {
                    $tutorTotals[$t] = ['sesi' => 0, 'siswa' => 0, 'revenue' => 0, 'unique_siswa' => []];
                }
                $tutorTotals[$t]['sesi'] += $jumlahSesi / $tutorCount;
                if ($siswa && !in_array($siswa->id, $tutorTotals[$t]['unique_siswa'])) {
                    $tutorTotals[$t]['unique_siswa'][] = $siswa->id;
                    $tutorTotals[$t]['siswa'] += 1;
                }
                $tutorTotals[$t]['revenue'] += $totalHarga / $tutorCount;
            }
        }

        if ($filter === 'yearly') {
            ksort($yearlyData);
            $chartLabels = array_map('strval', array_keys($yearlyData));
            $chartData = array_values($yearlyData);
        } else {
            $chartLabels = $monthlyLabels;
            $chartData = $monthlyTotals;
        }

        // prepare package list sorted by revenue desc
        uasort($packageTotals, function ($a, $b) {
            return $b['revenue'] <=> $a['revenue'];
        });

        // prepare tutor list sorted by revenue desc
        foreach ($tutorTotals as $k => $v) {
            // round numeric fields
            $tutorTotals[$k]['sesi'] = (int) round($v['sesi']);
            $tutorTotals[$k]['revenue'] = (int) round($v['revenue']);
        }
        uasort($tutorTotals, function ($a, $b) {
            return $b['revenue'] <=> $a['revenue'];
        });

        $avgPerTransaction = $paymentCount ? (int) round($totalRevenue / $paymentCount) : 0;
        $monthlyTarget = 15000000; // default target — can be made configurable
        $targetPercent = $monthlyTarget > 0 ? min(100, (int) round($totalRevenue / $monthlyTarget * 100)) : 0;

        return view('admin.laporanPendapatan', array_merge(
            compact('filter', 'year'),
            [
                'availableYears' => $availableYears,
                'chartLabels' => $chartLabels,
                'chartData' => $chartData,
                'totalRevenue' => $totalRevenue,
                'paymentCount' => $paymentCount,
                'avgPerTransaction' => $avgPerTransaction,
                'monthlyTarget' => $monthlyTarget,
                'targetPercent' => $targetPercent,
                'packageTotals' => $packageTotals,
                'tutorTotals' => $tutorTotals,
                'riwayatPayments' => $riwayatPayments,
            ]
        ));
    }

    /**
     * Helper untuk mengekstrak harga numerik dari deskripsi string.
     */
    private function extractPrice($str, $default)
    {
        if (empty($str)) {
            return $default;
        }
        if (preg_match('/(\d+)\s*K/i', $str, $matches)) {
            $val = (int) $matches[1] * 1000;
            if ($val >= 1000) return $val;
        }
        if (preg_match('/Rp\s*([\d\.\,]+)/i', $str, $matches)) {
            $val = (int) preg_replace('/[^\d]/', '', $matches[1]);
            if ($val >= 1000) return $val;
        }
        if (preg_match_all('/(\d[\d\.]*)/', $str, $matches)) {
            foreach ($matches[1] as $m) {
                $clean = (int) str_replace(['.', ','], '', $m);
                if ($clean >= 1000) {
                    return $clean;
                }
            }
        }
        return $default;
    }

    /**
     * Export laporan pendapatan ke CSV (Excel compatible).
     */
    public function exportRevenueExcel(Request $request)
    {
        if (!Auth::check() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $filter = $request->input('filter', 'monthly');
        $year = (int) $request->input('year', now()->year);
        $start = $request->input('start_date');
        $end = $request->input('end_date');

        $paymentsQuery = Siswa::with('paket')
            ->whereNotNull('bukti_transfer')
            ->where('bukti_transfer', '!=', '')
            ->where('status', 'active');

        if ($filter === 'monthly') {
            $paymentsQuery->whereYear('updated_at', $year);
        }
        if ($start && $end) {
            $paymentsQuery->whereBetween('updated_at', [$start . ' 00:00:00', $end . ' 23:59:59']);
        }

        $payments = $paymentsQuery->get();

        $filename = 'laporan_pendapatan_' . now()->format('Ymd_His') . '.csv';

        $columns = ['ID', 'Nama', 'Email', 'Paket', 'Jumlah Pertemuan', 'Total Bayar', 'Tanggal'];

        $callback = function() use ($payments, $columns) {
            $file = fopen('php://output', 'w');
            // BOM for Excel UTF-8
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($file, $columns);

            foreach ($payments as $siswa) {
                $paket = $siswa->paket;
                $biodata = $siswa->biodata ?? [];
                $jumlahPertemuan = $biodata['jumlah_pertemuan'] ?? null;
                if (!$jumlahPertemuan && $siswa->tipe_paket) {
                    if (preg_match('/Sesi:\s*(\d+)x/i', $siswa->tipe_paket, $m)) {
                        $jumlahPertemuan = (int) $m[1];
                    }
                }
                $detailString = '';
                if ($siswa->tipe_paket && $paket) {
                    if (str_contains($siswa->tipe_paket, $paket->detail_1)) $detailString = $paket->detail_1;
                    elseif (str_contains($siswa->tipe_paket, $paket->detail_2)) $detailString = $paket->detail_2;
                    elseif (str_contains($siswa->tipe_paket, $paket->detail_3)) $detailString = $paket->detail_3;
                    elseif (str_contains($siswa->tipe_paket, $paket->detail_4)) $detailString = $paket->detail_4;
                }
                $hargaPerSesi = $this->extractPrice($detailString, $paket ? $paket->harga_max : 0);
                $totalHarga = $hargaPerSesi * ($jumlahPertemuan ?: 1);

                $row = [
                    $siswa->id,
                    $siswa->name,
                    $siswa->email,
                    $paket ? $paket->nama_paket : '-',
                    $jumlahPertemuan ?: 1,
                    $totalHarga,
                    $siswa->updated_at ? $siswa->updated_at->format('Y-m-d H:i:s') : ($siswa->created_at ? $siswa->created_at->format('Y-m-d H:i:s') : ''),
                ];
                fputcsv($file, $row);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Export laporan pendapatan ke PDF (menggunakan barryvdh/laravel-dompdf jika tersedia),
     * fallback: render HTML printable view for manual PDF export.
     */
    public function exportRevenuePdf(Request $request)
    {
        if (!Auth::check() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $filter = $request->input('filter', 'monthly');
        $year = (int) $request->input('year', now()->year);
        $start = $request->input('start_date');
        $end = $request->input('end_date');

        // reuse logic to gather aggregated data
        $data = $this->getRevenueExportData($filter, $year, $start, $end);

        // If dompdf available, generate PDF
        if (class_exists('\Barryvdh\DomPDF\Facade\Pdf') || class_exists('\Barryvdh\DomPDF\PDF')) {
            try {
                $pdf = app()->make('\Barryvdh\DomPDF\Facade\Pdf')::loadView('admin.laporanPendapatanPdf', $data);
                return $pdf->stream('laporan_pendapatan_' . now()->format('Ymd_His') . '.pdf');
            } catch (\Throwable $e) {
                // fallback to HTML view
            }
        }

        // fallback: return printable HTML and let user save as PDF
        return view('admin.laporanPendapatanPdf', $data);
    }

    /**
     * Helper to collect data used by export PDF and other exporters.
     */
    private function getRevenueExportData(string $filter, int $year, $start = null, $end = null): array
    {
        $paymentsQuery = Siswa::with('paket')
            ->whereNotNull('bukti_transfer')
            ->where('bukti_transfer', '!=', '')
            ->where('status', 'active');

        if ($filter === 'monthly') {
            $paymentsQuery->whereYear('updated_at', $year);
        }
        if ($start && $end) {
            $paymentsQuery->whereBetween('updated_at', [$start . ' 00:00:00', $end . ' 23:59:59']);
        }

        $payments = $paymentsQuery->get();

        $rows = [];
        foreach ($payments as $siswa) {
            $paket = $siswa->paket;
            $biodata = $siswa->biodata ?? [];
            $jumlahPertemuan = $biodata['jumlah_pertemuan'] ?? null;
            if (!$jumlahPertemuan && $siswa->tipe_paket) {
                if (preg_match('/Sesi:\s*(\d+)x/i', $siswa->tipe_paket, $m)) {
                    $jumlahPertemuan = (int) $m[1];
                }
            }
            $detailString = '';
            if ($siswa->tipe_paket && $paket) {
                if (str_contains($siswa->tipe_paket, $paket->detail_1)) $detailString = $paket->detail_1;
                elseif (str_contains($siswa->tipe_paket, $paket->detail_2)) $detailString = $paket->detail_2;
                elseif (str_contains($siswa->tipe_paket, $paket->detail_3)) $detailString = $paket->detail_3;
                elseif (str_contains($siswa->tipe_paket, $paket->detail_4)) $detailString = $paket->detail_4;
            }
            $hargaPerSesi = $this->extractPrice($detailString, $paket ? $paket->harga_max : 0);
            $totalHarga = $hargaPerSesi * ($jumlahPertemuan ?: 1);

            $rows[] = [
                'id' => $siswa->id,
                'name' => $siswa->name,
                'email' => $siswa->email,
                'paket' => $paket ? $paket->nama_paket : '-',
                'jumlah_pertemuan' => $jumlahPertemuan ?: 1,
                'total' => $totalHarga,
                'tanggal' => $siswa->updated_at ? $siswa->updated_at->format('Y-m-d H:i:s') : ($siswa->created_at ? $siswa->created_at->format('Y-m-d H:i:s') : ''),
            ];
        }

        return ['rows' => $rows, 'filter' => $filter, 'year' => $year, 'start' => $start, 'end' => $end];
    }

    /**
     * Tampilkan Halaman Kelola Foto Landing Page.
     */
    public function showFotoMenu()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        // Migrasi otomatis file hero lama dari disk ke database (jika ada)
        $heroDir = public_path('uploads/landing/hero');
        $possibleExts = ['jpg', 'jpeg', 'png', 'webp'];
        foreach ($possibleExts as $ext) {
            $legacyPath = public_path("uploads/landing/hero_image.{$ext}");
            if (file_exists($legacyPath)) {
                $mime = @mime_content_type($legacyPath) ?: "image/{$ext}";
                LandingMedia::create([
                    'category' => 'hero',
                    'filename' => "hero_image.{$ext}",
                    'mime_type' => $mime,
                    'size_bytes' => filesize($legacyPath) ?: 0,
                    'data' => base64_encode(file_get_contents($legacyPath)),
                ]);
                @unlink($legacyPath);
            }
        }
        if (is_dir($heroDir)) {
            $legacyFiles = glob($heroDir . '/*.{jpg,jpeg,png,webp,JPG,JPEG,PNG,WEBP}', GLOB_BRACE) ?: [];
            foreach ($legacyFiles as $file) {
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                $mime = @mime_content_type($file) ?: "image/{$ext}";
                LandingMedia::create([
                    'category' => 'hero',
                    'filename' => basename($file),
                    'mime_type' => $mime,
                    'size_bytes' => filesize($file) ?: 0,
                    'data' => base64_encode(file_get_contents($file)),
                ]);
                @unlink($file);
            }
        }

        $heroRecords = LandingMedia::where('category', 'hero')
            ->orderByDesc('id')
            ->get();

        $heroImages = [];
        foreach ($heroRecords as $record) {
            $heroImages[] = [
                'id' => $record->id,
                'filename' => $record->filename,
                'url' => $record->getPublicUrl(),
                'mtime' => $record->updated_at ? $record->updated_at->timestamp : time(),
                'size' => round(($record->size_bytes ?: 0) / 1024, 1) . ' KB',
            ];
        }

        return view('admin.fotoMenu', compact('heroImages'));
    }

    /**
     * Update / Tambah Foto Hero (Mendukung Multi-Upload & Tersimpan di Database).
     */
    public function updateHeroFoto(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'hero_images' => ['required'],
            'hero_images.*' => ['image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
        ], [
            'hero_images.required' => 'File foto wajib dipilih.',
            'hero_images.*.image' => 'File harus berupa foto/gambar.',
            'hero_images.*.mimes' => 'Format gambar harus jpeg, png, jpg, atau webp.',
            'hero_images.*.max' => 'Ukuran gambar maksimal adalah 5MB per file.',
        ]);

        $files = $request->file('hero_images');
        if (!is_array($files)) {
            $files = [$files];
        }

        $count = 0;
        foreach ($files as $file) {
            if ($file && $file->isValid()) {
                $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
                $fileName = 'hero_' . time() . '_' . rand(1000, 9999) . '.' . $ext;
                $mimeType = $file->getMimeType() ?: "image/{$ext}";
                $rawContent = file_get_contents($file->getRealPath());

                if ($rawContent !== false) {
                    LandingMedia::create([
                        'category' => 'hero',
                        'filename' => $fileName,
                        'mime_type' => $mimeType,
                        'size_bytes' => strlen($rawContent),
                        'data' => base64_encode($rawContent),
                    ]);
                    $count++;
                }
            }
        }

        return back()->with('success', "{$count} foto Hero baru berhasil disimpan ke database! Foto akan tampil dan berganti otomatis di Landing Page.");
    }

    /**
     * Hapus Spesifik Foto Hero dari Database.
     */
    public function deleteHeroFotoSingle(Request $request = null)
    {
        $request = $request ?: request();

        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $id = $request->input('id');
        if ($id) {
            $deleted = LandingMedia::where('id', $id)->where('category', 'hero')->delete();
            if ($deleted) {
                return back()->with('success', 'Foto Hero berhasil dihapus dari database.');
            }
        }

        $filename = basename((string) $request->input('filename'));
        if ($filename) {
            $deletedDb = LandingMedia::where('filename', $filename)->where('category', 'hero')->delete();
            $filePath = public_path("uploads/landing/hero/{$filename}");
            $deletedFile = false;
            if (file_exists($filePath)) {
                @unlink($filePath);
                $deletedFile = true;
            }
            if ($deletedDb || $deletedFile) {
                return back()->with('success', 'Foto Hero berhasil dihapus.');
            }
        }

        return back()->with('error', 'Foto tidak ditemukan.');
    }

    /**
     * Tampilkan Halaman Kelola Foto Fasilitas & Galeri Landing Page.
     */
    public function showGaleri()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $possibleExts = ['jpg', 'jpeg', 'png', 'webp'];

        $galeri = [
            'kelas' => null,
            'toilet' => null,
            'mushala' => null,
            'gedung' => null,
        ];

        // Migrasi otomatis file fasilitas & galeri lama ke database jika ada
        foreach (['kelas', 'toilet', 'mushala', 'gedung'] as $key) {
            $category = "fasilitas_{$key}";
            foreach ($possibleExts as $ext) {
                $path = public_path("uploads/landing/fasilitas_{$key}.{$ext}");
                if (file_exists($path)) {
                    $mime = @mime_content_type($path) ?: "image/{$ext}";
                    LandingMedia::where('category', $category)->delete();
                    LandingMedia::storeRawBinary(file_get_contents($path), $category, "fasilitas_{$key}.{$ext}", $mime);
                    @unlink($path);
                    break;
                }
            }

            $dbMedia = LandingMedia::where('category', $category)->orderByDesc('id')->first();
            if ($dbMedia) {
                $galeri[$key] = $dbMedia->getPublicUrl();
            }
        }

        $galleryDir = public_path('uploads/landing/galeri');
        if (is_dir($galleryDir)) {
            $extraFiles = glob($galleryDir . '/*.{jpg,jpeg,png,webp,JPG,JPEG,PNG,WEBP}', GLOB_BRACE) ?: [];
            foreach ($extraFiles as $file) {
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                $mime = @mime_content_type($file) ?: "image/{$ext}";
                LandingMedia::storeRawBinary(file_get_contents($file), 'galeri', basename($file), $mime);
                @unlink($file);
            }
        }

        $galleryExtras = [];
        $dbExtras = LandingMedia::where('category', 'galeri')->orderByDesc('id')->get();
        foreach ($dbExtras as $media) {
            $galleryExtras[] = [
                'id' => $media->id,
                'filename' => $media->filename,
                'url' => $media->getPublicUrl(),
                'mtime' => $media->updated_at ? $media->updated_at->timestamp : time(),
                'size' => round(($media->size_bytes ?: 0) / 1024, 1) . ' KB',
            ];
        }

        return view('admin.galeri', compact('galeri', 'galleryExtras'));
    }

    /**
     * Update Foto Fasilitas Landing Page (Simpan ke Database).
     */
    public function updateGaleriFoto(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'key' => ['required', 'in:kelas,toilet,mushala,gedung'],
            'image' => ['required', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
        ], [
            'image.required' => 'File foto wajib dipilih.',
            'image.image' => 'File harus berupa gambar/foto.',
            'image.mimes' => 'Format gambar harus jpeg, png, jpg, atau webp.',
            'image.max' => 'Ukuran gambar maksimal adalah 5MB.',
        ]);

        $key = $request->key;
        $category = "fasilitas_{$key}";

        // Hapus file lama di disk maupun database
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
            $existing = public_path("uploads/landing/fasilitas_{$key}.{$ext}");
            if (file_exists($existing)) {
                @unlink($existing);
            }
        }
        LandingMedia::where('category', $category)->delete();

        $file = $request->file('image');
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
        LandingMedia::storeUploadedFile($file, $category, "fasilitas_{$key}.{$ext}");

        $labelMap = [
            'kelas' => 'Ruang Kelas',
            'toilet' => 'Toilet',
            'mushala' => 'Mushala',
            'gedung' => 'Gedung / Rumah Bimbel'
        ];
        $label = $labelMap[$key] ?? $key;

        return back()->with('success', 'Foto Fasilitas (' . $label . ') berhasil disimpan ke database! Gambar kini tampil di Halaman Depan.');
    }

    /**
     * Tambah foto galeri ekstra untuk tombol "Lihat Semua" (Simpan ke Database).
     */
    public function storeGaleriTambahan(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'gallery_images' => ['required'],
            'gallery_images.*' => ['image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
        ], [
            'gallery_images.required' => 'Minimal satu foto harus dipilih.',
            'gallery_images.*.image' => 'File harus berupa gambar/foto.',
            'gallery_images.*.mimes' => 'Format gambar harus jpeg, png, jpg, atau webp.',
            'gallery_images.*.max' => 'Ukuran gambar maksimal adalah 5MB per file.',
        ]);

        $files = $request->file('gallery_images');
        if (!is_array($files)) {
            $files = [$files];
        }

        $count = 0;
        foreach ($files as $file) {
            if ($file && $file->isValid()) {
                $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
                $fileName = 'galeri_' . time() . '_' . rand(1000, 9999) . '.' . $ext;
                LandingMedia::storeUploadedFile($file, 'galeri', $fileName);
                $count++;
            }
        }

        return back()->with('success', "{$count} foto galeri tambahan berhasil disimpan ke database!");
    }

    /**
     * Hapus / Reset Foto Fasilitas Landing Page dari Database.
     */
    public function deleteGaleriFoto(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $key = $request->input('key');
        $deleted = false;

        if (in_array($key, ['kelas', 'toilet', 'mushala', 'gedung'])) {
            if (LandingMedia::where('category', "fasilitas_{$key}")->delete() > 0) {
                $deleted = true;
            }
            foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
                $existing = public_path("uploads/landing/fasilitas_{$key}.{$ext}");
                if (file_exists($existing)) {
                    @unlink($existing);
                    $deleted = true;
                }
            }

            if ($deleted) {
                return back()->with('success', 'Foto fasilitas berhasil direset ke tampilan default.');
            }

            return back()->with('error', 'Foto fasilitas default tidak ditemukan.');
        }

        if ($key === 'galeri_extra') {
            $filename = basename((string) $request->input('filename'));
            $deletedDb = $filename ? LandingMedia::where('category', 'galeri')->where('filename', $filename)->delete() : 0;
            $filePath = public_path("uploads/landing/galeri/{$filename}");
            $deletedFile = false;

            if ($filename && file_exists($filePath)) {
                @unlink($filePath);
                $deletedFile = true;
            }

            if ($deletedDb || $deletedFile) {
                return back()->with('success', 'Foto galeri tambahan berhasil dihapus.');
            }

            return back()->with('error', 'Foto galeri tambahan tidak ditemukan.');
        }

        return back()->with('error', 'Permintaan hapus tidak valid.');
    }

    /**
     * Bank Soal — Alur 5 Langkah: Jenjang → Kelas → Semester/TKA → Mapel → Soal.
     */
    public function bankSoal(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $jenjang = strtoupper($request->input('jenjang', ''));
        $kelas   = $request->input('kelas', '');
        $sub     = $request->input('sub_kategori', '');
        $mapel   = $request->input('mapel', '');

        // Step 2: Kelas tersedia berdasarkan jenjang
        $availableClasses = $jenjang ? KategoriSoal::availableClasses($jenjang) : [];

        // Step 3: Semester / TKA tersedia berdasarkan jenjang + kelas
        $availableSubs = ($jenjang && $kelas)
            ? KategoriSoal::availableSubKategori($jenjang, $kelas)
            : [];

        if ($sub && !in_array($sub, $availableSubs)) {
            $sub = '';
        }

        // Step 4: Daftar Mata Pelajaran tersedia setelah Semester / TKA dipilih
        $mapelList = collect();
        if ($sub) {
            $mapelQuery = Mapel::where('nama_mapel', 'not like', '%Wajib + Lanjut%');
            if ($sub === 'TKA') {
                $mapelQuery->where('nama_mapel', 'like', '%TKA%');
            } else {
                $mapelQuery->where('nama_mapel', 'not like', '%TKA%');
            }
            $mapelList = $mapelQuery->orderBy('nama_mapel')
                ->pluck('nama_mapel')
                ->unique()
                ->values();
        }

        $selectedCategory = null;
        $kategoriList = collect();
        $kategoriId = $request->input('kategori_id', '');

        // Step 5: Jika kombinasi Jenjang + Kelas + Semester/TKA + Mapel lengkap,
        //         ambil daftar KategoriSoal (judul/deskripsi) yang sudah diupload guru.
        if ($jenjang && $kelas && $sub && $mapel) {
            $kategoriList = KategoriSoal::where('jenjang', $jenjang)
                ->where('kelas', $kelas)
                ->where('sub_kategori', $sub)
                ->where('nama_kategori', $mapel)
                ->withCount('bankSoals')
                ->orderBy('created_at', 'desc')
                ->get();
        }

        // Step 6: Jika admin memilih salah satu kategori, load soal-soalnya
        if ($kategoriId) {
            $selectedCategory = KategoriSoal::find($kategoriId);
            if ($selectedCategory) {
                $selectedCategory->load('bankSoals');
            }
        }

        return view('admin.listBanksoal', compact(
            'jenjang', 'kelas', 'sub', 'mapel',
            'availableClasses', 'availableSubs', 'mapelList',
            'kategoriList', 'selectedCategory', 'kategoriId'
        ));
    }

    /**
     * Halaman Terpisah Kelola Soal & Modul untuk Paket Soal tertentu (Admin).
     */
    public function kelolaBankSoalAdmin(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $selectedCategory = KategoriSoal::with('bankSoals')->findOrFail($id);

        $jenjang = $selectedCategory->jenjang;
        $kelas   = $selectedCategory->kelas;
        $sub     = $selectedCategory->sub_kategori;
        $mapel   = $selectedCategory->nama_kategori;
        $kategoriId = $selectedCategory->id;

        $prefixRoute = 'admin.bank-soal';

        return view('guru.kelolaBankSoal', compact(
            'selectedCategory', 'jenjang', 'kelas', 'sub', 'mapel', 'kategoriId', 'prefixRoute'
        ));
    }

    /**
     * Hapus Kategori Soal (beserta semua soal di dalamnya) untuk kombinasi tertentu.
     */
    public function deleteKategoriSoalAdmin($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $kategori = KategoriSoal::findOrFail($id);
        $mapel = $kategori->nama_kategori;
        $jenjang = $kategori->jenjang;
        $kelas = $kategori->kelas;
        $sub_kategori = $kategori->sub_kategori;
        $kategori->delete();

        return redirect()->route('admin.bank-soal.index', [
            'mapel' => $mapel,
            'jenjang' => $jenjang,
            'kelas' => $kelas,
            'sub_kategori' => $sub_kategori,
        ])->with('success', 'Semua soal ' . $mapel . ' untuk kombinasi ini berhasil dihapus!');
    }

    /**
     * Simpan Soal Baru ke Kategori (Admin).
     */
    public function storeSoalAdmin(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $validated = $request->validate([
            'kategori_soal_id' => 'required|exists:kategori_soals,id',
            'nomor' => 'required|integer|min:1',
            'soal' => 'required|string',
            'opsi_a' => 'required|string',
            'opsi_b' => 'required|string',
            'opsi_c' => 'required|string',
            'opsi_d' => 'required|string',
            'kunci_jawaban' => 'required|in:A,B,C,D',
            'gambar' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg,webp|max:5120',
        ]);

        if ($request->hasFile('gambar')) {
            $media = LandingMedia::storeUploadedFile($request->file('gambar'), 'bank_soal');
            $validated['gambar'] = $media->getRelativePath();
        }

        $soal = BankSoal::create($validated);
        $kategori = $soal->kategori;

        return redirect()->route('admin.bank-soal.index', [
            'mapel' => $kategori->nama_kategori,
            'jenjang' => $kategori->jenjang,
            'kelas' => $kategori->kelas,
            'sub_kategori' => $kategori->sub_kategori,
            'kategori_id' => $kategori->id,
        ])->with('success', 'Soal No. ' . $soal->nomor . ' berhasil disimpan!');
    }

    /**
     * Update Data Soal (Admin).
     */
    public function updateSoalAdmin(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $soal = BankSoal::findOrFail($id);

        $validated = $request->validate([
            'nomor' => 'required|integer|min:1',
            'soal' => 'required|string',
            'opsi_a' => 'required|string',
            'opsi_b' => 'required|string',
            'opsi_c' => 'required|string',
            'opsi_d' => 'required|string',
            'kunci_jawaban' => 'required|in:A,B,C,D',
            'gambar' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg,webp|max:5120',
        ]);

        if ($request->input('remove_gambar') == '1') {
            LandingMedia::deleteByPath($soal->gambar);
            $validated['gambar'] = null;
        } elseif ($request->hasFile('gambar')) {
            LandingMedia::deleteByPath($soal->gambar);
            $media = LandingMedia::storeUploadedFile($request->file('gambar'), 'bank_soal');
            $validated['gambar'] = $media->getRelativePath();
        }

        $soal->update($validated);
        $kategori = $soal->kategori;

        return redirect()->route('admin.bank-soal.index', [
            'mapel' => $kategori->nama_kategori,
            'jenjang' => $kategori->jenjang,
            'kelas' => $kategori->kelas,
            'sub_kategori' => $kategori->sub_kategori,
            'kategori_id' => $kategori->id,
        ])->with('success', 'Soal No. ' . $soal->nomor . ' berhasil diperbarui!');
    }

    /**
     * Hapus Soal (Admin).
     */
    public function deleteSoalAdmin($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $soal = BankSoal::findOrFail($id);
        $kategori = $soal->kategori;
        $nomor = $soal->nomor;

        LandingMedia::deleteByPath($soal->gambar);

        $soal->delete();

        return redirect()->route('admin.bank-soal.index', [
            'mapel' => $kategori->nama_kategori,
            'jenjang' => $kategori->jenjang,
            'kelas' => $kategori->kelas,
            'sub_kategori' => $kategori->sub_kategori,
            'kategori_id' => $kategori->id,
        ])->with('success', 'Soal No. ' . $nomor . ' berhasil dihapus!');
    }

    /**
     * Simpan Kategori Soal Baru (Admin).
     */
    public function storeKategoriSoalAdmin(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $allowedSub = KategoriSoal::availableSubKategori(
            $request->input('jenjang'), $request->input('kelas')
        );

        $validated = $request->validate([
            'jenjang'       => 'required|in:SD,SMP,SMA',
            'kelas'         => 'required|string',
            'sub_kategori'  => ['required', 'string', Rule::in($allowedSub)],
            'nama_kategori' => 'required|string|max:255',
            'deskripsi'     => 'required|string|max:255',
        ]);

        $kategori = KategoriSoal::create($validated);

        return redirect()->route('admin.bank-soal.kelola', $kategori->id)
            ->with('success', 'Paket soal "' . ($kategori->deskripsi ?: $kategori->nama_kategori) . '" berhasil dibuat! Silakan buat soal manual atau upload dokumen PDF/Word.');
    }

    /**
     * Update Kategori Soal (Admin).
     */
    public function updateKategoriSoalAdmin(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $kategori = KategoriSoal::findOrFail($id);

        $validated = $request->validate([
            'nama_kategori' => 'required|string|max:255',
            'sub_kategori'  => 'required|string|max:100',
            'deskripsi'     => 'required|string|max:255',
        ]);

        $kategori->update($validated);

        return redirect()->route('admin.bank-soal.index', [
            'jenjang'      => $kategori->jenjang,
            'kelas'        => $kategori->kelas,
            'sub_kategori' => $kategori->sub_kategori,
            'mapel'        => $kategori->nama_kategori,
            'kategori_id'  => $kategori->id,
        ])->with('success', 'Kategori Soal berhasil diperbarui!');
    }

    /**
     * Preview Import Soal dari Excel/CSV (Admin).
     */
    public function previewImportSoalAdmin(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $request->validate([
            'kategori_soal_id' => 'required|exists:kategori_soals,id',
            'file_excel'        => 'required|file|mimes:pdf,doc,docx,xlsx,xls,csv,txt|max:10240',
            'soal_images.*'     => 'nullable|file|mimes:jpeg,png,jpg,gif,svg,webp|max:5120',
        ], [
            'file_excel.required' => 'File dokumen wajib diunggah.',
            'file_excel.mimes'    => 'Format file harus berupa PDF (.pdf), Word (.doc, .docx), Excel (.xlsx, .xls), atau CSV.',
            'file_excel.max'      => 'Ukuran file maksimal 10MB.',
        ]);

        $kategoriId = $request->input('kategori_soal_id');
        $kategori   = KategoriSoal::findOrFail($kategoriId);

        $file      = $request->file('file_excel');
        $filePath  = $file->getRealPath();
        $extension = strtolower($file->getClientOriginalExtension());
        $origName  = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);

        if (in_array($extension, ['pdf', 'doc', 'docx'])) {
            $destDir = public_path('uploads/bank_soal_docs');
            if (!file_exists($destDir)) {
                mkdir($destDir, 0777, true);
            }
            $safeName = preg_replace('/[^A-Za-z0-9_\-]/', '_', $origName);
            $fileName = "doc_{$kategoriId}_" . time() . "_{$safeName}.{$extension}";
            $file->move($destDir, $fileName);

            return redirect()->route('admin.bank-soal.index', [
                'jenjang'      => $kategori->jenjang,
                'kelas'        => $kategori->kelas,
                'sub_kategori' => $kategori->sub_kategori,
                'mapel'        => $kategori->nama_kategori,
                'kategori_id'  => $kategori->id,
            ])->with('success', 'File dokumen ' . strtoupper($extension) . ' ("' . $file->getClientOriginalName() . '") berhasil diunggah & tersimpan untuk kategori ini!');
        }

        // Simpan file gambar pendukung yang diunggah secara batch ke database (bila ada)
        $uploadedImagesMap = [];
        if ($request->hasFile('soal_images')) {
            foreach ($request->file('soal_images') as $imgFile) {
                $clientName = $imgFile->getClientOriginalName();
                $media = LandingMedia::storeUploadedFile($imgFile, 'bank_soal');
                $uploadedImagesMap[strtolower($clientName)] = $media->getRelativePath();
            }
        }

        $rows = [];
        $embeddedDrawingsMap = [];

        try {
            if (in_array($extension, ['csv', 'txt'])) {
                if (($handle = fopen($filePath, 'r')) !== false) {
                    while (($data = fgetcsv($handle, 2000, ',')) !== false) {
                        if (count($data) === 1 && str_contains($data[0], ';')) {
                            $data = explode(';', $data[0]);
                        }
                        $rows[] = $data;
                    }
                    fclose($handle);
                }
            } else {
                $spreadsheet = IOFactory::load($filePath);
                $worksheet   = $spreadsheet->getActiveSheet();
                $rows        = $worksheet->toArray();

                foreach ($worksheet->getDrawingCollection() as $drawing) {
                    $coord = $drawing->getCoordinates();
                    if (preg_match('/(\d+)/', $coord, $m)) {
                        $rowNum = (int)$m[1];
                        $mediaPath = null;

                        if ($drawing instanceof \PhpOffice\PhpSpreadsheet\Worksheet\Drawing) {
                            $path = $drawing->getPath();
                            if (file_exists($path)) {
                                $ext = pathinfo($path, PATHINFO_EXTENSION) ?: 'png';
                                $savedName = 'embed_' . time() . '_' . uniqid() . '.' . $ext;
                                $mime = @mime_content_type($path) ?: "image/{$ext}";
                                $media = LandingMedia::storeRawBinary(file_get_contents($path), 'bank_soal', $savedName, $mime);
                                $mediaPath = $media->getRelativePath();
                            }
                        } elseif ($drawing instanceof \PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing) {
                            ob_start();
                            call_user_func($drawing->getRenderingFunction(), $drawing->getImageResource());
                            $imageString = ob_get_contents();
                            ob_end_clean();
                            $ext = 'png';
                            $mime = 'image/png';
                            if ($drawing->getMimeType() == \PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing::MIMETYPE_JPEG) {
                                $ext = 'jpg';
                                $mime = 'image/jpeg';
                            }
                            $savedName = 'embed_' . time() . '_' . uniqid() . '.' . $ext;
                            $media = LandingMedia::storeRawBinary($imageString, 'bank_soal', $savedName, $mime);
                            $mediaPath = $media->getRelativePath();
                        }

                        if ($mediaPath) {
                            $embeddedDrawingsMap[$rowNum] = $mediaPath;
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Gagal membaca file Excel: ' . $e->getMessage());
        }

        if (empty($rows)) {
            return redirect()->back()->with('error', 'File Excel kosong atau tidak dapat dibaca.');
        }

        $maxNo = (int) ($kategori->bankSoals()->max('nomor') ?? 0);
        $previewData = [];

        foreach ($rows as $index => $row) {
            $col0 = trim((string)($row[0] ?? ''));
            $col1 = trim((string)($row[1] ?? ''));

            if ($index === 0 && (!is_numeric($col0) || strtolower($col1) === 'soal' || strtolower($col0) === 'no')) {
                continue;
            }

            $no        = $col0;
            $soalText  = $col1;
            $opsiA     = trim((string)($row[2] ?? ''));
            $opsiB     = trim((string)($row[3] ?? ''));
            $opsiC     = trim((string)($row[4] ?? ''));
            $opsiD     = trim((string)($row[5] ?? ''));
            $kunciRaw  = strtoupper(trim((string)($row[6] ?? 'A')));
            $gambarVal = trim((string)($row[7] ?? ''));

            if (empty($soalText) || empty($opsiA) || empty($opsiB)) {
                continue;
            }

            $nomorSoal = is_numeric($no) && (int)$no > 0 ? (int)$no : ($maxNo + count($previewData) + 1);
            $kunci     = in_array($kunciRaw, ['A', 'B', 'C', 'D']) ? $kunciRaw : 'A';
            $excelRowNumber = $index + 1;

            // Resolve gambar path (Prioritaskan gambar yang ter-embed langsung di Excel sel baris ini)
            $finalGambar = null;
            if (isset($embeddedDrawingsMap[$excelRowNumber])) {
                $finalGambar = $embeddedDrawingsMap[$excelRowNumber];
            } elseif (!empty($gambarVal)) {
                $lowerVal = strtolower($gambarVal);
                if (isset($uploadedImagesMap[$lowerVal])) {
                    $finalGambar = $uploadedImagesMap[$lowerVal];
                } elseif (str_starts_with($gambarVal, 'http://') || str_starts_with($gambarVal, 'https://') || str_starts_with($gambarVal, 'uploads/')) {
                    $finalGambar = $gambarVal;
                } else {
                    $finalGambar = 'uploads/soal_images/' . $gambarVal;
                }
            }

            $previewData[] = [
                'nomor'         => $nomorSoal,
                'soal'          => $soalText,
                'opsi_a'        => $opsiA,
                'opsi_b'        => $opsiB,
                'opsi_c'        => $opsiC,
                'opsi_d'        => $opsiD,
                'kunci_jawaban' => $kunci,
                'gambar'        => $finalGambar,
            ];
        }

        if (empty($previewData)) {
            return redirect()->back()->with('error', 'Tidak ditemukan data soal yang valid dalam file Excel tersebut.');
        }

        session([
            'import_preview_soals' => $previewData,
            'import_kategori_id'   => $kategoriId,
        ]);

        return redirect()->route('admin.bank-soal.index', [
            'jenjang'      => $kategori->jenjang,
            'kelas'        => $kategori->kelas,
            'sub_kategori' => $kategori->sub_kategori,
            'mapel'        => $kategori->nama_kategori,
            'kategori_id'  => $kategori->id,
        ])->with('success', 'Pratinjau ' . count($previewData) . ' soal dari Excel berhasil dimuat. Silakan periksa dan klik "Konfirmasi & Simpan ke Database".');
    }

    /**
     * Konfirmasi dan simpan soal dari session pratinjau ke Database (Admin).
     */
    public function confirmImportSoalAdmin(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $previewData = session('import_preview_soals', []);
        $kategoriId  = session('import_kategori_id');

        if (empty($previewData) || !$kategoriId) {
            return redirect()->back()->with('error', 'Data pratinjau tidak ditemukan atau sudah kedaluwarsa.');
        }

        $kategori = KategoriSoal::findOrFail($kategoriId);
        $savedCount = 0;

        foreach ($previewData as $item) {
            BankSoal::updateOrCreate([
                'kategori_soal_id' => $kategoriId,
                'nomor'            => $item['nomor'],
            ], [
                'soal'          => $item['soal'],
                'opsi_a'        => $item['opsi_a'],
                'opsi_b'        => $item['opsi_b'],
                'opsi_c'        => $item['opsi_c'],
                'opsi_d'        => $item['opsi_d'],
                'kunci_jawaban' => $item['kunci_jawaban'],
                'gambar'        => $item['gambar'] ?? null,
            ]);
            $savedCount++;
        }

        session()->forget(['import_preview_soals', 'import_kategori_id']);

        return redirect()->route('admin.bank-soal.index', [
            'jenjang'      => $kategori->jenjang,
            'kelas'        => $kategori->kelas,
            'sub_kategori' => $kategori->sub_kategori,
            'mapel'        => $kategori->nama_kategori,
            'kategori_id'  => $kategori->id,
        ])->with('success', 'Berhasil menyimpan ' . $savedCount . ' soal dari file Excel ke database!');
    }

    /**
     * Batalkan pratinjau impor soal (Admin).
     */
    public function cancelImportSoalAdmin(Request $request)
    {
        session()->forget(['import_preview_soals', 'import_kategori_id']);
        return redirect()->back()->with('success', 'Pratinjau impor soal berhasil dibatalkan.');
    }

    /**
     * Download Template File Excel / CSV untuk Import Soal (Admin).
     */
    public function downloadTemplateSoalAdmin()
    {
        $headers = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="template_import_soal.csv"',
        ];

        $callback = function () {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($file, ['no', 'soal', 'jawaban_a', 'jawaban_b', 'jawaban_c', 'jawaban_d', 'kunci_jawaban']);
            fputcsv($file, ['1', 'Berapakah hasil dari 15 + 25?', '30', '35', '40', '45', 'C']);
            fputcsv($file, ['2', 'Apa nama ibu kota negara Indonesia?', 'Jakarta', 'Bandung', 'Surabaya', 'Medan', 'A']);
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    private function syncRiwayatStatus(int $siswaId, string $newStatus, ?int $riwayatId = null): void
    {
        $query = RiwayatPembayaran::where('siswa_id', $siswaId)
            ->where('status', 'under_review');

        if ($riwayatId) {
            $query->where('id', $riwayatId); // spesifik, bukan asal broad
        }

        $query->update([
            'status' => $newStatus,
            'approved_at' => $newStatus === 'approved' ? now() : null,
        ]);
    }

    public function showYoutubeLink()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $youtubeLinks = YoutubeLink::orderBy('urutan', 'asc')->orderBy('id', 'desc')->get();
        return view('admin.link', compact('youtubeLinks'));
    }

    public function storeYoutubeLink(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $request->validate([
            'judul' => 'required|string|max:255',
            'youtube_url' => 'required|string',
            'kategori' => 'nullable|string|max:100',
            'deskripsi' => 'nullable|string',
            'urutan' => 'nullable|integer',
        ]);

        $youtubeId = YoutubeLink::parseYoutubeId($request->youtube_url);

        YoutubeLink::create([
            'judul' => $request->judul,
            'youtube_url' => $request->youtube_url,
            'youtube_id' => $youtubeId,
            'kategori' => $request->kategori ?? 'Tutorial',
            'deskripsi' => $request->deskripsi,
            'urutan' => $request->urutan ?? 0,
        ]);

        return redirect()->back()->with('success', 'Link YouTube tutorial berhasil ditambahkan!');
    }

    public function updateYoutubeLink(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $link = YoutubeLink::findOrFail($id);

        $request->validate([
            'judul' => 'required|string|max:255',
            'youtube_url' => 'required|string',
            'kategori' => 'nullable|string|max:100',
            'deskripsi' => 'nullable|string',
            'urutan' => 'nullable|integer',
        ]);

        $youtubeId = YoutubeLink::parseYoutubeId($request->youtube_url);

        $link->update([
            'judul' => $request->judul,
            'youtube_url' => $request->youtube_url,
            'youtube_id' => $youtubeId,
            'kategori' => $request->kategori ?? 'Tutorial',
            'deskripsi' => $request->deskripsi,
            'urutan' => $request->urutan ?? 0,
        ]);

        return redirect()->back()->with('success', 'Link YouTube tutorial berhasil diperbarui!');
    }

    public function deleteYoutubeLink($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $link = YoutubeLink::findOrFail($id);
        $link->delete();

        return redirect()->back()->with('success', 'Link YouTube tutorial berhasil dihapus!');
    }

    /**
     * Halaman Input / Kelola Foto Guru & Banner Landing (Admin).
     */
    public function showInputFotoGuru()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $gurus = Guru::with('user')->get();

        // Migrasi otomatis banner lama dari disk ke database jika ada
        $rawBanner = glob(public_path('uploads/landing/guru_banner*.*')) ?: [];
        foreach ($rawBanner as $file) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $mime = @mime_content_type($file) ?: "image/{$ext}";
            LandingMedia::storeRawBinary(file_get_contents($file), 'guru_banner', basename($file), $mime);
            @unlink($file);
        }

        $bannerFiles = [];
        $dbBanners = LandingMedia::where('category', 'guru_banner')->orderByDesc('id')->get();
        foreach ($dbBanners as $banner) {
            $bannerFiles[] = [
                'id'       => $banner->id,
                'filename' => $banner->filename,
                'url'      => $banner->getPublicUrl(),
            ];
        }

        return view('admin.inputfotoGuru', compact('gurus', 'bannerFiles'));
    }

    /**
     * Upload Foto Banner Guru & Sertifikat Landing Page (Simpan ke Database).
     */
    public function storeBannerGuruFoto(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $request->validate([
            'foto_banner' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
        ], [
            'foto_banner.required' => 'File foto banner wajib dipilih.',
            'foto_banner.image'    => 'File harus berupa gambar.',
            'foto_banner.mimes'    => 'Format gambar harus JPG, JPEG, PNG, atau WEBP.',
            'foto_banner.max'      => 'Ukuran foto maksimal 5MB.',
        ]);

        $file = $request->file('foto_banner');
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
        $filename = 'guru_banner_' . time() . '.' . $ext;
        LandingMedia::storeUploadedFile($file, 'guru_banner', $filename);

        return redirect()->back()->with('success', 'Foto Banner Tim Pengajar & Sertifikat berhasil disimpan ke database!');
    }

    /**
     * Hapus Foto Banner Guru Landing Page dari Database (Admin).
     */
    public function deleteBannerGuruFoto(Request $request = null)
    {
        $request = $request ?: request();

        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $filename = basename((string) $request->input('filename'));
        $deletedDb = $filename ? LandingMedia::where('category', 'guru_banner')->where('filename', $filename)->delete() : 0;
        $filePath = public_path('uploads/landing/' . $filename);
        $deletedFile = false;

        if ($filename && file_exists($filePath) && is_file($filePath)) {
            @unlink($filePath);
            $deletedFile = true;
        }

        if ($deletedDb || $deletedFile) {
            return redirect()->back()->with('success', 'Foto banner berhasil dihapus!');
        }

        return redirect()->back()->with('error', 'File foto banner tidak ditemukan.');
    }

    /**
     * Upload Foto Profil Guru Spesifik (Simpan ke Database).
     */
    public function storeProfilGuruFoto(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $guru = Guru::findOrFail($id);

        $request->validate([
            'foto_guru' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
        ], [
            'foto_guru.required' => 'File foto profil guru wajib dipilih.',
            'foto_guru.image'    => 'File harus berupa gambar.',
            'foto_guru.mimes'    => 'Format gambar harus JPG, JPEG, PNG, atau WEBP.',
            'foto_guru.max'      => 'Ukuran foto maksimal 5MB.',
        ]);

        // Hapus foto lama jika ada
        LandingMedia::deleteByPath($guru->foto);
        if (!empty($guru->foto) && !str_contains($guru->foto, '/') && file_exists(public_path('uploads/guru/' . $guru->foto))) {
            @unlink(public_path('uploads/guru/' . $guru->foto));
        }

        $file = $request->file('foto_guru');
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
        $filename = 'guru_' . $guru->id . '_' . time() . '.' . $ext;
        $media = LandingMedia::storeUploadedFile($file, 'guru_profil', $filename);

        $guru->foto = $media->getRelativePath();
        $guru->save();

        return redirect()->back()->with('success', 'Foto profil untuk ' . ($guru->user ? $guru->user->name : 'Guru') . ' berhasil disimpan ke database!');
    }

    /**
     * AJAX: Ambil daftar Semester/TKA berdasarkan Jenjang & Kelas (tanpa reload halaman).
     */
    public function ajaxSubKategoriSoal(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return response()->json(['error' => 'Akses ditolak.'], 403);
        }

        $jenjang = strtoupper($request->input('jenjang', ''));
        $kelas   = $request->input('kelas', '');

        $subs = ($jenjang && $kelas)
            ? KategoriSoal::availableSubKategori($jenjang, $kelas)
            : [];

        return response()->json(['subs' => array_values($subs)]);
    }

    /**
     * AJAX: Ambil daftar Mata Pelajaran berdasarkan Semester/TKA (tanpa reload halaman).
     */
    public function ajaxMapelSoal(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return response()->json(['error' => 'Akses ditolak.'], 403);
        }

        $sub = $request->input('sub_kategori', '');
        $mapelList = collect();

        if ($sub) {
            $mapelQuery = Mapel::where('nama_mapel', 'not like', '%Wajib + Lanjut%');
            if ($sub === 'TKA') {
                $mapelQuery->where('nama_mapel', 'like', '%TKA%');
            } else {
                $mapelQuery->where('nama_mapel', 'not like', '%TKA%');
            }
            $mapelList = $mapelQuery->orderBy('nama_mapel')->pluck('nama_mapel')->unique()->values();
        }

        return response()->json(['mapel' => $mapelList]);
    }

    /**
     * Tampilkan Halaman Penugasan Ujian Siswa oleh Admin.
     */
    public function showUjianAdmin(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $user = Auth::user();

        // Fetch ALL active students
        $assignedStudents = \App\Models\Siswa::with('paket')->where('status', 'active')->orderBy('name', 'asc')->get();

        // Selected student ID or first student
        $selectedSiswaId = $request->input('siswa_id');
        $selectedSiswa = $assignedStudents->firstWhere('id', $selectedSiswaId) ?: $assignedStudents->first();

        // All available KategoriSoal (Question Packages) with question count
        $categoriesQuery = \App\Models\KategoriSoal::withCount('bankSoals');

        if ($request->filled('jenjang')) {
            $categoriesQuery->where('jenjang', strtoupper($request->jenjang));
        }
        if ($request->filled('mapel')) {
            $categoriesQuery->where('nama_kategori', $request->mapel);
        }

        $allCategories = $categoriesQuery->orderBy('created_at', 'desc')->get();

        // Existing assigned exams for the selected student
        $assignedExams = [];
        $hasilUjians = collect();

        if ($selectedSiswa) {
            $biodata = $selectedSiswa->biodata ?? [];
            $assignedExams = $biodata['assigned_ujian'] ?? [];

            $hasilUjians = \App\Models\HasilUjian::where('siswa_id', $selectedSiswa->id)
                ->with('kategori')
                ->orderBy('created_at', 'desc')
                ->get();
        }

        $prefixRoute = 'admin';

        return view('admin.ujian', compact(
            'user',
            'assignedStudents',
            'selectedSiswa',
            'allCategories',
            'assignedExams',
            'hasilUjians',
            'prefixRoute'
        ));
    }

    /**
     * Tugaskan Paket Soal Ujian ke Siswa (Admin).
     */
    public function assignUjianAdmin(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $user = Auth::user();

        $request->validate([
            'siswa_id' => 'required|exists:siswa,id',
            'kategori_soal_id' => 'required|exists:kategori_soals,id',
            'catatan' => 'nullable|string|max:255',
            'tgl_deadline' => 'nullable|date',
        ]);

        $siswa = \App\Models\Siswa::findOrFail($request->siswa_id);
        $kategori = \App\Models\KategoriSoal::findOrFail($request->kategori_soal_id);

        $biodata = $siswa->biodata ?? [];
        $assignedExams = $biodata['assigned_ujian'] ?? [];

        $alreadyAssigned = false;
        foreach ($assignedExams as $item) {
            if (isset($item['kategori_soal_id']) && $item['kategori_soal_id'] == $kategori->id) {
                $alreadyAssigned = true;
                break;
            }
        }

        if ($alreadyAssigned) {
            return redirect()->route('admin.ujian.index', ['siswa_id' => $siswa->id])
                ->with('error', 'Paket soal "' . ($kategori->deskripsi ?: $kategori->nama_kategori) . '" sudah ditugaskan kepada siswa ' . $siswa->name . '.');
        }

        $newAssignment = [
            'id' => uniqid('ex_'),
            'kategori_soal_id' => $kategori->id,
            'nama_kategori' => $kategori->nama_kategori,
            'deskripsi' => $kategori->deskripsi,
            'jenjang' => $kategori->jenjang,
            'sub_kategori' => $kategori->sub_kategori,
            'guru_id' => $user->id,
            'guru_name' => 'Admin (' . $user->name . ')',
            'tanggal_ditugaskan' => date('Y-m-d H:i'),
            'tgl_deadline' => $request->tgl_deadline,
            'catatan' => $request->catatan ?: 'Silakan dikerjakan dengan jujur & cermat.',
        ];

        $assignedExams[] = $newAssignment;
        $biodata['assigned_ujian'] = array_values($assignedExams);

        $siswa->biodata = $biodata;
        $siswa->save();

        return redirect()->route('admin.ujian.index', ['siswa_id' => $siswa->id])
            ->with('success', 'Berhasil menugaskan paket soal "' . ($kategori->deskripsi ?: $kategori->nama_kategori) . '" kepada ' . $siswa->name . '!');
    }

    /**
     * Batalkan / Hapus Penugasan Ujian Siswa (Admin).
     */
    public function unassignUjianAdmin(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak.');
        }

        $request->validate([
            'siswa_id' => 'required|exists:siswa,id',
            'assignment_id' => 'required|string',
        ]);

        $siswa = \App\Models\Siswa::findOrFail($request->siswa_id);
        $biodata = $siswa->biodata ?? [];
        $assignedExams = $biodata['assigned_ujian'] ?? [];

        $filteredExams = array_filter($assignedExams, function ($item) use ($request) {
            return isset($item['id']) && $item['id'] !== $request->assignment_id;
        });

        $biodata['assigned_ujian'] = array_values($filteredExams);
        $siswa->biodata = $biodata;
        $siswa->save();

        return redirect()->route('admin.ujian.index', ['siswa_id' => $siswa->id])
            ->with('success', 'Penugasan ujian telah dibatalkan!');
    }

    /**
     * Tambah Catatan Bon / Biaya Extra Siswa (Admin).
     */
    public function addCatatanBon(Request $request, $id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $request->validate([
            'nama_barang' => 'required|string|max:255',
            'harga'       => 'required|numeric|min:0',
            'bulan'       => 'required|integer|between:1,12',
            'tahun'       => 'required|integer|between:2020,2050',
        ], [
            'nama_barang.required' => 'Nama barang / catatan bon wajib diisi.',
            'harga.required'       => 'Nominal harga wajib diisi.',
            'bulan.required'       => 'Bulan wajib dipilih.',
            'tahun.required'       => 'Tahun wajib dipilih.',
        ]);

        $siswa = \App\Models\Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];
        $catatanBon = $biodata['catatan_bon'] ?? [];

        $newItem = [
            'id'          => uniqid('bon_'),
            'nama_barang' => trim($request->nama_barang),
            'harga'       => (float) $request->harga,
            'bulan'       => (int) $request->bulan,
            'tahun'       => (int) $request->tahun,
            'created_at'  => now()->toDateTimeString(),
        ];

        $catatanBon[] = $newItem;
        $biodata['catatan_bon'] = array_values($catatanBon);

        $siswa->biodata = $biodata;
        $siswa->save();

        return redirect()->route('admin.siswa.detail', $id)
            ->with('success', 'Catatan Bon / Biaya Extra "' . $newItem['nama_barang'] . '" (Rp ' . number_format($newItem['harga']) . ') berhasil ditambahkan!');
    }

    /**
     * Hapus Catatan Bon / Biaya Extra Siswa (Admin).
     */
    public function deleteCatatanBon($id, $itemId)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $siswa = \App\Models\Siswa::findOrFail($id);
        $biodata = $siswa->biodata ?? [];
        $catatanBon = $biodata['catatan_bon'] ?? [];

        $filteredBon = array_filter($catatanBon, function ($item) use ($itemId) {
            return isset($item['id']) && $item['id'] !== $itemId;
        });

        $biodata['catatan_bon'] = array_values($filteredBon);
        $siswa->biodata = $biodata;
        $siswa->save();

        return redirect()->route('admin.siswa.detail', $id)
            ->with('success', 'Catatan Bon berhasil dihapus!');
    }

    /**
     * Setujui Pembayaran Bulanan / Transaksi Riwayat Pembayaran Siswa.
     */
    public function approveRiwayatPembayaran($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $riwayat = \App\Models\RiwayatPembayaran::findOrFail($id);
        $riwayat->update([
            'status' => 'approved',
            'approved_at' => now(),
        ]);

        // Pastikan status akun siswa juga aktif jika sebelumnya pending/under_review/nonaktif
        $siswa = $riwayat->siswa;
        if ($siswa) {
            if ($siswa->status !== 'active') {
                $siswa->update(['status' => 'active']);
            }

            // Tentukan bulan & tahun transaksi dari snapshot atau created_at
            $monthNamesID = [
                'Januari' => 1, 'Februari' => 2, 'Maret' => 3, 'April' => 4,
                'Mei' => 5, 'Juni' => 6, 'Juli' => 7, 'Agustus' => 8,
                'September' => 9, 'Oktober' => 10, 'November' => 11, 'Desember' => 12
            ];

            $targetM = (int) $riwayat->created_at->format('n');
            $targetY = (int) $riwayat->created_at->format('Y');

            if ($riwayat->tipe_paket_snapshot) {
                foreach ($monthNamesID as $mName => $mVal) {
                    if (str_contains($riwayat->tipe_paket_snapshot, $mName)) {
                        $targetM = $mVal;
                        break;
                    }
                }
                if (preg_match('/20\d{2}/', $riwayat->tipe_paket_snapshot, $yrMatch)) {
                    $targetY = (int) $yrMatch[0];
                }
            }

            // Update catatan bon siswa yang cocok dengan bulan & tahun menjadi LUNAS
            $biodata = $siswa->biodata ?? [];
            if (!empty($biodata['catatan_bon']) && is_array($biodata['catatan_bon'])) {
                $updatedBon = false;
                foreach ($biodata['catatan_bon'] as &$bon) {
                    $bM = (int) ($bon['bulan'] ?? 0);
                    $bY = (int) ($bon['tahun'] ?? 0);
                    if ($bM === $targetM && $bY === $targetY) {
                        $bon['status'] = 'lunas';
                        $bon['paid_at'] = now()->toDateTimeString();
                        $updatedBon = true;
                    }
                }
                if ($updatedBon) {
                    $siswa->biodata = $biodata;
                    $siswa->save();
                }
            }
        }

        return redirect()->back()->with('success', 'Pembayaran "' . $riwayat->tipe_paket_snapshot . '" senilai Rp ' . number_format($riwayat->total_harga) . ' berhasil disetujui!');
    }

    /**
     * Tolak Pembayaran Bulanan / Transaksi Riwayat Pembayaran Siswa.
     */
    public function rejectRiwayatPembayaran($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $riwayat = \App\Models\RiwayatPembayaran::findOrFail($id);
        $riwayat->update([
            'status' => 'rejected',
        ]);

        return redirect()->back()->with('info', 'Pembayaran "' . $riwayat->tipe_paket_snapshot . '" ditolak oleh Admin.');
    }

    /**
     * Tampilkan Halaman Kelola Rating & Ulasan (Admin).
     */
    public function showRating()
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $ratings = Rating::orderBy('id', 'desc')->get();
        $totalRatings = count($ratings);
        $avgRating = $totalRatings > 0 ? round($ratings->avg('rating'), 1) : 5.0;
        $approvedCount = $ratings->where('status', 'approved')->count();
        $pendingCount = $ratings->where('status', 'pending')->count();

        return view('admin.kelolaRating', compact('ratings', 'totalRatings', 'avgRating', 'approvedCount', 'pendingCount'));
    }

    /**
     * Toggle Status Rating (Approved / Pending) (Admin).
     */
    public function toggleStatusRating($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $rating = Rating::findOrFail($id);
        $newStatus = $rating->status === 'approved' ? 'pending' : 'approved';
        $rating->update(['status' => $newStatus]);

        $statusMsg = $newStatus === 'approved' ? 'ditampilkan di landing page' : 'disembunyikan dari landing page';
        return redirect()->back()->with('success', 'Status ulasan "' . $rating->nama . '" berhasil ' . $statusMsg . '!');
    }

    /**
     * Hapus Ulasan Rating (Admin).
     */
    public function deleteRating($id)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $rating = Rating::findOrFail($id);
        $nama = $rating->nama;
        $rating->delete();

        return redirect()->back()->with('success', 'Ulasan rating dari "' . $nama . '" berhasil dihapus.');
    }

    /**
     * Hapus berkas dokumen bank soal/modul oleh Admin.
     */
    public function deleteDoc(Request $request)
    {
        if (!Auth::user() || !Auth::user()->isAdmin()) {
            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        $fileName = basename($request->input('filename'));

        if ($fileName && preg_match('/^doc_\d+_\d+_.+$/', $fileName)) {
            $filePath = public_path('uploads/bank_soal_docs/' . $fileName);
            if (file_exists($filePath)) {
                @unlink($filePath);
                return back()->with('success', 'Dokumen "' . preg_replace('/^doc_\d+_\d+_/', '', $fileName) . '" berhasil dihapus!');
            }
        }

        return back()->with('error', 'Dokumen tidak ditemukan atau gagal dihapus.');
    }
}

