<?php

namespace Tests\Feature;

use App\Models\Kelas;
use App\Models\Pengaturan;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiswaWhatsAppValidationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $sekretaris;

    protected User $guru;

    protected Kelas $kelas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->sekretaris = User::factory()->create(['role' => 'sekretaris']);
        $this->guru = User::factory()->create(['role' => 'guru']);

        $this->kelas = Kelas::create([
            'nama_kelas' => 'JILID 1',
            'nominal_spp' => 15000,
        ]);

        Pengaturan::setValue('fonnte_token', 'secret_fonnte_token_xyz');
    }

    public function test_validate_number_endpoint_normalizes_indonesian_formats_and_detects_registered_number(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.fonnte.com/validate' => Http::response([
                'status' => true,
                'registered' => ['6281234567890'],
                'not_registered' => [],
            ], 200),
        ]);

        Sanctum::actingAs($this->sekretaris);

        foreach (['081234567890', '+6281234567890', '6281234567890', '+62 812-3456-7890'] as $input) {
            $res = $this->postJson('/api/wa/validate-number', ['phone' => $input]);

            $res->assertOk()
                ->assertJson([
                    'success' => true,
                    'status' => 'registered',
                    'normalized_phone' => '6281234567890',
                    'is_registered' => true,
                    'message' => 'Nomor WhatsApp terdaftar.',
                ]);

            $this->assertStringNotContainsString('secret_fonnte_token_xyz', $res->getContent());
        }

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://api.fonnte.com/validate'
                && $request->hasHeader('Authorization', 'secret_fonnte_token_xyz')
                && $request['target'] === '6281234567890'
                && $request['countryCode'] === '62';
        });
    }

    public function test_validate_number_endpoint_detects_unregistered_number(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.fonnte.com/validate' => Http::response([
                'status' => true,
                'registered' => [],
                'not_registered' => ['6289999999999'],
            ], 200),
        ]);

        Sanctum::actingAs($this->admin);

        $res = $this->postJson('/api/wa/validate-number', ['phone' => '089999999999']);

        $res->assertOk()
            ->assertJson([
                'success' => true,
                'status' => 'not_registered',
                'normalized_phone' => '6289999999999',
                'is_registered' => false,
                'message' => 'Nomor ini tidak terdaftar di WhatsApp. Periksa kembali nomor wali santri.',
            ]);
    }

    public function test_invalid_format_and_incomplete_numbers_do_not_call_fonnte_api(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.fonnte.com/validate' => Http::response(['status' => true], 200),
        ]);

        Sanctum::actingAs($this->admin);

        // Format salah
        foreach (['02155512345', 'abc081234567', '+14155551234', '081234567890123456', '+6208123456789'] as $invalidPhone) {
            $this->postJson('/api/wa/validate-number', ['phone' => $invalidPhone])
                ->assertOk()
                ->assertJson([
                    'success' => true,
                    'status' => 'invalid_format',
                    'is_registered' => null,
                ]);
        }

        // Nomor belum lengkap
        foreach (['08123', '6281234', '+628123'] as $incompletePhone) {
            $this->postJson('/api/wa/validate-number', ['phone' => $incompletePhone])
                ->assertOk()
                ->assertJson([
                    'success' => true,
                    'status' => 'incomplete',
                    'is_registered' => null,
                ]);
        }

        Http::assertNothingSent();
    }

    public function test_api_http_500_outage_returns_unavailable_not_unregistered(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.fonnte.com/validate' => Http::response('Internal Server Error', 500),
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson('/api/wa/validate-number', ['phone' => '081234567890'])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status' => 'unavailable',
                'is_registered' => null,
                'reason' => 'api_error',
                'message' => 'Tidak dapat memeriksa nomor saat ini. Silakan coba kembali.',
            ]);
    }

    public function test_api_connection_timeout_returns_unavailable_not_unregistered(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.fonnte.com/validate' => Http::failedConnection(),
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson('/api/wa/validate-number', ['phone' => '081234567890'])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status' => 'unavailable',
                'is_registered' => null,
                'reason' => 'timeout',
                'message' => 'Tidak dapat memeriksa nomor saat ini. Silakan coba kembali.',
            ]);
    }

    public function test_disconnected_fonnte_device_returns_unavailable_not_unregistered(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.fonnte.com/validate' => Http::response([
                'status' => false,
                'reason' => 'device disconnected',
            ], 200),
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson('/api/wa/validate-number', ['phone' => '081234567890'])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status' => 'unavailable',
                'is_registered' => null,
                'reason' => 'device_disconnected',
                'message' => 'Tidak dapat memeriksa nomor saat ini. Silakan coba kembali.',
            ]);
    }

    public function test_store_siswa_revalidates_phone_on_backend_and_blocks_bypass_attempts(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.fonnte.com/validate' => function (HttpClientRequest $request) {
                if ($request['target'] === '6281234567890') {
                    return Http::response([
                        'status' => true,
                        'registered' => ['6281234567890'],
                        'not_registered' => [],
                    ], 200);
                }

                return Http::response([
                    'status' => true,
                    'registered' => [],
                    'not_registered' => [$request['target']],
                ], 200);
            },
        ]);

        Sanctum::actingAs($this->sekretaris);

        // 1. Mencoba menyimpan nomor tidak terdaftar (meski menyisipkan flag palsu dari frontend) -> ditolak 422
        $this->postJson('/api/siswa', [
            'nisn' => '8101',
            'nama_lengkap' => 'Santri Nomor Salah',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'no_hp_ortu' => '089999999999',
            'status' => 'aktif',
            'whatsapp_validated' => true,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['no_hp_ortu'])
            ->assertJsonPath('errors.no_hp_ortu.0', 'Nomor ini tidak terdaftar di WhatsApp. Periksa kembali nomor wali santri.');

        $this->assertDatabaseMissing('siswa', ['nisn' => '8101']);

        // 2. Nomor belum lengkap -> ditolak 422
        $this->postJson('/api/siswa', [
            'nisn' => '8102',
            'nama_lengkap' => 'Santri Belum Lengkap',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'no_hp_ortu' => '08123',
            'status' => 'aktif',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['no_hp_ortu']);

        // 3. Nomor terdaftar -> berhasil disimpan dengan format 628...
        $this->postJson('/api/siswa', [
            'nisn' => '8103',
            'nama_lengkap' => 'Santri Terdaftar',
            'jenis_kelamin' => 'P',
            'id_kelas' => $this->kelas->id,
            'no_hp_ortu' => '+62 812-3456-7890',
            'status' => 'aktif',
        ])->assertStatus(201)
            ->assertJsonPath('data.no_hp_ortu', '6281234567890');

        $this->assertDatabaseHas('siswa', [
            'nisn' => '8103',
            'no_hp_ortu' => '6281234567890',
        ]);

        // 4. Nomor kosong (opsional) -> berhasil disimpan tanpa memanggil Fonnte
        $this->postJson('/api/siswa', [
            'nisn' => '8104',
            'nama_lengkap' => 'Santri Tanpa WA',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'no_hp_ortu' => '',
            'status' => 'aktif',
        ])->assertStatus(201);
    }

    public function test_store_siswa_rejects_with_technical_message_when_fonnte_outage_or_disconnected(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.fonnte.com/validate' => Http::response([
                'status' => false,
                'reason' => 'device disconnected',
            ], 200),
        ]);

        Sanctum::actingAs($this->admin);

        $res = $this->postJson('/api/siswa', [
            'nisn' => '8201',
            'nama_lengkap' => 'Santri Saat Gangguan',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'no_hp_ortu' => '081234567890',
            'status' => 'aktif',
        ]);

        $res->assertStatus(422)
            ->assertJsonValidationErrors(['no_hp_ortu'])
            ->assertJsonPath('errors.no_hp_ortu.0', 'Tidak dapat memeriksa nomor saat ini. Silakan coba kembali.');

        $this->assertStringNotContainsString('tidak terdaftar', strtolower($res->getContent()));
        $this->assertDatabaseMissing('siswa', ['nisn' => '8201']);
    }

    public function test_edit_siswa_skips_revalidation_when_phone_unchanged_and_revalidates_when_changed(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.fonnte.com/validate' => function (HttpClientRequest $request) {
                if ($request['target'] === '6281299998888') {
                    return Http::response([
                        'status' => true,
                        'registered' => ['6281299998888'],
                        'not_registered' => [],
                    ], 200);
                }

                return Http::response([
                    'status' => true,
                    'registered' => [],
                    'not_registered' => [$request['target']],
                ], 200);
            },
        ]);

        $siswa = Siswa::create([
            'nisn' => '8301',
            'nama_lengkap' => 'Santri Lama',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'no_hp_ortu' => '6281111111111',
            'status' => 'aktif',
        ]);

        Sanctum::actingAs($this->admin);

        // 1. Edit nama tanpa mengubah nomor -> tidak memanggil Fonnte & berhasil disimpan
        $this->putJson("/api/siswa/{$siswa->id}", [
            'nisn' => '8301',
            'nama_lengkap' => 'Santri Lama Diperbarui',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'no_hp_ortu' => '081111111111',
            'status' => 'aktif',
        ])->assertOk();

        Http::assertNothingSent();

        // 2. Ubah nomor ke nomor tidak terdaftar -> ditolak 422 & nomor lama tetap aman
        $this->putJson("/api/siswa/{$siswa->id}", [
            'nisn' => '8301',
            'nama_lengkap' => 'Santri Lama Diperbarui',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'no_hp_ortu' => '089999999999',
            'status' => 'aktif',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['no_hp_ortu']);

        $this->assertSame('6281111111111', $siswa->fresh()->no_hp_ortu);

        // 3. Ubah nomor ke nomor baru yang terdaftar -> berhasil disimpan
        $this->putJson("/api/siswa/{$siswa->id}", [
            'nisn' => '8301',
            'nama_lengkap' => 'Santri Lama Diperbarui',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'no_hp_ortu' => '081299998888',
            'status' => 'aktif',
        ])->assertOk()
            ->assertJsonPath('data.no_hp_ortu', '6281299998888');
    }

    public function test_validate_number_respects_role_access_control(): void
    {
        Http::preventStrayRequests();

        // Unauthenticated -> 401
        $this->postJson('/api/wa/validate-number', ['phone' => '081234567890'])
            ->assertStatus(401);

        // Guru -> 403 Forbidden
        Sanctum::actingAs($this->guru);
        $this->postJson('/api/wa/validate-number', ['phone' => '081234567890'])
            ->assertStatus(403);

        Http::assertNothingSent();
    }
}
