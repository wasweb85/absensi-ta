<?php

namespace App\Services;

use App\Models\Pengaturan;
use App\Models\WhatsAppLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppService
{
    /**
     * Menstandarkan nomor telepon ke format internasional (628...)
     */
    public static function normalizePhone(?string $phone): string
    {
        if (! $phone) {
            return '';
        }

        // Hapus karakter non-angka
        $cleaned = preg_replace('/[^0-9]/', '', $phone);

        // Jika diawali '08', ganti '0' dengan '62'
        if (str_starts_with($cleaned, '0')) {
            $cleaned = '62'.substr($cleaned, 1);
        } elseif (str_starts_with($cleaned, '8')) {
            $cleaned = '62'.$cleaned;
        }

        return $cleaned;
    }

    /**
     * Sanitasi teks agar token Fonnte dan secret webhook tidak pernah bocor ke log atau pesan error
     */
    public static function sanitizeSensitiveText(string $text, ?string $customToken = null): string
    {
        if ($text === '') {
            return '';
        }

        $sanitized = $text;
        $secrets = array_filter([
            $customToken,
            Pengaturan::getValue('fonnte_token'),
            Pengaturan::getValue('fonnte_webhook_secret'),
            env('FONNTE_WEBHOOK_SECRET'),
        ], fn ($val) => is_string($val) && strlen(trim($val)) >= 4);

        foreach ($secrets as $secret) {
            $sanitized = str_ireplace(trim((string) $secret), '[REDACTED_FONNTE_TOKEN]', $sanitized);
        }

        return $sanitized;
    }

    /**
     * Membuat tautan wa.me langsung untuk pengiriman pesan cepat tanpa API pihak ketiga
     */
    public function generateWaMeLink(string $phone, string $message): string
    {
        $normalized = $this->normalizePhone($phone);
        $encoded = urlencode($message);

        return "https://wa.me/{$normalized}?text={$encoded}";
    }

    /**
     * Mendapatkan nama instansi resmi dengan fallback ke TPQ Nurul Mun'im
     */
    public function getNamaInstansi(): string
    {
        $val = Pengaturan::getValue('nama_instansi');

        if (empty($val) || in_array(strtoupper(trim($val)), ['E ABSENSI', 'E-ABSENSI', 'SISTEM TERPADU ABSENSI SANTRI', 'SISTEM TERPADU PRESENSI & NOTIFIKASI WHATSAPP SANTRI', 'TPQ & LEMBAGA'])) {
            return "TPQ Nurul Mun'im";
        }

        return $val;
    }

    /**
     * Template pesan notifikasi presensi kehadiran santri (Masuk / Pulang)
     */
    public function buildPesanPresensi(string $namaSantri, string $status, string $waktu, string $tanggal): string
    {
        $namaInstansi = $this->getNamaInstansi();

        return "Assalamu'alaikum Warahmatullahi Wabarakatuh.\n\n"
            ."Yth. Bapak/Ibu Wali dari ananda *{$namaSantri}*,\n\n"
            ."Menginformasikan bahwa ananda telah tercatat presensi di *{$namaInstansi}*:\n"
            ."• Status Kehadiran: *{$status}*\n"
            ."• Waktu: *{$waktu} WIB*\n"
            ."• Tanggal: *{$tanggal}*\n\n"
            ."Terima kasih atas perhatian dan kerjasamanya.\n\n"
            ."Wassalamu'alaikum Warahmatullahi Wabarakatuh.";
    }

    /**
     * Template pesan broadcast pengumuman umum / libur
     */
    public function buildPesanPengumuman(string $judul, string $isi): string
    {
        $namaInstansi = $this->getNamaInstansi();

        return "Assalamu'alaikum Warahmatullahi Wabarakatuh.\n\n"
            ."📢 *PENGUMUMAN - {$namaInstansi}*\n"
            ."*{$judul}*\n\n"
            ."{$isi}\n\n"
            ."Wassalamu'alaikum Warahmatullahi Wabarakatuh.";
    }

    /**
     * Mengambil nomor kontak bendahara dari pengaturan dengan fallback nomor resmi
     */
    protected function getKontakBendahara(): string
    {
        return trim((string) (
            Pengaturan::getValue('no_hp_bendahara')
            ?: Pengaturan::getValue('kontak_bendahara')
            ?: '085235567818'
        )) ?: '085235567818';
    }

    /**
     * Template pesan pengingat tunggakan santri ke orang tua (Japri)
     */
    public function buildPesanJapriOrtu(string $namaSantri, float $nominalTunggakan, string $bulanTahun): string
    {
        $nominalFormat = number_format($nominalTunggakan, 0, ',', '.');
        $namaInstansi = $this->getNamaInstansi();
        $kontakBendahara = $this->getKontakBendahara();

        return "Assalamu'alaikum Warahmatullahi Wabarakatuh.\n\n"
            ."Yth. Bapak/Ibu Wali dari ananda *{$namaSantri}*,\n\n"
            ."Kami dari pihak *{$namaInstansi}* menginformasikan mengenai kewajiban pembayaran SPP bulan *{$bulanTahun}* sebesar *Rp {$nominalFormat}* yang belum terselesaikan.\n\n"
            ."Mohon agar dapat segera melakukan pembayaran melalui Bendahara TPQ ({$kontakBendahara}) atau transfer. Apabila Bapak/Ibu telah menyelesaikan pembayaran, mohon abaikan pesan ini dan konfirmasikan bukti pembayarannya.\n\n"
            ."Jazakumullah khairan katsiran atas perhatian dan kerjasamanya.\n\n"
            ."Wassalamu'alaikum Warahmatullahi Wabarakatuh.";
    }

    /**
     * Template pesan pengingat tunggakan akumulasi (lebih dari 1 bulan)
     */
    public function buildPesanJapriAkumulasi(string $namaSantri, float $totalNominal, int $totalBulan, string $daftarBulanStr): string
    {
        $nominalFormat = number_format($totalNominal, 0, ',', '.');
        $namaInstansi = $this->getNamaInstansi();
        $kontakBendahara = $this->getKontakBendahara();

        return "Assalamu'alaikum Warahmatullahi Wabarakatuh.\n\n"
            ."Yth. Bapak/Ibu Wali dari ananda *{$namaSantri}*,\n\n"
            ."Kami dari pihak *{$namaInstansi}* menginformasikan rekapitulasi kewajiban SPP ananda yang saat ini masih tercatat belum lunas sebanyak *{$totalBulan} bulan* ({$daftarBulanStr}) dengan total tunggakan sebesar *Rp {$nominalFormat}*.\n\n"
            ."Besar harapan kami agar Bapak/Ibu dapat segera menyelesaikan kewajiban administrasi ini melalui Bendahara TPQ ({$kontakBendahara}) demi kelancaran kegiatan belajar mengajar ananda.\n\n"
            ."Jazakumullah khairan katsiran atas perhatian dan dukungannya.\n\n"
            ."Wassalamu'alaikum Warahmatullahi Wabarakatuh.";
    }

    /**
     * Template pesan pengumuman grup kelas/jilid
     */
    public function buildPesanGrupJilid(string $namaKelas, float $nominalSpp, string $bulanTahun, string $jatuhTempo = '10'): string
    {
        $nominalFormat = number_format($nominalSpp, 0, ',', '.');
        $namaInstansi = $this->getNamaInstansi();
        $kontakBendahara = $this->getKontakBendahara();

        return "Assalamu'alaikum Warahmatullahi Wabarakatuh.\n\n"
            ."Pengumuman untuk seluruh Wali Santri *{$namaKelas}* - *{$namaInstansi}*:\n\n"
            ."Mengingatkan kembali bahwa masa pembayaran SPP untuk bulan *{$bulanTahun}* (Nominal: *Rp {$nominalFormat}*) telah dibuka. Batas akhir pembayaran jatuh pada tanggal *{$jatuhTempo}*.\n\n"
            ."Pembayaran dapat dilakukan langsung melalui Bendahara TPQ ({$kontakBendahara}) atau melalui transfer.\n\n"
            ."Terima kasih atas perhatian dan dukungannya.\n\n"
            ."Wassalamu'alaikum Warahmatullahi Wabarakatuh.";
    }

    /**
     * Template pesan rekap tunggakan untuk Wali Jilid / Wali Kelas
     */
    public function buildPesanWaliJilid(string $namaKelas, string $waliKelas, int $totalSantri, array $santriMenunggakList, string $bulanTahun): string
    {
        $namaInstansi = $this->getNamaInstansi();
        $totalMenunggak = count($santriMenunggakList);
        $totalLunas = max(0, $totalSantri - $totalMenunggak);
        $persentase = ($totalSantri > 0) ? round(($totalLunas / $totalSantri) * 100, 1) : 0;

        $daftarText = '';
        foreach ($santriMenunggakList as $idx => $s) {
            $nom = number_format($s['nominal'], 0, ',', '.');
            $no = $idx + 1;
            $daftarText .= "{$no}. {$s['nama']} (Rp {$nom})\n";
        }

        if (empty($daftarText)) {
            $daftarText = "Alhamdulillah seluruh santri kelas ini telah melunasi SPP.\n";
        }

        return "Assalamu'alaikum Warahmatullahi Wabarakatuh.\n\n"
            ."Laporan Rekapitulasi SPP *{$namaKelas}* - Bulan *{$bulanTahun}*\n"
            ."Wali Jilid: *{$waliKelas}*\n"
            ."Lembaga: *{$namaInstansi}*\n\n"
            ."📊 *Statistik Pembayaran:*\n"
            ."- Total Santri: {$totalSantri}\n"
            ."- Sudah Lunas: {$totalLunas}\n"
            ."- Belum Lunas: {$totalMenunggak}\n"
            ."- Persentase Lunas: {$persentase}%\n\n"
            ."📋 *Daftar Santri Belum Lunas:*\n"
            .$daftarText."\n"
            .'Mohon bantuan ustadz/ustadzah untuk dapat mengingatkan wali santri yang bersangkutan. Jazakumullah khairan.';
    }

    /**
     * Memeriksa format dan kelengkapan nomor WhatsApp Indonesia (08..., +628..., 628...)
     * serta menormalkannya ke format 628... sebelum menghubungi API Fonnte.
     *
     * @return array{
     *     valid: bool,
     *     status: string,
     *     normalized: ?string,
     *     message: string
     * }
     */
    public static function inspectPhoneFormat(?string $phone): array
    {
        $raw = trim((string) ($phone ?? ''));

        if ($raw === '') {
            return [
                'valid' => false,
                'status' => 'empty',
                'normalized' => null,
                'message' => '',
            ];
        }

        if (! preg_match('/^\+?[0-9\s\-\(\)\.]+$/', $raw)) {
            return [
                'valid' => false,
                'status' => 'invalid_format',
                'normalized' => null,
                'message' => 'Format nomor WhatsApp tidak valid. Gunakan nomor Indonesia (contoh: 081234567890).',
            ];
        }

        $compact = (string) preg_replace('/[\s\-\(\)\.]+/', '', $raw);

        if (str_starts_with($compact, '+')) {
            if (in_array($compact, ['+', '+6', '+62', '+628'], true)) {
                return [
                    'valid' => false,
                    'status' => 'incomplete',
                    'normalized' => ltrim($compact, '+'),
                    'message' => 'Nomor WhatsApp belum lengkap. Masukkan minimal 10 digit (contoh: 081234567890).',
                ];
            }

            if (! str_starts_with($compact, '+628')) {
                return [
                    'valid' => false,
                    'status' => 'invalid_format',
                    'normalized' => null,
                    'message' => 'Format nomor WhatsApp tidak valid. Gunakan nomor Indonesia (contoh: 081234567890).',
                ];
            }

            $normalized = substr($compact, 1);
        } else {
            if (in_array($compact, ['0', '08', '6', '62', '628'], true)) {
                return [
                    'valid' => false,
                    'status' => 'incomplete',
                    'normalized' => str_starts_with($compact, '0') ? '62'.substr($compact, 1) : $compact,
                    'message' => 'Nomor WhatsApp belum lengkap. Masukkan minimal 10 digit (contoh: 081234567890).',
                ];
            }

            if (str_starts_with($compact, '08')) {
                $normalized = '62'.substr($compact, 1);
            } elseif (str_starts_with($compact, '628')) {
                $normalized = $compact;
            } else {
                return [
                    'valid' => false,
                    'status' => 'invalid_format',
                    'normalized' => null,
                    'message' => 'Format nomor WhatsApp tidak valid. Gunakan nomor Indonesia (contoh: 081234567890).',
                ];
            }
        }

        $len = strlen($normalized);
        if ($len < 11) {
            return [
                'valid' => false,
                'status' => 'incomplete',
                'normalized' => $normalized,
                'message' => 'Nomor WhatsApp belum lengkap. Masukkan minimal 10 digit (contoh: 081234567890).',
            ];
        }

        if ($len > 15) {
            return [
                'valid' => false,
                'status' => 'invalid_format',
                'normalized' => null,
                'message' => 'Format nomor WhatsApp tidak valid (nomor terlalu panjang).',
            ];
        }

        return [
            'valid' => true,
            'status' => 'valid',
            'normalized' => $normalized,
            'message' => '',
        ];
    }

    /**
     * Memvalidasi status registrasi nomor WhatsApp melalui API Fonnte /validate
     * dengan hasil terstruktur agar membedakan nomor tidak terdaftar dan gangguan teknis API.
     *
     * @return array{
     *     status: string,
     *     normalized: ?string,
     *     is_registered: ?bool,
     *     reason: ?string,
     *     message: string
     * }
     */
    public function validateWhatsAppNumber(string $phone, ?string $customToken = null): array
    {
        $format = self::inspectPhoneFormat($phone);
        if (! $format['valid'] || $format['normalized'] === null) {
            return [
                'status' => $format['status'],
                'normalized' => $format['normalized'],
                'is_registered' => null,
                'reason' => $format['status'],
                'message' => $format['message'],
            ];
        }

        $target = $format['normalized'];
        $token = $customToken ?: Pengaturan::getValue('fonnte_token');

        if (empty($token)) {
            return [
                'status' => 'unavailable',
                'normalized' => $target,
                'is_registered' => null,
                'reason' => 'token_missing',
                'message' => 'Tidak dapat memeriksa nomor saat ini. Silakan coba kembali.',
            ];
        }

        try {
            $response = Http::withoutVerifying()
                ->connectTimeout(4)
                ->timeout(8)
                ->withHeaders([
                    'Authorization' => $token,
                ])
                ->post('https://api.fonnte.com/validate', [
                    'target' => $target,
                    'countryCode' => '62',
                ]);

            if (! $response->successful()) {
                Log::warning("Fonnte validate HTTP {$response->status()} untuk nomor {$target}.");

                return [
                    'status' => 'unavailable',
                    'normalized' => $target,
                    'is_registered' => null,
                    'reason' => 'api_error',
                    'message' => 'Tidak dapat memeriksa nomor saat ini. Silakan coba kembali.',
                ];
            }

            $json = $response->json();
            if (! is_array($json) || empty($json['status'])) {
                $rawReason = is_array($json)
                    ? strtolower(trim((string) ($json['reason'] ?? $json['message'] ?? '')))
                    : '';

                $reasonCode = match (true) {
                    str_contains($rawReason, 'disconnect') => 'device_disconnected',
                    str_contains($rawReason, 'token') => 'invalid_token',
                    default => 'api_error',
                };

                Log::warning(self::sanitizeSensitiveText(
                    "Fonnte validate gagal untuk {$target} ({$reasonCode}): {$rawReason}",
                    $token
                ));

                return [
                    'status' => 'unavailable',
                    'normalized' => $target,
                    'is_registered' => null,
                    'reason' => $reasonCode,
                    'message' => 'Tidak dapat memeriksa nomor saat ini. Silakan coba kembali.',
                ];
            }

            $cleanTarget = (string) preg_replace('/[^0-9]/', '', $target);

            $notRegistered = is_array($json['not_registered'] ?? null) ? $json['not_registered'] : [];
            foreach ($notRegistered as $nr) {
                $cleanNr = (string) preg_replace('/[^0-9]/', '', (string) $nr);
                if ($cleanNr !== '' && ($cleanNr === $cleanTarget || str_ends_with($cleanTarget, $cleanNr) || str_ends_with($cleanNr, $cleanTarget))) {
                    return [
                        'status' => 'not_registered',
                        'normalized' => $target,
                        'is_registered' => false,
                        'reason' => 'not_registered',
                        'message' => 'Nomor ini tidak terdaftar di WhatsApp. Periksa kembali nomor wali santri.',
                    ];
                }
            }

            $registered = is_array($json['registered'] ?? null) ? $json['registered'] : [];
            foreach ($registered as $r) {
                $cleanR = (string) preg_replace('/[^0-9]/', '', (string) $r);
                if ($cleanR !== '' && ($cleanR === $cleanTarget || str_ends_with($cleanTarget, $cleanR) || str_ends_with($cleanR, $cleanTarget))) {
                    return [
                        'status' => 'registered',
                        'normalized' => $target,
                        'is_registered' => true,
                        'reason' => null,
                        'message' => 'Nomor WhatsApp terdaftar.',
                    ];
                }
            }

            return [
                'status' => 'unavailable',
                'normalized' => $target,
                'is_registered' => null,
                'reason' => 'unknown_response',
                'message' => 'Tidak dapat memeriksa nomor saat ini. Silakan coba kembali.',
            ];
        } catch (ConnectionException $e) {
            Log::warning(self::sanitizeSensitiveText(
                "Timeout/koneksi gagal saat validasi nomor WhatsApp {$target} via Fonnte: ".$e->getMessage(),
                $token
            ));

            return [
                'status' => 'unavailable',
                'normalized' => $target,
                'is_registered' => null,
                'reason' => 'timeout',
                'message' => 'Tidak dapat memeriksa nomor saat ini. Silakan coba kembali.',
            ];
        } catch (\Throwable $e) {
            Log::warning(self::sanitizeSensitiveText(
                "Gagal validasi nomor WhatsApp {$target} via Fonnte: ".$e->getMessage(),
                $token
            ));

            return [
                'status' => 'unavailable',
                'normalized' => $target,
                'is_registered' => null,
                'reason' => 'api_error',
                'message' => 'Tidak dapat memeriksa nomor saat ini. Silakan coba kembali.',
            ];
        }
    }

    /**
     * Memeriksa apakah nomor telepon terdaftar di WhatsApp melalui API Fonnte /validate
     *
     * @return bool|null Mengembalikan true jika terdaftar, false jika terbukti tidak terdaftar, atau null jika status tidak dapat dipastikan (timeout/offline/unsupported).
     */
    public function isNumberRegistered(string $phone, ?string $customToken = null): ?bool
    {
        $target = self::normalizePhone($phone);
        if (empty($target)) {
            return false;
        }

        $result = $this->validateWhatsAppNumber($target, $customToken);

        return $result['is_registered'];
    }

    /**
     * Mengirim pesan via Fonnte WhatsApp Gateway API dan mencatatnya ke WhatsAppLog
     */
    public function sendViaFonnte(
        string $phone,
        string $message,
        ?string $customToken = null,
        array $metadata = [],
        ?string $filePath = null,
        ?string $filename = null
    ): array {
        $log = null;
        if (! empty($metadata['log_id'])) {
            $log = WhatsAppLog::find($metadata['log_id']);
            if ($log) {
                $log->recordRetry();
            }
        }

        if (! $log) {
            $targetNorm = $this->normalizePhone($phone);
            $log = WhatsAppLog::create([
                'nomor_tujuan' => ! empty($targetNorm) ? $targetNorm : $phone,
                'nama_penerima' => $metadata['nama_penerima'] ?? null,
                'pesan' => $message,
                'tipe_pesan' => $metadata['tipe_pesan'] ?? 'manual',
                'status' => 'pending',
            ]);
        }

        $token = $customToken ?: Pengaturan::getValue('fonnte_token');
        if (empty($token)) {
            $errorMsg = 'Token API Fonnte belum dikonfigurasi di Pengaturan.';
            $log->markAsFailed($errorMsg);

            return [
                'success' => false,
                'message' => $errorMsg,
                'log_id' => $log->id,
            ];
        }

        $target = $this->normalizePhone($phone);
        if (empty($target)) {
            $errorMsg = 'Nomor tujuan tidak valid.';
            $log->markAsFailed($errorMsg);

            return [
                'success' => false,
                'message' => $errorMsg,
                'log_id' => $log->id,
            ];
        }

        // Periksa apakah nomor telepon terdaftar di WhatsApp via Fonnte Validate API
        // Lewati jika pesan adalah balasan pesan masuk chatbot (karena pengirim sudah aktif di WhatsApp)
        $isChatbotReply = ($metadata['tipe_pesan'] ?? ($log->tipe_pesan ?? '')) === 'chatbot_reply';
        if (! $isChatbotReply && empty($metadata['skip_validation'])) {
            $isRegistered = $this->isNumberRegistered($target, $token);
            if ($isRegistered === false) {
                $errorMsg = "Nomor tujuan ({$target}) tidak terdaftar di WhatsApp.";
                $log->markAsFailed($errorMsg);

                return [
                    'success' => false,
                    'message' => $errorMsg,
                    'log_id' => $log->id,
                ];
            }
        }

        try {
            $fallbackMsg = 'Kuitansi Pembayaran SPP';
            $payload = [
                'target' => $target,
                'message' => ! empty($message) ? $message : $fallbackMsg,
                'countryCode' => '62',
            ];

            if (! empty($metadata['delay'])) {
                $payload['delay'] = (string) $metadata['delay'];
            }

            if ($filePath && file_exists($filePath)) {
                // Di environment live, gunakan PHP cURL resmi Fonnte dengan penanganan SSL Windows aman
                if (! app()->runningUnitTests() && function_exists('curl_init')) {
                    $curl = curl_init();
                    $postData = [
                        'target' => $target,
                        'file' => new \CURLFile($filePath, 'image/png', $filename ?: basename($filePath)),
                        'message' => ! empty($message) ? $message : $fallbackMsg,
                        'countryCode' => '62',
                    ];

                    if (! empty($filename)) {
                        $postData['filename'] = $filename;
                    }

                    if (! empty($metadata['delay'])) {
                        $postData['delay'] = (string) $metadata['delay'];
                    }

                    curl_setopt_array($curl, [
                        CURLOPT_URL => 'https://api.fonnte.com/send',
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => $postData,
                        CURLOPT_HTTPHEADER => [
                            'Authorization: '.$token,
                        ],
                        CURLOPT_SSL_VERIFYPEER => false,
                        CURLOPT_SSL_VERIFYHOST => 0,
                        CURLOPT_TIMEOUT => 35,
                    ]);

                    $responseBody = curl_exec($curl);
                    $curlErr = curl_error($curl);
                    curl_close($curl);

                    if ($curlErr) {
                        \Log::warning('cURL Fonnte gagal: '.$curlErr.'. Menjalankan fallback Guzzle HTTP.');
                        $response = Http::withoutVerifying()->timeout(35)->withHeaders([
                            'Authorization' => $token,
                        ])->attach(
                            'file',
                            file_get_contents($filePath),
                            $filename ?: basename($filePath),
                            ['Content-Type' => 'image/png']
                        )->post('https://api.fonnte.com/send', $payload);

                        $json = $response->json();
                        $responseBody = $response->body();
                    } else {
                        $json = json_decode((string) $responseBody, true) ?: [];
                    }
                } else {
                    $request = Http::withoutVerifying()->timeout(35)->withHeaders([
                        'Authorization' => $token,
                    ])->attach(
                        'file',
                        file_get_contents($filePath),
                        $filename ?: basename($filePath),
                        ['Content-Type' => 'image/png']
                    );

                    $response = $request->post('https://api.fonnte.com/send', $payload);
                    $json = $response->json();
                    $responseBody = $response->body();
                }
            } else {
                $response = Http::withoutVerifying()->connectTimeout(2)->timeout(4)->withHeaders([
                    'Authorization' => $token,
                ])->post('https://api.fonnte.com/send', $payload);

                $json = $response->json();
                $responseBody = $response->body();
            }

            \Log::info('Fonnte send response', [
                'target' => $target,
                'has_file' => (bool) $filePath,
                'response' => $json ?: substr((string) ($responseBody ?? ''), 0, 300),
            ]);

            // Jika pengiriman file ditolak oleh Fonnte karena batasan paket akun (misal akun free belum mendukung kirim file/media),
            // lakukan fallback otomatis ke pengiriman pesan teks resmi agar bukti pembayaran tetap sampai dari Bot TPQ.
            if ($filePath && (! isset($json['status']) || $json['status'] == false)) {
                $rawReasonCheck = $json['reason'] ?? $json['message'] ?? $json['detail'] ?? '';
                $reasonLower = strtolower((string) $rawReasonCheck);
                if (
                    str_contains($reasonLower, 'package') ||
                    str_contains($reasonLower, 'file') ||
                    str_contains($reasonLower, 'attachment') ||
                    str_contains($reasonLower, 'media') ||
                    str_contains($reasonLower, 'plan') ||
                    str_contains($reasonLower, 'subscription')
                ) {
                    \Log::warning('Fonnte tidak mendukung attachment/file pada paket ini, fallback ke pesan teks resmi.', [
                        'target' => $target,
                        'reason' => $rawReasonCheck,
                    ]);

                    $fallbackResp = Http::withoutVerifying()->timeout(15)->withHeaders([
                        'Authorization' => $token,
                    ])->post('https://api.fonnte.com/send', $payload);

                    $fallbackJson = $fallbackResp->json();
                    if (isset($fallbackJson['status']) && $fallbackJson['status'] == true) {
                        $fonnteId = $fallbackJson['id'] ?? null;
                        if (is_array($fonnteId)) {
                            $fonnteId = $fonnteId[0] ?? null;
                        }
                        $log->markAsSent($fonnteId ? (string) $fonnteId : null);

                        return [
                            'success' => true,
                            'message' => 'Kuitansi berhasil dikirim via bot TPQ (format rincian teks resmi, karena paket Fonnte akun belum mendukung kirim file/gambar langsung).',
                            'log_id' => $log->id,
                            'fonnte_id' => $fonnteId,
                            'response' => $fallbackJson,
                        ];
                    }
                }
            }

            if (isset($json['status']) && $json['status'] == true) {
                $fonnteId = null;
                if (isset($json['id'])) {
                    $fonnteId = is_array($json['id']) ? ($json['id'][0] ?? null) : (string) $json['id'];
                }

                $log->markAsSent($fonnteId ? (string) $fonnteId : null);

                return [
                    'success' => true,
                    'message' => 'Pesan WhatsApp berhasil dikirim melalui Fonnte.',
                    'log_id' => $log->id,
                    'fonnte_id' => $fonnteId,
                    'response' => $json,
                ];
            }

            $rawReason = $json['reason'] ?? $json['message'] ?? $json['detail'] ?? null;
            if (empty($rawReason) && ! empty($responseBody)) {
                $rawReason = strip_tags(substr((string) $responseBody, 0, 150));
            }
            if (empty($rawReason)) {
                $rawReason = 'Gagal mengirim pesan melalui Fonnte (server tidak mengembalikan respon valid).';
            }

            $reasonStr = strtolower(trim((string) $rawReason));
            $friendlyReason = match (true) {
                str_contains($reasonStr, 'device disconnected') => 'Perangkat WhatsApp belum terhubung ke Fonnte (Device Disconnected). Silakan scan QR code di dashboard Fonnte.',
                str_contains($reasonStr, 'invalid token') => 'Token API Fonnte tidak valid. Silakan periksa kembali konfigurasi token di Pengaturan.',
                str_contains($reasonStr, 'invalid target') => 'Nomor WhatsApp tujuan tidak valid atau belum terdaftar di WhatsApp.',
                str_contains($reasonStr, 'country code') => 'Kode negara nomor telepon tidak didukung.',
                str_contains($reasonStr, 'out of quota') || str_contains($reasonStr, 'quota') => 'Kuota pesan gateway Fonnte telah habis.',
                default => (string) $rawReason,
            };

            $friendlyReason = self::sanitizeSensitiveText($friendlyReason, $token);
            $log->markAsFailed($friendlyReason);

            return [
                'success' => false,
                'message' => $friendlyReason,
                'log_id' => $log->id,
                'response' => $json,
            ];
        } catch (\Exception $e) {
            $safeException = self::sanitizeSensitiveText($e->getMessage(), $token);
            $errorMsg = 'Koneksi ke gateway WhatsApp gagal: '.$safeException;
            \Log::error('Fonnte send exception: '.$safeException);
            $log->markAsFailed($errorMsg);

            return [
                'success' => false,
                'message' => $errorMsg,
                'log_id' => $log->id,
            ];
        }
    }
}
