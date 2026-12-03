<?php

use App\Models\OtpVerification;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

test('public admin registration is blocked when an admin already exists', function () {
    User::create([
        'name' => 'Existing Admin',
        'email' => 'admin@example.com',
        'password' => Hash::make('password123'),
        'role' => 'admin',
    ]);

    $this->get('/admin/register')->assertRedirect(route('login'));

    $this->post('/admin/register', [
        'name' => 'Attacker',
        'email' => 'attacker@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertForbidden();
});

test('clear-cache and admin routes are protected from guests and guru', function () {
    $this->get('/clear-cache')->assertRedirect(route('login'));
    $this->get('/admin')->assertRedirect(route('login'));

    $guru = User::create([
        'name' => 'Guru Test',
        'email' => 'guru@example.com',
        'password' => Hash::make('password123'),
        'role' => 'guru',
    ]);

    $this->actingAs($guru, 'web')->get('/clear-cache')->assertRedirect(route('login'));
    $this->actingAs($guru, 'web')->get('/admin')->assertRedirect(route('login'));
});

test('login safely rejects sql injection payloads', function () {
    $response = $this->post('/login', [
        'email' => "' OR 1=1 --",
        'password' => "' OR '1'='1",
    ]);

    $response->assertSessionHasErrors('email');
    $this->assertGuest('web');
    $this->assertGuest('siswa');
});

test('otp verification locks out after 5 failed attempts and enforces resend cooldown', function () {
    Mail::fake();

    $response = $this->post('/register', [
        'name' => 'Siswa Test',
        'email' => 'siswa.otp@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertRedirect(route('verify.otp'));
    $otpRecord = OtpVerification::where('email', 'siswa.otp@example.com')->first();
    expect($otpRecord)->not->toBeNull();

    // Resend immediately should be blocked by 60s server cooldown
    $this->post('/resend-otp', ['email' => 'siswa.otp@example.com'])
        ->assertSessionHas('error');

    // 5 wrong OTP attempts should invalidate the OTP record
    $wrongOtp = $otpRecord->otp === '000000' ? '111111' : '000000';
    for ($i = 1; $i <= 4; $i++) {
        $this->post('/verify-otp', [
            'email' => 'siswa.otp@example.com',
            'otp' => $wrongOtp,
        ])->assertSessionHas('error');
    }

    $this->post('/verify-otp', [
        'email' => 'siswa.otp@example.com',
        'otp' => $wrongOtp,
    ])->assertRedirect(route('login'));

    expect(OtpVerification::where('email', 'siswa.otp@example.com')->first())->toBeNull();
    expect(Siswa::where('email', 'siswa.otp@example.com')->first())->toBeNull();
});

test('valid otp creates siswa account and regenerates session', function () {
    Mail::fake();

    $this->post('/register', [
        'name' => 'Siswa Valid',
        'email' => 'siswa.valid@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertRedirect(route('verify.otp'));

    $otpRecord = OtpVerification::where('email', 'siswa.valid@example.com')->first();

    $this->post('/verify-otp', [
        'email' => 'siswa.valid@example.com',
        'otp' => $otpRecord->otp,
    ])->assertRedirect(route('siswa.biodata'));

    $this->assertAuthenticated('siswa');
    expect(OtpVerification::where('email', 'siswa.valid@example.com')->first())->toBeNull();
});

test('public chat send cannot spoof admin role', function () {
    $response = $this->postJson('/chat/send', [
        'session_id' => 'visitor_test123',
        'sender_name' => 'Admin',
        'sender_role' => 'admin',
        'message' => 'Fake admin message',
    ]);

    // sender_role 'admin' is rejected by validation (422)
    $response->assertStatus(422);

    $response2 = $this->postJson('/chat/send', [
        'session_id' => 'visitor_test123',
        'sender_name' => 'Admin',
        'message' => 'Trying name spoof',
    ]);

    $response2->assertOk();
    expect($response2->json('sender_role'))->toBe('visitor');
});
