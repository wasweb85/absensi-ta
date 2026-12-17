<?php

namespace Tests\Feature;

use App\Models\Kelas;
use App\Models\PembayaranSpp;
use App\Models\Siswa;
use App\Models\TagihanSpp;
use App\Models\User;
use App\Services\CheckSppArrears;
use App\Services\SppBillingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SppTanggalMasukTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Kelas $kelas;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 10, 10, 0, 0, 'Asia/Jakarta'));

        $this->admin = User::create([
            'name' => 'Admin Tanggal Masuk',
            'username' => 'admin_tgl_masuk',
            'email' => 'admin_tgl_masuk@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $this->kelas = Kelas::create([
            'nama_kelas' => 'JILID 1',
            'nominal_spp' => 15000,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_billing_generation_and_arrears_respect_tanggal_masuk_and_null_fallback(): void
    {
        $santriBaru = Siswa::create([
            'nisn' => '7001',
            'nama_lengkap' => 'Santri Masuk November',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'status' => 'aktif',
            'tanggal_masuk' => '2026-11-10',
        ]);

        $santriLamaNull = Siswa::create([
            'nisn' => '7002',
            'nama_lengkap' => 'Santri Awal Tahun',
            'jenis_kelamin' => 'P',
            'id_kelas' => $this->kelas->id,
            'status' => 'aktif',
            'tanggal_masuk' => null,
        ]);

        $service = app(SppBillingService::class);

        // 1. sinkronkanTagihanSemester Jul–Des 2026: santriBaru hanya 2 bulan (Nov–Des), santriLamaNull 6 bulan (Jul–Des)
        $syncRes = $service->sinkronkanTagihanSemester(7, 2026, 12, 2026);
        $this->assertSame(8, $syncRes['created']);

        $this->assertSame(2, TagihanSpp::where('id_siswa', $santriBaru->id)->count());
        $this->assertEquals([11, 12], TagihanSpp::where('id_siswa', $santriBaru->id)->orderBy('bulan')->pluck('bulan')->all());
        $this->assertSame(6, TagihanSpp::where('id_siswa', $santriLamaNull->id)->count());

        // 2. generateTagihanBulanan untuk September 2026 tidak membuat tagihan untuk santriBaru
        TagihanSpp::where('id_siswa', $santriLamaNull->id)->where('bulan', 9)->forceDelete();
        $genSept = $service->generateTagihanBulanan(9, 2026);
        $this->assertSame(1, $genSept['created']);
        $this->assertSame(1, $genSept['skipped']);
        $this->assertDatabaseMissing('tagihan_spp', [
            'id_siswa' => $santriBaru->id,
            'bulan' => 9,
            'tahun' => 2026,
        ]);

        // 3. Meski ada tagihan pre-entry tertinggal di DB, semua perhitungan tunggakan mengabaikannya
        TagihanSpp::create([
            'id_siswa' => $santriBaru->id,
            'bulan' => 8,
            'tahun' => 2026,
            'tahun_ajaran' => '2026/2027',
            'nominal_tagihan' => 15000,
            'status' => 'belum_lunas',
        ]);

        $tunggakanBaru = $service->hitungTunggakanSantri($santriBaru->id, 12, 2026);
        $this->assertSame(2, $tunggakanBaru['total_bulan']);
        $this->assertSame(30000.0, $tunggakanBaru['total_tunggakan']);

        $tunggakanLama = $service->hitungTunggakanSantri($santriLamaNull->id, 12, 2026);
        $this->assertSame(6, $tunggakanLama['total_bulan']);
        $this->assertSame(90000.0, $tunggakanLama['total_tunggakan']);

        // 4. getRekapTunggakanSantri & getDashboardFinansial
        $rekap = $service->getRekapTunggakanSantri(null, 12, 2026);
        $this->assertSame(2, $rekap['summary']['total_santri_menunggak']);
        $this->assertSame(120000.0, (float) $rekap['summary']['total_nominal_tunggakan']);

        $byId = collect($rekap['santri'])->keyBy('id_siswa');
        $this->assertSame(2, $byId[$santriBaru->id]['total_bulan']);
        $this->assertSame('2026-11-10', $byId[$santriBaru->id]['tanggal_masuk']);
        $this->assertSame(6, $byId[$santriLamaNull->id]['total_bulan']);
        $this->assertNull($byId[$santriLamaNull->id]['tanggal_masuk']);

        $dashboard = $service->getDashboardFinansial(12, 2026);
        $this->assertSame(120000.0, (float) $dashboard['total_tunggakan_aktif']);
        $this->assertSame(2, $dashboard['santri_belum_lunas']);
        $this->assertSame(2, $dashboard['santri_menunggak_2_bulan']);

        // Dashboard di bulan September tidak menghitung santriBaru sebagai penunggak bulan September
        $dashboardSept = $service->getDashboardFinansial(9, 2026);
        $this->assertSame(1, $dashboardSept['santri_belum_lunas']);
        $this->assertSame(45000.0, (float) $dashboardSept['total_tunggakan_aktif']);

        // 5. CheckSppArrears (Chatbot)
        $arrearsInfo = app(CheckSppArrears::class)->inspectStudentArrears($santriBaru);
        $this->assertSame(2, $arrearsInfo['total_bulan']);
        $this->assertSame(30000.0, $arrearsInfo['total_tunggakan']);
    }

    public function test_santri_with_tanggal_masuk_before_academic_year_starts_from_july(): void
    {
        $santriLamaBertanggal = Siswa::create([
            'nisn' => '7003',
            'nama_lengkap' => 'Santri Tahun Lalu',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'status' => 'aktif',
            'tanggal_masuk' => '2025-08-01',
        ]);

        $service = app(SppBillingService::class);
        $service->sinkronkanTagihanSemester(7, 2026, 12, 2026);

        $tunggakan = $service->hitungTunggakanSantri($santriLamaBertanggal->id, 12, 2026);
        $this->assertSame(6, $tunggakan['total_bulan']);
        $this->assertSame('Juli 2026', $tunggakan['daftar_tunggakan'][0]['label']);
    }

    public function test_updating_siswa_tanggal_masuk_cleans_unpaid_bills_preserves_paid_and_regenerates_when_cleared(): void
    {
        Sanctum::actingAs($this->admin);

        $santri = Siswa::create([
            'nisn' => '7004',
            'nama_lengkap' => 'Santri Koreksi Tanggal',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'status' => 'aktif',
            'tanggal_masuk' => null,
        ]);

        $service = app(SppBillingService::class);
        $service->sinkronkanTagihanSemester(7, 2026, 12, 2026);

        // Bayar lunas bulan Juli 2026 (harus tetap dipertahankan meski tanggal_masuk diset November)
        $tagihanJuli = TagihanSpp::where('id_siswa', $santri->id)->where('bulan', 7)->firstOrFail();
        $tagihanJuli->update(['status' => 'lunas']);
        PembayaranSpp::create([
            'id_tagihan' => $tagihanJuli->id,
            'id_siswa' => $santri->id,
            'nomor_kuitansi' => 'KW-202607-0001',
            'tanggal_bayar' => '2026-07-10 10:00:00',
            'jumlah_bayar' => 15000,
            'metode_pembayaran' => 'Tunai',
            'id_petugas' => $this->admin->id,
            'status_transaksi' => 'valid',
        ]);

        // Set tanggal_masuk = 2026-11-10 via PUT /api/siswa/{id}
        $this->putJson("/api/siswa/{$santri->id}", [
            'nisn' => '7004',
            'nama_lengkap' => 'Santri Koreksi Tanggal',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'status' => 'aktif',
            'tanggal_masuk' => '2026-11-10',
        ])->assertStatus(200)
            ->assertJsonPath('data.tanggal_masuk', '2026-11-10');

        // Tagihan unpaid Agu–Okt terhapus permanen, Juli (lunas) & Nov–Des tetap ada
        $this->assertEquals([7, 11, 12], TagihanSpp::withTrashed()->where('id_siswa', $santri->id)->orderBy('bulan')->pluck('bulan')->all());

        // Kosongkan tanggal_masuk kembali ke null -> Agu–Okt dibuat ulang tanpa bentrok unique index
        $this->putJson("/api/siswa/{$santri->id}", [
            'nisn' => '7004',
            'nama_lengkap' => 'Santri Koreksi Tanggal',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'status' => 'aktif',
            'tanggal_masuk' => '',
        ])->assertStatus(200)
            ->assertJsonPath('data.tanggal_masuk', null);

        $this->assertEquals([7, 8, 9, 10, 11, 12], TagihanSpp::where('id_siswa', $santri->id)->orderBy('bulan')->pluck('bulan')->all());
    }

    public function test_store_siswa_with_tanggal_masuk_and_input_cepat_do_not_bill_pre_entry_months(): void
    {
        Sanctum::actingAs($this->admin);

        // Santri existing sudah punya tagihan Jul–Des 2026
        $existing = Siswa::create([
            'nisn' => '7005',
            'nama_lengkap' => 'Santri Existing',
            'jenis_kelamin' => 'L',
            'id_kelas' => $this->kelas->id,
            'status' => 'aktif',
        ]);
        app(SppBillingService::class)->sinkronkanTagihanSemester(7, 2026, 12, 2026);

        // Tambah santri baru masuk bulan November 2026 (format YYYY-MM maupun YYYY-MM-01) -> hanya dibuatkan tagihan Nov & Des
        $res = $this->postJson('/api/siswa', [
            'nisn' => '7006',
            'nama_lengkap' => 'Santri Daftar November',
            'jenis_kelamin' => 'P',
            'id_kelas' => $this->kelas->id,
            'status' => 'aktif',
            'tanggal_masuk' => '2026-11',
        ])->assertStatus(201)
            ->assertJsonPath('data.tanggal_masuk', '2026-11-01');

        $newId = (int) $res->json('data.id');
        $this->assertEquals([11, 12], TagihanSpp::where('id_siswa', $newId)->orderBy('bulan')->pluck('bulan')->all());

        // Input cepat untuk September 2026 pada kelas yang sama tidak boleh membuat tagihan September bagi santri baru
        $this->postJson('/api/spp/input-cepat', [
            'bulan' => 9,
            'tahun' => 2026,
            'id_kelas' => $this->kelas->id,
            'items' => [
                [
                    'id_siswa' => $existing->id,
                    'nominal' => 15000,
                    'metode' => 'Tunai',
                ],
            ],
        ])->assertStatus(200);

        $this->assertDatabaseMissing('tagihan_spp', [
            'id_siswa' => $newId,
            'bulan' => 9,
            'tahun' => 2026,
        ]);
    }
}
