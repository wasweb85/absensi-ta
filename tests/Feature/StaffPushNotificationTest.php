<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\Agenda;
use App\Models\HariLibur;
use App\Models\Kelas;
use App\Models\Pengaturan;
use App\Models\Siswa;
use App\Models\StaffPushSubscription;
use App\Models\User;
use App\Services\StaffPushNotificationService;
use App\Services\WebPushVapidService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffPushNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected string $sampleP256dh;

    protected string $sampleAuth;

    protected function setUp(): void
    {
        parent::setUp();

        $vapid = WebPushVapidService::generateVapidKeys();
        config()->set('services.webpush.public_key', $vapid['public_key']);
        config()->set('services.webpush.private_key', $vapid['private_key']);
        config()->set('services.webpush.subject', 'mailto:admin@tpq.test');
        config()->set('services.webpush.cron_secret', 'test-cron-secret-123');

        $subscriberKeys = WebPushVapidService::generateVapidKeys();
        $this->sampleP256dh = $subscriberKeys['public_key'];
        $this->sampleAuth = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }

    protected function createStaff(string $role, ?int $idKelas = null, string $genderBinaan = 'all'): User
    {
        static $seq = 1;
        $seq++;

        return User::create([
            'name' => ucfirst($role)." {$seq}",
            'username' => "{$role}_{$seq}",
            'email' => "{$role}_{$seq}@tpq.test",
            'password' => Hash::make('password123'),
            'role' => $role,
            'id_kelas' => $idKelas,
            'gender_binaan' => $genderBinaan,
        ]);
    }

    protected function registerSubscription(User $user, string $endpoint): StaffPushSubscription
    {
        return StaffPushSubscription::create([
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'public_key' => $this->sampleP256dh,
            'auth_token' => $this->sampleAuth,
            'user_agent' => 'PHPUnit',
            'is_active' => true,
        ]);
    }

    public function test_staff_can_subscribe_check_status_send_test_and_unsubscribe(): void
    {
        Http::fake([
            'https://push.example.test/*' => Http::response('', 201),
        ]);

        $guru = $this->createStaff('guru');
        Sanctum::actingAs($guru);

        $this->getJson('/api/staff-push/status')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.subscribed', false);

        $endpoint = 'https://push.example.test/sub/guru-1';

        $this->postJson('/api/staff-push/subscribe', [
            'endpoint' => $endpoint,
            'keys' => [
                'p256dh' => $this->sampleP256dh,
                'auth' => $this->sampleAuth,
            ],
        ])->assertOk()->assertJsonPath('data.subscribed', true);

        $this->getJson('/api/staff-push/status')
            ->assertOk()
            ->assertJsonPath('data.subscribed', true)
            ->assertJsonPath('data.subscription_count', 1);

        $this->postJson('/api/staff-push/test')
            ->assertOk()
            ->assertJsonPath('data.sent', 1);

        $this->postJson('/api/staff-push/unsubscribe', [
            'endpoint' => $endpoint,
        ])->assertOk();

        $this->getJson('/api/staff-push/status')
            ->assertOk()
            ->assertJsonPath('data.subscribed', false);
    }

    public function test_expired_subscription_is_deactivated_automatically(): void
    {
        Http::fake([
            'https://push.example.test/*' => Http::response('Gone', 410),
        ]);

        $guru = $this->createStaff('guru');
        $sub = $this->registerSubscription($guru, 'https://push.example.test/sub/expired');

        Sanctum::actingAs($guru);
        $this->postJson('/api/staff-push/test')->assertStatus(422);

        $this->assertFalse($sub->fresh()->is_active);
    }

    public function test_creating_agenda_and_holiday_notifies_other_subscribed_staff(): void
    {
        Http::fake([
            'https://push.example.test/*' => Http::response('', 201),
        ]);

        $sekretaris = $this->createStaff('sekretaris');
        $guru = $this->createStaff('guru');
        $kepala = $this->createStaff('kepala');

        $this->registerSubscription($sekretaris, 'https://push.example.test/sub/sekretaris');
        $this->registerSubscription($guru, 'https://push.example.test/sub/guru');
        $this->registerSubscription($kepala, 'https://push.example.test/sub/kepala');

        Sanctum::actingAs($sekretaris);

        $this->postJson('/api/agenda', [
            'tanggal' => '2026-12-25',
            'judul' => 'Rapat Evaluasi Ustadzah',
            'kategori' => 'Rapat',
            'keterangan' => 'Membahas jadwal ujian semester',
        ])->assertCreated();

        $this->postJson('/api/hari-libur', [
            'tanggal_mulai' => '2026-12-28',
            'tanggal_selesai' => '2026-12-29',
            'keterangan' => 'Libur Akhir Tahun',
        ])->assertCreated();

        // Sekretaris (penginput) tidak dikirimi; Guru & Kepala masing-masing terima 2 push (agenda + libur) = 4 request
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($req) => $req->url() === 'https://push.example.test/sub/sekretaris');
    }

    public function test_izin_sakit_notifies_only_matching_wali_jilid_by_class_and_gender(): void
    {
        Http::fake([
            'https://push.example.test/*' => Http::response('', 201),
        ]);

        $kelas1 = Kelas::create(['nama_kelas' => 'Jilid 1', 'warna_label' => '#10b981']);
        $kelas2 = Kelas::create(['nama_kelas' => 'Jilid 2', 'warna_label' => '#3b82f6']);

        $admin = $this->createStaff('admin');
        $guruPutriK1 = $this->createStaff('guru', $kelas1->id, 'P');
        $guruPutraK1 = $this->createStaff('guru', $kelas1->id, 'L');
        $guruPutriK2 = $this->createStaff('guru', $kelas2->id, 'P');

        $this->registerSubscription($guruPutriK1, 'https://push.example.test/sub/k1-putri');
        $this->registerSubscription($guruPutraK1, 'https://push.example.test/sub/k1-putra');
        $this->registerSubscription($guruPutriK2, 'https://push.example.test/sub/k2-putri');

        $santriPutri = Siswa::create([
            'nisn' => '20260001',
            'nama_lengkap' => 'Aisyah Putri',
            'jenis_kelamin' => 'P',
            'id_kelas' => $kelas1->id,
            'nama_ortu' => 'Wali Aisyah',
            'no_hp_ortu' => '6281234567801',
            'status' => 'aktif',
        ]);

        $today = Carbon::now('Asia/Jakarta')->format('Y-m-d');
        Sanctum::actingAs($admin);

        $this->postJson('/api/absensi/status', [
            'id_siswa' => $santriPutri->id,
            'tanggal' => $today,
            'status' => 'Sakit',
            'keterangan' => 'Demam',
        ])->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req->url() === 'https://push.example.test/sub/k1-putri');
    }

    public function test_cron_endpoint_enforces_secret_and_dispatches_reminder_unscanned_and_h1_idempotently(): void
    {
        Http::fake([
            'https://push.example.test/*' => Http::response('', 201),
        ]);

        // Unauthorized cron call rejected
        $this->getJson('/api/cron/staff-push')->assertStatus(401);
        $this->getJson('/api/cron/staff-push?token=wrong-token')->assertStatus(401);

        // Authorized cron call returns 200
        $this->withHeader('X-Cron-Secret', 'test-cron-secret-123')
            ->getJson('/api/cron/staff-push')
            ->assertOk()
            ->assertJsonPath('success', true);

        // Setup data for deterministic schedule test on Monday 2026-12-21
        Pengaturan::setValue('jam_masuk', '15:00');
        Pengaturan::setValue('jam_pulang', '17:00');
        Pengaturan::setValue('hari_aktif', 'Senin,Selasa,Rabu,Kamis,Jumat,Sabtu');
        Pengaturan::setValue('staff_push_aktif', '1');
        Pengaturan::setValue('staff_push_reminder_menit', '15');
        Pengaturan::setValue('staff_push_unscanned_menit', '30');
        Pengaturan::setValue('staff_push_h1_aktif', '1');
        Pengaturan::setValue('staff_push_h1_jam', '19:00');

        $kelas = Kelas::create(['nama_kelas' => 'Jilid 1', 'warna_label' => '#10b981']);
        $guru = $this->createStaff('guru', $kelas->id, 'P');
        $guruNonWali = $this->createStaff('guru');
        $kepala = $this->createStaff('kepala');
        $this->registerSubscription($guru, 'https://push.example.test/sub/guru-cron');
        $this->registerSubscription($guruNonWali, 'https://push.example.test/sub/guru-non-wali-cron');
        $this->registerSubscription($kepala, 'https://push.example.test/sub/kepala-cron');

        $s1 = Siswa::create([
            'nisn' => '20260011',
            'nama_lengkap' => 'Santri Hadir',
            'jenis_kelamin' => 'P',
            'id_kelas' => $kelas->id,
            'status' => 'aktif',
        ]);
        Siswa::create([
            'nisn' => '20260012',
            'nama_lengkap' => 'Santri Belum Scan',
            'jenis_kelamin' => 'P',
            'id_kelas' => $kelas->id,
            'status' => 'aktif',
        ]);

        Absensi::create([
            'id_siswa' => $s1->id,
            'tanggal' => '2026-12-21',
            'status' => 'Hadir',
            'waktu_masuk' => '15:02:00',
        ]);

        Agenda::create([
            'tanggal' => '2026-12-22',
            'tanggal_selesai' => '2026-12-22',
            'judul' => 'Rapat Persiapan Ujian',
            'kategori' => 'Rapat',
        ]);

        HariLibur::create([
            'tanggal_mulai' => '2026-12-22',
            'tanggal_selesai' => '2026-12-22',
            'keterangan' => 'Libur Khusus',
        ]);

        /** @var StaffPushNotificationService $service */
        $service = app(StaffPushNotificationService::class);

        // 1. 14:45 WIB (15 menit sebelum jam_masuk 15:00) -> kirim pengingat ke semua guru & staf tanpa syarat id_kelas (3)
        $resReminder1 = $service->runScheduledDispatches(Carbon::create(2026, 12, 21, 14, 45, 0, 'Asia/Jakarta'));
        $this->assertTrue($resReminder1['reminder']['triggered']);
        $this->assertSame(3, $resReminder1['reminder']['sent']);

        // Panggil ulang 14:50 -> idempotent, tidak kirim lagi
        $resReminder2 = $service->runScheduledDispatches(Carbon::create(2026, 12, 21, 14, 50, 0, 'Asia/Jakarta'));
        $this->assertFalse($resReminder2['reminder']['triggered']);

        // 2. 15:30 WIB (30 menit setelah jam_masuk 15:00) -> kirim ringkasan belum presensi ke guru (1)
        $resUnscanned1 = $service->runScheduledDispatches(Carbon::create(2026, 12, 21, 15, 30, 0, 'Asia/Jakarta'));
        $this->assertTrue($resUnscanned1['unscanned']['triggered']);
        $this->assertSame(1, $resUnscanned1['unscanned']['sent']);

        // Panggil ulang 15:40 -> idempotent, tidak kirim lagi
        $resUnscanned2 = $service->runScheduledDispatches(Carbon::create(2026, 12, 21, 15, 40, 0, 'Asia/Jakarta'));
        $this->assertFalse($resUnscanned2['unscanned']['triggered']);

        // 3. 19:00 WIB -> kirim pengingat H-1 Agenda & H-1 Libur ke semua staf (3 + 3 = 6)
        $resH1First = $service->runScheduledDispatches(Carbon::create(2026, 12, 21, 19, 5, 0, 'Asia/Jakarta'));
        $this->assertSame(1, $resH1First['h1_agenda']['triggered']);
        $this->assertSame(3, $resH1First['h1_agenda']['sent']);
        $this->assertSame(1, $resH1First['h1_libur']['triggered']);
        $this->assertSame(3, $resH1First['h1_libur']['sent']);

        // Panggil ulang 19:30 -> idempotent, tidak kirim lagi
        $resH1Second = $service->runScheduledDispatches(Carbon::create(2026, 12, 21, 19, 30, 0, 'Asia/Jakarta'));
        $this->assertSame(0, $resH1Second['h1_agenda']['triggered']);
        $this->assertSame(0, $resH1Second['h1_libur']['triggered']);

        // 4. Pada hari libur (2026-12-22 adalah HariLibur) -> operasional reminder & unscanned otomatis skip!
        $resHoliday = $service->runScheduledDispatches(Carbon::create(2026, 12, 22, 14, 45, 0, 'Asia/Jakarta'));
        $this->assertFalse($resHoliday['is_operational_day']);
        $this->assertFalse($resHoliday['reminder']['triggered']);
    }
}
