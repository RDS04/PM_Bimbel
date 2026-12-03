<?php

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\KategoriSoal;
use App\Models\LandingMedia;
use App\Models\PaketBelajar;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('admin can upload hero photo to database, view it on landing page, and delete it', function () {
    $admin = User::create([
        'name' => 'Admin Hero',
        'email' => 'admin.hero@example.com',
        'password' => Hash::make('password123'),
        'role' => 'admin',
    ]);

    $fakeImage = UploadedFile::fake()->image('hero-test.jpg', 400, 500);

    $this->actingAs($admin, 'web')
        ->post(route('admin.foto.hero.update'), [
            'hero_images' => [$fakeImage],
        ])
        ->assertRedirect();

    $media = LandingMedia::where('category', 'hero')->first();
    expect($media)->not->toBeNull();
    expect($media->mime_type)->toStartWith('image/');
    expect($media->size_bytes)->toBeGreaterThan(0);

    $this->get(route('landing.media.show', ['file' => $media->id . '.jpg']))
        ->assertOk()
        ->assertHeader('Content-Type', $media->mime_type);

    $this->get('/')
        ->assertOk()
        ->assertSee($media->getRelativePath(), false);

    $this->actingAs($admin, 'web')
        ->post(route('admin.foto.hero.delete.single'), [
            'id' => $media->id,
        ])
        ->assertRedirect();

    expect(LandingMedia::find($media->id))->toBeNull();
});

test('admin can upload fasilitas, galeri tambahan, and guru banner/profil into database', function () {
    $admin = User::create([
        'name' => 'Admin Media',
        'email' => 'admin.media@example.com',
        'password' => Hash::make('password123'),
        'role' => 'admin',
    ]);

    $guruUser = User::create([
        'name' => 'Guru Media',
        'email' => 'guru.media@example.com',
        'password' => Hash::make('password123'),
        'role' => 'guru',
    ]);
    $guru = Guru::create(['user_id' => $guruUser->id, 'status' => 'aktif']);

    // 1. Fasilitas
    $this->actingAs($admin, 'web')
        ->post(route('admin.galeri.update'), [
            'key' => 'kelas',
            'image' => UploadedFile::fake()->image('kelas.jpg', 400, 300),
        ])
        ->assertRedirect();
    expect(LandingMedia::where('category', 'fasilitas_kelas')->count())->toBe(1);

    // 2. Galeri Tambahan
    $this->actingAs($admin, 'web')
        ->post(route('admin.galeri.extra.store'), [
            'gallery_images' => [UploadedFile::fake()->image('extra.png', 300, 300)],
        ])
        ->assertRedirect();
    expect(LandingMedia::where('category', 'galeri')->count())->toBe(1);

    // 3. Banner Guru
    $this->actingAs($admin, 'web')
        ->post(route('admin.foto-guru.banner.store'), [
            'foto_banner' => UploadedFile::fake()->image('banner.jpg', 800, 400),
        ])
        ->assertRedirect();
    expect(LandingMedia::where('category', 'guru_banner')->count())->toBe(1);

    // 4. Profil Guru
    $this->actingAs($admin, 'web')
        ->post(route('admin.foto-guru.profil.store', ['id' => $guru->id]), [
            'foto_guru' => UploadedFile::fake()->image('guru.jpg', 300, 300),
        ])
        ->assertRedirect();

    $guru->refresh();
    expect($guru->foto)->toStartWith('landing-media/');
    expect(LandingMedia::where('category', 'guru_profil')->count())->toBe(1);
});

test('guru profil, siswa bukti transfer, and bank soal images are saved to database', function () {
    $guruUser = User::create([
        'name' => 'Guru Upload',
        'email' => 'guru.upload@example.com',
        'password' => Hash::make('password123'),
        'role' => 'guru',
    ]);
    $guru = Guru::create(['user_id' => $guruUser->id, 'status' => 'aktif']);

    // Guru update profil photo
    $this->actingAs($guruUser, 'web')
        ->post(route('guru.profil.update'), [
            'name' => 'Guru Upload Updated',
            'bio_singkat' => 'Bio guru',
            'foto' => UploadedFile::fake()->image('avatar.png', 200, 200),
        ])
        ->assertRedirect();

    $guru->refresh();
    expect($guru->foto)->toStartWith('landing-media/');

    // Bank soal image
    $kategori = KategoriSoal::create([
        'nama_kategori' => 'Matematika',
        'jenjang' => 'SMA',
        'kelas' => '10',
        'sub_kategori' => 'Semester 1',
    ]);

    $this->actingAs($guruUser, 'web')
        ->post(route('guru.bank-soal.soal.store'), [
            'kategori_soal_id' => $kategori->id,
            'nomor' => 1,
            'soal' => 'Berapakah 1+1?',
            'opsi_a' => '1',
            'opsi_b' => '2',
            'opsi_c' => '3',
            'opsi_d' => '4',
            'kunci_jawaban' => 'B',
            'gambar' => UploadedFile::fake()->image('soal.png', 300, 200),
        ])
        ->assertRedirect();

    $soal = BankSoal::first();
    expect($soal->gambar)->toStartWith('landing-media/');

    // Siswa bukti transfer
    $paket = PaketBelajar::create([
        'nama_paket' => 'Reguler',
        'kategori' => 'SD',
        'harga_min' => 100000,
        'harga_max' => 200000,
        'detail_1' => 'Rp 150.000',
    ]);
    $siswa = Siswa::create([
        'name' => 'Siswa Upload',
        'email' => 'siswa.upload@example.com',
        'password' => Hash::make('password123'),
        'paket_id' => $paket->id,
        'status' => 'pending',
        'biodata' => ['nama_panggilan' => 'Siswa'],
    ]);

    $this->actingAs($siswa, 'siswa')
        ->post(route('siswa.bukti-bayar.submit'), [
            'payment_method' => 'bank',
            'bukti_transfer' => UploadedFile::fake()->image('bukti.jpg', 400, 600),
        ])
        ->assertRedirect();

    $siswa->refresh();
    expect($siswa->bukti_transfer)->toStartWith('landing-media/');
    expect(LandingMedia::where('category', 'bukti_transfer')->count())->toBe(1);
});
