<?php

namespace Tests\Feature;

use App\Enums\UserStatus;
use App\Models\ToolsInventory;
use App\Models\User;
use App\Support\SsoTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Keamanan untuk deploy: filter jaringan kantor, kunci API Superapps ("jendela"),
 * dan SSO Superapps ("pintu").
 */
class DeploymentSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const OFFICE_IP = '103.75.54.228';

    private const API_KEY = 'kunci-uji-superapps-minimal-32-karakter-0123456789';

    private const SSO_SECRET = 'rahasia-uji-sso-minimal-32-karakter-abcdefghij';

    protected function tearDown(): void
    {
        TrustProxies::flushState();

        parent::tearDown();
    }

    // ===================== Jaringan kantor =====================

    private function restrictToOffice(array $ips = [self::OFFICE_IP]): void
    {
        config(['office.restrict' => true, 'office.allowed_ips' => $ips]);
    }

    public function test_filter_mati_secara_default_sehingga_development_tidak_terkunci(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get('/')->assertOk();
    }

    public function test_ip_kantor_boleh_masuk(): void
    {
        $this->restrictToOffice();

        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE_IP])->get('/')->assertOk();
    }

    public function test_ip_luar_kantor_ditolak_dan_halaman_menampilkan_ip_pengunjung(): void
    {
        $this->restrictToOffice();

        $this->withServerVariables(['REMOTE_ADDR' => '114.10.20.30'])
            ->get('/login')
            ->assertForbidden()
            ->assertSee('Hanya bisa dibuka dari jaringan kantor')
            ->assertSee('114.10.20.30');
    }

    public function test_rentang_cidr_didukung(): void
    {
        $this->restrictToOffice(['203.0.113.0/29']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->get('/')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get('/')->assertForbidden();
    }

    public function test_daftar_ip_kosong_saat_filter_aktif_menolak_semua(): void
    {
        $this->restrictToOffice([]);

        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE_IP])->get('/')->assertForbidden();
    }

    public function test_health_check_tidak_terkena_filter(): void
    {
        $this->restrictToOffice();

        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->get('/up')->assertOk();
    }

    public function test_di_belakang_proxy_ip_asli_dibaca_dari_x_forwarded_for(): void
    {
        $this->restrictToOffice();
        TrustProxies::at('*');

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->withHeader('X-Forwarded-For', self::OFFICE_IP)
            ->get('/')
            ->assertOk();
    }

    public function test_ip_palsu_di_x_forwarded_for_tidak_bisa_menembus_filter(): void
    {
        $this->restrictToOffice();
        TrustProxies::at('*');

        // Penyerang menulis IP kantor sendiri; proxy hosting menambahkan IP aslinya di belakang.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->withHeader('X-Forwarded-For', self::OFFICE_IP.', 114.10.20.30')
            ->get('/')
            ->assertForbidden()
            ->assertSee('114.10.20.30');
    }

    public function test_tanpa_trusted_proxy_header_x_forwarded_for_diabaikan(): void
    {
        $this->restrictToOffice();

        $this->withServerVariables(['REMOTE_ADDR' => '114.10.20.30'])
            ->withHeader('X-Forwarded-For', self::OFFICE_IP)
            ->get('/')
            ->assertForbidden();
    }

    // ===== Render: X-Forwarded-For diakhiri IP internal Render, IP asli di CF-Connecting-IP =====

    private function behindRender(): void
    {
        $this->restrictToOffice();
        TrustProxies::at('*');
        config(['office.client_ip_header' => 'CF-Connecting-IP']);
    }

    public function test_tanpa_header_cdn_ip_internal_render_terbaca_dan_ditolak(): void
    {
        // Kondisi yang terlihat di Render sebelum perbaikan: halaman tolakan menampilkan 10.x.
        $this->restrictToOffice();
        TrustProxies::at('*');

        $this->withServerVariables(['REMOTE_ADDR' => '10.27.0.9'])
            ->withHeader('X-Forwarded-For', self::OFFICE_IP.', 172.70.1.1, 10.27.133.137')
            ->get('/')
            ->assertForbidden()
            ->assertSee('10.27.133.137')
            ->assertSee('Info teknis');
    }

    public function test_ip_asli_dibaca_dari_header_cdn(): void
    {
        $this->behindRender();

        $this->withServerVariables(['REMOTE_ADDR' => '10.27.0.9'])
            ->withHeader('X-Forwarded-For', self::OFFICE_IP.', 172.70.1.1, 10.27.133.137')
            ->withHeader('CF-Connecting-IP', self::OFFICE_IP)
            ->get('/')
            ->assertOk();
    }

    public function test_header_cdn_dari_luar_kantor_tetap_ditolak_meski_x_forwarded_for_dipalsukan(): void
    {
        $this->behindRender();

        // Penyerang menulis IP kantor di X-Forwarded-For; Cloudflare mengisi CF-Connecting-IP dengan IP aslinya.
        $this->withServerVariables(['REMOTE_ADDR' => '10.27.0.9'])
            ->withHeader('X-Forwarded-For', self::OFFICE_IP.', 114.10.20.30, 10.27.133.137')
            ->withHeader('CF-Connecting-IP', '114.10.20.30')
            ->get('/')
            ->assertForbidden()
            ->assertSee('114.10.20.30');
    }

    public function test_header_cdn_tidak_sah_atau_kosong_gagal_tertutup(): void
    {
        $this->behindRender();

        $this->withServerVariables(['REMOTE_ADDR' => '10.27.0.9'])
            ->withHeader('CF-Connecting-IP', 'bukan-ip')
            ->get('/')
            ->assertForbidden();

        $this->withServerVariables(['REMOTE_ADDR' => '10.27.0.9'])
            ->get('/')
            ->assertForbidden();
    }

    public function test_header_cdn_diabaikan_bila_tidak_dikonfigurasi(): void
    {
        $this->restrictToOffice();

        $this->withServerVariables(['REMOTE_ADDR' => '114.10.20.30'])
            ->withHeader('CF-Connecting-IP', self::OFFICE_IP)
            ->get('/')
            ->assertForbidden();
    }

    // ===================== API Superapps ("jendela") =====================

    private function configureApi(array $allowedIps = []): void
    {
        config(['services.superapps.key' => self::API_KEY, 'services.superapps.allowed_ips' => $allowedIps]);
    }

    public function test_api_tidak_lagi_publik(): void
    {
        $this->configureApi();

        $this->getJson('/api/v1/tools')->assertUnauthorized();
        $this->getJson('/api/v1/superapps/dashboard')->assertUnauthorized();
        $this->getJson('/api/v1/tools', ['X-Superapps-Key' => 'salah'])->assertUnauthorized();
    }

    public function test_api_belum_dikonfigurasi_menolak_semua(): void
    {
        config(['services.superapps.key' => null]);

        $this->getJson('/api/v1/superapps/dashboard', ['X-Superapps-Key' => ''])->assertStatus(503);
    }

    public function test_ringkasan_dashboard_dengan_kunci_benar(): void
    {
        $this->configureApi();
        ToolsInventory::factory()->count(3)->create();

        $this->getJson('/api/v1/superapps/dashboard', ['X-Superapps-Key' => self::API_KEY])
            ->assertOk()
            ->assertJsonPath('data.total_items', 3)
            ->assertJsonStructure(['data' => [
                'total_items',
                'stock' => ['order', 'secure', 'empty', 'shortage_qty'],
                'life' => ['tracked', 'red', 'yellow', 'urgent'],
                'damage_reports' => ['today', 'this_month', 'needs_review'],
                'generated_at',
                'app_url',
            ]]);

        // Bearer token juga diterima.
        $this->getJson('/api/v1/tools', ['Authorization' => 'Bearer '.self::API_KEY])->assertOk();
    }

    public function test_api_bisa_dibatasi_ke_ip_server_superapps(): void
    {
        $this->configureApi(['198.51.100.7']);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])
            ->getJson('/api/v1/superapps/dashboard', ['X-Superapps-Key' => self::API_KEY])
            ->assertForbidden();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->getJson('/api/v1/superapps/dashboard', ['X-Superapps-Key' => self::API_KEY])
            ->assertOk();
    }

    public function test_api_tidak_terkena_filter_wifi_kantor(): void
    {
        $this->restrictToOffice();
        $this->configureApi();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->getJson('/api/v1/superapps/dashboard', ['X-Superapps-Key' => self::API_KEY])
            ->assertOk();
    }

    // ===================== SSO Superapps ("pintu") =====================

    private function ssoUser(array $attributes = []): User
    {
        config(['services.sso.secret' => self::SSO_SECRET]);
        Auth::logout();

        return User::query()->create([
            'name' => 'Admin Superapps',
            'email' => 'superapps@test.local',
            'nik' => '90011',
            'role' => 'admin',
            'status' => UserStatus::Active,
            'password' => 'password',
            ...$attributes,
        ]);
    }

    public function test_halaman_sso_bisa_dibuka(): void
    {
        $this->get('/sso')->assertOk();
    }

    public function test_tiket_sah_langsung_login_sesuai_nik(): void
    {
        $user = $this->ssoUser();

        $this->post('/sso', ['tiket' => SsoTicket::make('90011')])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_tiket_hanya_sekali_pakai(): void
    {
        $this->ssoUser();
        $tiket = SsoTicket::make('90011');

        $this->post('/sso', ['tiket' => $tiket]);
        Auth::logout();

        $this->post('/sso', ['tiket' => $tiket])->assertRedirect(route('sso.rejected'))->assertSessionHas('sso_rejected');
        $this->assertGuest();
    }

    public function test_tiket_kedaluwarsa_atau_terlalu_jauh_ke_depan_ditolak(): void
    {
        $this->ssoUser();

        $this->post('/sso', ['tiket' => SsoTicket::make('90011', -5)])->assertRedirect(route('sso.rejected'));
        $this->post('/sso', ['tiket' => SsoTicket::make('90011', 600)])->assertRedirect(route('sso.rejected'));
        $this->assertGuest();
    }

    public function test_tiket_dipalsukan_ditolak(): void
    {
        $this->ssoUser();
        [$b, $sig] = explode('.', SsoTicket::make('90011'));
        $forgedB = rtrim(strtr(base64_encode('90099|'.(time() + 60)), '+/', '-_'), '=');

        $this->post('/sso', ['tiket' => $forgedB.'.'.$sig])->assertRedirect(route('sso.rejected'));
        $this->post('/sso', ['tiket' => $b.'.'.str_repeat('0', 64)])->assertRedirect(route('sso.rejected'));
        $this->assertGuest();
    }

    public function test_nik_tidak_terdaftar_atau_akun_tidak_aktif_ditolak_tanpa_membuat_akun(): void
    {
        $this->ssoUser(['status' => UserStatus::Disabled]);
        $users = User::query()->count();

        $this->post('/sso', ['tiket' => SsoTicket::make('90011')])->assertRedirect(route('sso.rejected'))->assertSessionHas('sso_rejected');
        $this->post('/sso', ['tiket' => SsoTicket::make('77777')])->assertRedirect(route('sso.rejected'));

        $this->assertGuest();
        $this->assertSame($users, User::query()->count());
    }

    public function test_tiket_kosong_atau_sso_belum_dikonfigurasi_ditolak_dengan_pesan(): void
    {
        $this->ssoUser();

        $this->post('/sso', ['tiket' => ''])->assertRedirect(route('sso.rejected'))->assertSessionHas('sso_rejected');

        config(['services.sso.secret' => 'terlalu-pendek']);
        $this->post('/sso', ['tiket' => 'abc.def'])->assertRedirect(route('sso.rejected'))->assertSessionHas('sso_rejected');
        $this->assertGuest();
    }

    public function test_perintah_admin_create_membuat_admin_aktif_dengan_nik(): void
    {
        $this->artisan('admin:create', ['--name' => 'Mas Sigit', '--email' => 'Sigit@Yahata.co.id', '--nik' => '90011'])
            ->expectsQuestion('Password (min. 8 karakter, tidak tampil saat diketik)', 'rahasia-kuat-123')
            ->expectsQuestion('Ulangi password', 'rahasia-kuat-123')
            ->assertSuccessful();

        $user = User::query()->where('email', 'sigit@yahata.co.id')->firstOrFail();
        $this->assertTrue($user->isAdmin() && $user->isActive());
        $this->assertSame('90011', $user->nik);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('rahasia-kuat-123', $user->password));
    }

    public function test_perintah_admin_create_menolak_password_pendek_dan_nik_milik_orang_lain(): void
    {
        $this->artisan('admin:create', ['--name' => 'A', '--email' => 'a@yahata.co.id', '--nik' => '1001'])
            ->expectsQuestion('Password (min. 8 karakter, tidak tampil saat diketik)', 'pendek')
            ->assertFailed();

        $this->ssoUser();
        $this->artisan('admin:create', ['--name' => 'B', '--email' => 'b@yahata.co.id', '--nik' => '90011'])->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'a@yahata.co.id']);
        $this->assertDatabaseMissing('users', ['email' => 'b@yahata.co.id']);
    }

    public function test_pc_bersama_yang_masih_login_orang_lain_berganti_ke_akun_sso(): void
    {
        $user = $this->ssoUser();
        $this->actingAs($this->createPic());

        $this->post('/sso', ['tiket' => SsoTicket::make('90011')])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    // ===================== Mode tertanam (iframe Superapps/YOS) =====================

    public function test_sso_dengan_embed_mengaktifkan_mode_tertanam(): void
    {
        $this->ssoUser();

        $this->post('/sso', ['tiket' => SsoTicket::make('90011'), 'embed' => true])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('embed', true);

        $this->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('embed', true));
    }

    public function test_sso_biasa_mematikan_mode_tertanam_lagi(): void
    {
        $this->ssoUser();
        $this->post('/sso', ['tiket' => SsoTicket::make('90011'), 'embed' => true]);

        $this->post('/sso', ['tiket' => SsoTicket::make('90011', 59)])->assertSessionHas('embed', false);
    }

    public function test_hanya_alamat_superapps_yang_boleh_menampilkan_di_iframe(): void
    {
        config(['services.superapps.embed_origins' => ['http://localhost:8080', 'bukan-alamat', 'https://yos.example.com']]);

        $this->get('/login')->assertHeader(
            'Content-Security-Policy',
            "frame-ancestors 'self' http://localhost:8080 https://yos.example.com",
        );
    }

    public function test_tanpa_pengaturan_tidak_bisa_ditanam_di_situs_lain(): void
    {
        $this->get('/login')->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
    }

    // ===================== SSO ditolak =====================

    public function test_sso_ditolak_memutus_sesi_lama_agar_dashboard_akun_lain_tidak_tampil(): void
    {
        $this->ssoUser();
        $this->actingAs($this->createPic());

        $this->post('/sso', ['tiket' => SsoTicket::make('77777'), 'embed' => true])
            ->assertRedirect(route('sso.rejected'))
            ->assertSessionHas('sso_rejected.can_register', true);

        $this->assertGuest();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_halaman_sso_ditolak_hanya_berisi_pesan_dan_tautan_registrasi(): void
    {
        $this->ssoUser();
        $this->post('/sso', ['tiket' => SsoTicket::make('77777')]);

        $this->get(route('sso.rejected'))->assertInertia(fn ($page) => $page
            ->component('Auth/SsoRejected')
            ->where('message', 'NIK 77777 belum terdaftar atau akunnya tidak aktif di sistem ini.')
            ->where('canRegister', true));
    }

    public function test_tiket_tidak_sah_tidak_menawarkan_registrasi(): void
    {
        $this->ssoUser();
        $this->post('/sso', ['tiket' => 'abc.def']);

        $this->get(route('sso.rejected'))->assertInertia(fn ($page) => $page->where('canRegister', false));
    }
}
