<?php

namespace App\Services;

use App\Models\Absensi;
use App\Models\Agenda;
use App\Models\HariLibur;
use App\Models\Pengaturan;
use App\Models\Siswa;
use App\Models\StaffPushDispatchLog;
use App\Models\StaffPushSubscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class StaffPushNotificationService
{
    /**
     * Role staf yang dapat menerima push broadcast umum (Agenda & Hari Libur).
     *
     * @var array<int, string>
     */
    public const STAFF_ROLES = ['guru', 'bendahara', 'kepala', 'sekretaris'];

    /**
     * Role pengajar / wali jilid yang menerima notifikasi operasional presensi jilid.
     *
     * @var array<int, string>
     */
    public const WALI_JILID_ROLES = ['guru', 'bendahara'];

    public function __construct(
        protected WebPushVapidService $vapidService
    ) {}

    public function isConfigured(): bool
    {
        return $this->vapidService->isConfigured();
    }

    public function getPublicKey(): string
    {
        return $this->vapidService->getPublicKey();
    }

    /**
     * Mengambil konfigurasi jadwal push staf dari tabel Pengaturan dengan fallback aman.
     *
     * @return array{
     *     aktif: bool,
     *     reminder_menit: int,
     *     unscanned_menit: int,
     *     h1_aktif: bool,
     *     h1_jam: string,
     *     jam_masuk: string,
     *     jam_pulang: string,
     *     hari_aktif: array<int, string>,
     *     nama_instansi: string
     * }
     */
    public function getScheduleSettings(): array
    {
        $hariAktifStr = Pengaturan::getValue('hari_aktif', 'Senin,Selasa,Rabu,Kamis,Jumat,Sabtu');
        $hariAktif = array_values(array_filter(array_map(
            static fn (string $day): string => strtolower(trim($day)),
            explode(',', (string) $hariAktifStr)
        )));

        $reminderMenit = max(0, min(180, (int) Pengaturan::getValue('staff_push_reminder_menit', '15')));
        $unscannedMenit = max(5, min(180, (int) Pengaturan::getValue('staff_push_unscanned_menit', '30')));
        $h1Jam = $this->normalizeTime((string) Pengaturan::getValue('staff_push_h1_jam', '19:00'), '19:00');
        $jamMasuk = $this->normalizeTime((string) Pengaturan::getValue('jam_masuk', '15:00'), '15:00');
        $jamPulang = $this->normalizeTime((string) Pengaturan::getValue('jam_pulang', '17:00'), '17:00');
        $namaInstansi = trim((string) Pengaturan::getValue('nama_instansi', "TPQ Nurul Mun'im")) ?: "TPQ Nurul Mun'im";

        return [
            'aktif' => Pengaturan::getValue('staff_push_aktif', '1') === '1',
            'reminder_menit' => $reminderMenit,
            'unscanned_menit' => $unscannedMenit,
            'h1_aktif' => Pengaturan::getValue('staff_push_h1_aktif', '1') === '1',
            'h1_jam' => $h1Jam,
            'jam_masuk' => $jamMasuk,
            'jam_pulang' => $jamPulang,
            'hari_aktif' => $hariAktif,
            'nama_instansi' => $namaInstansi,
        ];
    }

    /**
     * Broadcast realtime saat Agenda baru ditambahkan oleh Admin/Sekretaris.
     *
     * @return array{sent: int, failed: int}
     */
    public function notifyAgendaCreated(Agenda $agenda, ?int $excludeUserId = null): array
    {
        if (! $this->canDispatch()) {
            return ['sent' => 0, 'failed' => 0];
        }

        $dateLabel = $this->formatDateRange($agenda->tanggal, $agenda->tanggal_selesai);
        $kategori = $agenda->kategori ? " ({$agenda->kategori})" : '';
        $body = "{$agenda->judul}{$kategori} — {$dateLabel}";
        if (! empty($agenda->keterangan)) {
            $body .= '. '.mb_substr(trim((string) $agenda->keterangan), 0, 90);
        }

        $subscriptions = $this->getActiveSubscriptionsByRoles(self::STAFF_ROLES, $excludeUserId);

        return $this->sendBatch($subscriptions, [
            'title' => "Agenda Baru • {$this->getNamaInstansi()}",
            'body' => $body,
            'url' => '/absensi/agenda-libur',
            'tag' => "staff-agenda-{$agenda->id}",
        ]);
    }

    /**
     * Broadcast realtime saat Hari Libur baru ditambahkan oleh Admin/Sekretaris.
     *
     * @return array{sent: int, failed: int}
     */
    public function notifyLiburCreated(HariLibur $libur, ?int $excludeUserId = null): array
    {
        if (! $this->canDispatch()) {
            return ['sent' => 0, 'failed' => 0];
        }

        $dateLabel = $this->formatDateRange($libur->tanggal_mulai, $libur->tanggal_selesai);
        $keterangan = trim((string) ($libur->keterangan ?: 'Hari Libur TPQ'));

        $subscriptions = $this->getActiveSubscriptionsByRoles(self::STAFF_ROLES, $excludeUserId);

        return $this->sendBatch($subscriptions, [
            'title' => "Info Hari Libur • {$this->getNamaInstansi()}",
            'body' => "{$keterangan} ({$dateLabel}).",
            'url' => '/absensi/agenda-libur',
            'tag' => "staff-libur-{$libur->id}",
        ]);
    }

    /**
     * Notifikasi realtime ke wali jilid terkait saat santri ditandai Izin atau Sakit.
     *
     * @return array{sent: int, failed: int}
     */
    public function notifySantriIzinSakit(
        Siswa $siswa,
        string $status,
        string $tanggal,
        ?string $keterangan = null,
        ?int $excludeUserId = null
    ): array {
        if (! $this->canDispatch() || ! in_array($status, ['Izin', 'Sakit'], true)) {
            return ['sent' => 0, 'failed' => 0];
        }

        if (! $siswa->id_kelas) {
            return ['sent' => 0, 'failed' => 0];
        }

        $waliUserIds = User::query()
            ->whereIn('role', self::WALI_JILID_ROLES)
            ->where('id_kelas', $siswa->id_kelas)
            ->when($excludeUserId !== null, fn ($q) => $q->where('id', '!=', $excludeUserId))
            ->get(['id', 'gender_binaan'])
            ->filter(function (User $u) use ($siswa): bool {
                $gb = $u->gender_binaan;
                if (! in_array($gb, ['L', 'P'], true)) {
                    return true;
                }

                return $siswa->jenis_kelamin === $gb;
            })
            ->pluck('id')
            ->all();

        if ($waliUserIds === []) {
            return ['sent' => 0, 'failed' => 0];
        }

        $subscriptions = StaffPushSubscription::query()
            ->whereIn('user_id', $waliUserIds)
            ->where('is_active', true)
            ->get();

        $kelasLabel = $siswa->kelas?->nama_kelas ?: 'Jilid Binaan';
        $noteSuffix = ($keterangan && $keterangan !== '-') ? " — {$keterangan}" : '';
        $dateLabel = Carbon::parse($tanggal)->locale('id')->translatedFormat('d M Y');

        return $this->sendBatch($subscriptions, [
            'title' => "Santri {$status} • {$kelasLabel}",
            'body' => "{$siswa->nama_lengkap} tercatat {$status} pada {$dateLabel}{$noteSuffix}.",
            'url' => '/absensi/monitoring',
            'tag' => "staff-izin-{$siswa->id}-{$tanggal}",
        ]);
    }

    /**
     * Kirim notifikasi tes ke perangkat aktif milik pengguna yang sedang login.
     *
     * @return array{sent: int, failed: int, total_devices: int, message: string}
     */
    public function sendTestToUser(User $user): array
    {
        if (! $this->isConfigured()) {
            return [
                'sent' => 0,
                'failed' => 0,
                'total_devices' => 0,
                'message' => 'Kunci VAPID belum dikonfigurasi di server.',
            ];
        }

        $subscriptions = StaffPushSubscription::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get();

        if ($subscriptions->isEmpty()) {
            return [
                'sent' => 0,
                'failed' => 0,
                'total_devices' => 0,
                'message' => 'Belum ada perangkat aktif yang terdaftar untuk notifikasi.',
            ];
        }

        $result = $this->sendBatch($subscriptions, [
            'title' => $this->getNamaInstansi(),
            'body' => "Halo {$user->name}, notifikasi push PWA sudah aktif di perangkat ini.",
            'url' => '/dashboard',
            'tag' => "staff-test-{$user->id}",
        ]);

        return [
            'sent' => $result['sent'],
            'failed' => $result['failed'],
            'total_devices' => $subscriptions->count(),
            'message' => $result['sent'] > 0
                ? 'Notifikasi tes berhasil dikirim ke perangkat Anda.'
                : 'Gagal mengirim notifikasi tes ke push service.'.(! empty($result['last_error']) ? ' Detail: '.mb_substr((string) $result['last_error'], 0, 300) : ''),
        ];
    }

    /**
     * Menjalankan seluruh notifikasi terjadwal (dipanggil oleh Cron endpoint / Artisan).
     * Idempotent melalui `staff_push_dispatch_logs`.
     *
     * @return array<string, mixed>
     */
    public function runScheduledDispatches(?Carbon $now = null): array
    {
        $nowWib = ($now ? $now->copy() : Carbon::now('Asia/Jakarta'))->setTimezone('Asia/Jakarta');
        $settings = $this->getScheduleSettings();

        $report = [
            'timestamp_wib' => $nowWib->format('Y-m-d H:i:s'),
            'configured' => $this->isConfigured(),
            'schedule_enabled' => $settings['aktif'],
            'is_operational_day' => false,
            'reminder' => ['triggered' => false, 'sent' => 0, 'failed' => 0],
            'unscanned' => ['triggered' => false, 'sent' => 0, 'failed' => 0],
            'h1_agenda' => ['triggered' => 0, 'sent' => 0, 'failed' => 0],
            'h1_libur' => ['triggered' => 0, 'sent' => 0, 'failed' => 0],
        ];

        if (! $this->canDispatch() || ! $settings['aktif']) {
            return $report;
        }

        $todayStr = $nowWib->format('Y-m-d');
        $isOperationalDay = $this->isOperationalDay($nowWib, $settings['hari_aktif']);
        $report['is_operational_day'] = $isOperationalDay;

        // 1. Notifikasi Operasional Harian (hanya pada hari belajar aktif & bukan hari libur)
        if ($isOperationalDay) {
            $jamMasukCarbon = Carbon::createFromFormat('Y-m-d H:i', "{$todayStr} {$settings['jam_masuk']}", 'Asia/Jakarta');
            $jamPulangCarbon = Carbon::createFromFormat('Y-m-d H:i', "{$todayStr} {$settings['jam_pulang']}", 'Asia/Jakarta');

            // 1A. Pengingat sebelum jam masuk
            $reminderStart = $jamMasukCarbon->copy()->subMinutes($settings['reminder_menit']);
            $reminderEnd = $jamMasukCarbon->copy()->addMinutes(5);
            if ($nowWib->betweenIncluded($reminderStart, $reminderEnd)) {
                $report['reminder'] = $this->dispatchScheduleReminder($todayStr, $settings);
            }

            // 1B. Ringkasan santri belum presensi setelah jam masuk
            $unscannedStart = $jamMasukCarbon->copy()->addMinutes($settings['unscanned_menit']);
            $unscannedEnd = $jamPulangCarbon->greaterThan($unscannedStart)
                ? $jamPulangCarbon
                : $unscannedStart->copy()->addMinutes(60);

            if ($nowWib->betweenIncluded($unscannedStart, $unscannedEnd)) {
                $report['unscanned'] = $this->dispatchUnscannedSummary($todayStr, $settings);
            }
        }

        // 2. Pengingat H-1 Agenda & Hari Libur (tetap berjalan walau hari ini libur, mis. Minggu malam untuk Senin)
        if ($settings['h1_aktif']) {
            $h1Start = Carbon::createFromFormat('Y-m-d H:i', "{$todayStr} {$settings['h1_jam']}", 'Asia/Jakarta');
            if ($nowWib->greaterThanOrEqualTo($h1Start)) {
                $tomorrowStr = $nowWib->copy()->addDay()->format('Y-m-d');
                $report['h1_agenda'] = $this->dispatchH1Agendas($tomorrowStr, $settings);
                $report['h1_libur'] = $this->dispatchH1Holidays($tomorrowStr, $settings);
            }
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{triggered: bool, sent: int, failed: int}
     */
    protected function dispatchScheduleReminder(string $todayStr, array $settings): array
    {
        $dispatchKey = "reminder:{$todayStr}";
        $log = $this->claimDispatch($dispatchKey, 'reminder', ['jam_masuk' => $settings['jam_masuk']]);
        if (! $log) {
            return ['triggered' => false, 'sent' => 0, 'failed' => 0];
        }

        $waliUserIds = User::query()
            ->whereIn('role', self::WALI_JILID_ROLES)
            ->whereNotNull('id_kelas')
            ->pluck('id')
            ->all();

        if ($waliUserIds === []) {
            return ['triggered' => true, 'sent' => 0, 'failed' => 0];
        }

        $subscriptions = StaffPushSubscription::query()
            ->whereIn('user_id', $waliUserIds)
            ->where('is_active', true)
            ->get();

        $result = $this->sendBatch($subscriptions, [
            'title' => "Pengingat Jadwal Mengaji • {$settings['nama_instansi']}",
            'body' => "Presensi dimulai pukul {$settings['jam_masuk']} WIB. Ketuk untuk membuka Scanner QR.",
            'url' => '/absensi/scanner',
            'tag' => "staff-reminder-{$todayStr}",
        ]);

        $log->update([
            'sent_count' => $result['sent'],
            'failed_count' => $result['failed'],
        ]);

        return ['triggered' => true, 'sent' => $result['sent'], 'failed' => $result['failed']];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{triggered: bool, sent: int, failed: int}
     */
    protected function dispatchUnscannedSummary(string $todayStr, array $settings): array
    {
        $dispatchKey = "unscanned:{$todayStr}";
        $log = $this->claimDispatch($dispatchKey, 'unscanned', ['tanggal' => $todayStr]);
        if (! $log) {
            return ['triggered' => false, 'sent' => 0, 'failed' => 0];
        }

        $waliUsers = User::query()
            ->with('kelas:id,nama_kelas')
            ->whereIn('role', self::WALI_JILID_ROLES)
            ->whereNotNull('id_kelas')
            ->get(['id', 'name', 'role', 'id_kelas', 'gender_binaan']);

        if ($waliUsers->isEmpty()) {
            return ['triggered' => true, 'sent' => 0, 'failed' => 0];
        }

        $subscriptionsByUser = StaffPushSubscription::query()
            ->whereIn('user_id', $waliUsers->pluck('id')->all())
            ->where('is_active', true)
            ->get()
            ->groupBy('user_id');

        if ($subscriptionsByUser->isEmpty()) {
            return ['triggered' => true, 'sent' => 0, 'failed' => 0];
        }

        $kelasIds = $waliUsers->pluck('id_kelas')->filter()->unique()->values()->all();
        $activeSiswa = Siswa::query()
            ->where('status', 'aktif')
            ->whereIn('id_kelas', $kelasIds)
            ->get(['id', 'id_kelas', 'jenis_kelamin']);

        $scannedSiswaIds = Absensi::query()
            ->whereDate('tanggal', $todayStr)
            ->whereIn('id_siswa', $activeSiswa->pluck('id')->all())
            ->pluck('id_siswa')
            ->flip();

        $totalSent = 0;
        $totalFailed = 0;

        foreach ($waliUsers as $wali) {
            $userSubs = $subscriptionsByUser->get($wali->id);
            if (! $userSubs || $userSubs->isEmpty()) {
                continue;
            }

            $unscannedCount = $activeSiswa->filter(function (Siswa $s) use ($wali, $scannedSiswaIds): bool {
                if ((int) $s->id_kelas !== (int) $wali->id_kelas) {
                    return false;
                }
                if (in_array($wali->gender_binaan, ['L', 'P'], true) && $s->jenis_kelamin !== $wali->gender_binaan) {
                    return false;
                }

                return ! $scannedSiswaIds->has($s->id);
            })->count();

            if ($unscannedCount <= 0) {
                continue;
            }

            $kelasName = $wali->kelas?->nama_kelas ?: 'Jilid Binaan';
            $genderLabel = $wali->gender_binaan === 'L' ? ' Putra' : ($wali->gender_binaan === 'P' ? ' Putri' : '');
            $fullKelas = (str_contains(strtolower($kelasName), 'putra') || str_contains(strtolower($kelasName), 'putri'))
                ? $kelasName
                : $kelasName.$genderLabel;

            $res = $this->sendBatch($userSubs, [
                'title' => "Belum Presensi • {$fullKelas}",
                'body' => "Ada {$unscannedCount} santri {$fullKelas} belum presensi hari ini. Ketuk untuk cek Monitoring.",
                'url' => '/absensi/monitoring',
                'tag' => "staff-unscanned-{$todayStr}-{$wali->id}",
            ]);

            $totalSent += $res['sent'];
            $totalFailed += $res['failed'];
        }

        $log->update([
            'sent_count' => $totalSent,
            'failed_count' => $totalFailed,
        ]);

        return ['triggered' => true, 'sent' => $totalSent, 'failed' => $totalFailed];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{triggered: int, sent: int, failed: int}
     */
    protected function dispatchH1Agendas(string $tomorrowStr, array $settings): array
    {
        $agendas = Agenda::query()
            ->whereDate('tanggal', $tomorrowStr)
            ->get();

        if ($agendas->isEmpty()) {
            return ['triggered' => 0, 'sent' => 0, 'failed' => 0];
        }

        $subscriptions = $this->getActiveSubscriptionsByRoles(self::STAFF_ROLES);
        $triggered = 0;
        $sent = 0;
        $failed = 0;

        foreach ($agendas as $agenda) {
            $dispatchKey = "agenda_h1:{$agenda->id}";
            $log = $this->claimDispatch($dispatchKey, 'agenda_h1', ['agenda_id' => $agenda->id, 'tanggal' => $tomorrowStr]);
            if (! $log) {
                continue;
            }

            $triggered++;
            $dateLabel = $this->formatDateRange($agenda->tanggal, $agenda->tanggal_selesai);
            $body = "{$agenda->judul} ({$dateLabel}).";
            if (! empty($agenda->keterangan)) {
                $body .= ' '.mb_substr(trim((string) $agenda->keterangan), 0, 90);
            }

            $res = $this->sendBatch($subscriptions, [
                'title' => "Pengingat Besok • {$settings['nama_instansi']}",
                'body' => $body,
                'url' => '/absensi/agenda-libur',
                'tag' => "staff-agenda-h1-{$agenda->id}",
            ]);

            $log->update(['sent_count' => $res['sent'], 'failed_count' => $res['failed']]);
            $sent += $res['sent'];
            $failed += $res['failed'];
        }

        return ['triggered' => $triggered, 'sent' => $sent, 'failed' => $failed];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{triggered: int, sent: int, failed: int}
     */
    protected function dispatchH1Holidays(string $tomorrowStr, array $settings): array
    {
        $holidays = HariLibur::query()
            ->whereDate('tanggal_mulai', $tomorrowStr)
            ->get();

        if ($holidays->isEmpty()) {
            return ['triggered' => 0, 'sent' => 0, 'failed' => 0];
        }

        $subscriptions = $this->getActiveSubscriptionsByRoles(self::STAFF_ROLES);
        $triggered = 0;
        $sent = 0;
        $failed = 0;

        foreach ($holidays as $libur) {
            $dispatchKey = "libur_h1:{$libur->id}";
            $log = $this->claimDispatch($dispatchKey, 'libur_h1', ['libur_id' => $libur->id, 'tanggal' => $tomorrowStr]);
            if (! $log) {
                continue;
            }

            $triggered++;
            $dateLabel = $this->formatDateRange($libur->tanggal_mulai, $libur->tanggal_selesai);
            $keterangan = trim((string) ($libur->keterangan ?: 'Hari Libur TPQ'));

            $res = $this->sendBatch($subscriptions, [
                'title' => "Pengingat Besok Libur • {$settings['nama_instansi']}",
                'body' => "{$keterangan} ({$dateLabel}).",
                'url' => '/absensi/agenda-libur',
                'tag' => "staff-libur-h1-{$libur->id}",
            ]);

            $log->update(['sent_count' => $res['sent'], 'failed_count' => $res['failed']]);
            $sent += $res['sent'];
            $failed += $res['failed'];
        }

        return ['triggered' => $triggered, 'sent' => $sent, 'failed' => $failed];
    }

    /**
     * @param  array<int, string>  $activeDays
     */
    protected function isOperationalDay(Carbon $dateWib, array $activeDays): bool
    {
        $dayNamesIndo = [
            0 => 'minggu',
            1 => 'senin',
            2 => 'selasa',
            3 => 'rabu',
            4 => 'kamis',
            5 => 'jumat',
            6 => 'sabtu',
        ];

        $todayName = $dayNamesIndo[$dateWib->dayOfWeek] ?? '';
        if (! in_array($todayName, $activeDays, true)) {
            return false;
        }

        $dateStr = $dateWib->format('Y-m-d');
        $isHoliday = HariLibur::query()
            ->whereDate('tanggal_mulai', '<=', $dateStr)
            ->whereDate('tanggal_selesai', '>=', $dateStr)
            ->exists();

        return ! $isHoliday;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    protected function claimDispatch(string $dispatchKey, string $eventType, array $meta = []): ?StaffPushDispatchLog
    {
        if (StaffPushDispatchLog::where('dispatch_key', $dispatchKey)->exists()) {
            return null;
        }

        try {
            return StaffPushDispatchLog::create([
                'dispatch_key' => $dispatchKey,
                'event_type' => $eventType,
                'sent_count' => 0,
                'failed_count' => 0,
                'meta' => $meta,
                'dispatched_at' => Carbon::now('Asia/Jakarta'),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return null;
        }
    }

    /**
     * @param  array<int, string>  $roles
     * @return Collection<int, StaffPushSubscription>
     */
    protected function getActiveSubscriptionsByRoles(array $roles, ?int $excludeUserId = null): Collection
    {
        $userIds = User::query()
            ->whereIn('role', $roles)
            ->when($excludeUserId !== null, fn ($q) => $q->where('id', '!=', $excludeUserId))
            ->pluck('id')
            ->all();

        if ($userIds === []) {
            return collect();
        }

        return StaffPushSubscription::query()
            ->whereIn('user_id', $userIds)
            ->where('is_active', true)
            ->get();
    }

    /**
     * @param  Collection<int, StaffPushSubscription>  $subscriptions
     * @param  array<string, mixed>  $payload
     * @return array{sent: int, failed: int}
     */
    protected function sendBatch(Collection $subscriptions, array $payload): array
    {
        $sent = 0;
        $failed = 0;
        $lastError = null;

        foreach ($subscriptions as $subscription) {
            $result = $this->vapidService->sendToEndpoint(
                (string) $subscription->endpoint,
                (string) $subscription->public_key,
                (string) $subscription->auth_token,
                $payload
            );

            if ($result['expired']) {
                $subscription->update(['is_active' => false]);
                $failed++;
                $lastError = $result['message'];

                continue;
            }

            if ($result['success']) {
                $subscription->update(['last_used_at' => now()]);
                $sent++;
            } else {
                $failed++;
                $lastError = $result['message'];
                Log::warning('Push staf gagal terkirim: '.$result['message']);
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'last_error' => $lastError];
    }

    protected function canDispatch(): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        try {
            return Schema::hasTable('staff_push_subscriptions')
                && Schema::hasTable('staff_push_dispatch_logs');
        } catch (\Throwable $e) {
            Log::warning('Gagal memeriksa tabel staff push: '.$e->getMessage());

            return false;
        }
    }

    protected function getNamaInstansi(): string
    {
        return trim((string) Pengaturan::getValue('nama_instansi', "TPQ Nurul Mun'im")) ?: "TPQ Nurul Mun'im";
    }

    protected function normalizeTime(string $value, string $fallback): string
    {
        $trimmed = trim($value);
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $trimmed) === 1) {
            return $trimmed;
        }

        return $fallback;
    }

    protected function formatDateRange(mixed $start, mixed $end = null): string
    {
        $startCarbon = Carbon::parse($start)->locale('id');
        if (! $end) {
            return $startCarbon->translatedFormat('d M Y');
        }

        $endCarbon = Carbon::parse($end)->locale('id');
        if ($startCarbon->isSameDay($endCarbon)) {
            return $startCarbon->translatedFormat('d M Y');
        }

        if ($startCarbon->month === $endCarbon->month && $startCarbon->year === $endCarbon->year) {
            return $startCarbon->format('d').'–'.$endCarbon->translatedFormat('d M Y');
        }

        return $startCarbon->translatedFormat('d M').' – '.$endCarbon->translatedFormat('d M Y');
    }
}
