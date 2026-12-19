<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebPushVapidService
{
    public function isConfigured(): bool
    {
        return ! empty($this->getPublicKey()) && ! empty($this->getPrivateKey());
    }

    public function getPublicKey(): string
    {
        return trim((string) config('services.webpush.public_key', ''));
    }

    public function getPrivateKey(): string
    {
        return trim((string) config('services.webpush.private_key', ''));
    }

    public function getSubject(): string
    {
        $subject = trim((string) config('services.webpush.subject', 'mailto:admin@tpq.local'));

        return $subject !== '' ? $subject : 'mailto:admin@tpq.local';
    }

    /**
     * Membuat pasangan kunci EC prime256v1 (otomatis mendeteksi lokasi openssl.cnf di Windows/Linux).
     *
     * @return \OpenSSLAsymmetricKey
     */
    protected static function createEcKeyPair()
    {
        $args = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];

        $resource = @openssl_pkey_new($args);
        if ($resource !== false) {
            return $resource;
        }

        $candidates = array_filter([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf',
            dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'openssl.cnf',
            php_ini_loaded_file() ? dirname((string) php_ini_loaded_file()).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf' : null,
        ]);

        foreach ($candidates as $confPath) {
            if (is_file($confPath)) {
                $resource = @openssl_pkey_new([
                    ...$args,
                    'config' => $confPath,
                ]);
                if ($resource !== false) {
                    return $resource;
                }
            }
        }

        $tempConf = tempnam(sys_get_temp_dir(), 'openssl_cnf_');
        if ($tempConf !== false) {
            @file_put_contents($tempConf, "[req]\ndistinguished_name = req_dn\n[req_dn]\n");
            $resource = @openssl_pkey_new([
                ...$args,
                'config' => $tempConf,
            ]);
            @unlink($tempConf);
            if ($resource !== false) {
                return $resource;
            }
        }

        return self::createEcKeyPairFromRandomScalar();
    }

    /**
     * Fallback untuk server serverless (mis. Vercel) yang tidak memiliki openssl.cnf sehingga
     * openssl_pkey_new() gagal: bangun kunci privat P-256 dari skalar acak, lalu biarkan
     * OpenSSL menurunkan kunci publiknya saat memuat kunci (tidak membutuhkan konfigurasi).
     *
     * @return \OpenSSLAsymmetricKey
     */
    protected static function createEcKeyPairFromRandomScalar()
    {
        do {
            $d = random_bytes(32);
        } while ($d === str_repeat("\x00", 32) || ord($d[0]) === 0xFF);

        $der = hex2bin('30310201010420').$d.hex2bin('a00a06082a8648ce3d030107');
        $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";

        $resource = openssl_pkey_get_private($pem);
        if ($resource === false) {
            throw new \RuntimeException('Gagal membuat pasangan kunci EC prime256v1 via OpenSSL.');
        }

        return $resource;
    }

    /**
     * Menghasilkan pasangan kunci VAPID P-256 baru (format base64url).
     *
     * @return array{public_key: string, private_key: string}
     */
    public static function generateVapidKeys(): array
    {
        $resource = self::createEcKeyPair();

        $details = openssl_pkey_get_details($resource);
        if (! is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
            throw new \RuntimeException('Detail kunci EC VAPID tidak lengkap.');
        }

        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $d = str_pad($details['ec']['d'], 32, "\x00", STR_PAD_LEFT);

        return [
            'public_key' => self::base64UrlEncode("\x04".$x.$y),
            'private_key' => self::base64UrlEncode($d),
        ];
    }

    /**
     * Mengirim notifikasi Web Push langsung ke endpoint subscription mana pun
     * (RFC 8291 aes128gcm + RFC 8292 VAPID ES256).
     *
     * @param  array<string, mixed>  $payload
     * @return array{success: bool, status: ?int, expired: bool, message: string}
     */
    public function sendToEndpoint(string $endpoint, string $p256dh, string $auth, array $payload): array
    {
        if (! $this->isConfigured()) {
            return [
                'success' => false,
                'status' => null,
                'expired' => false,
                'message' => 'Kunci VAPID belum dikonfigurasi di environment.',
            ];
        }

        if ($endpoint === '' || $p256dh === '' || $auth === '') {
            return [
                'success' => false,
                'status' => null,
                'expired' => false,
                'message' => 'Endpoint atau kunci enkripsi p256dh/auth subscription tidak lengkap.',
            ];
        }

        try {
            $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $encryptedBody = $this->encryptPayload($jsonPayload, $p256dh, $auth);
            $audience = $this->extractAudience($endpoint);
            $jwt = $this->createVapidJwt($audience);
            $pubKey = $this->getPublicKey();

            $response = Http::withHeaders([
                'Authorization' => "vapid t={$jwt}, k={$pubKey}",
                'Content-Encoding' => 'aes128gcm',
                'TTL' => '86400',
                'Urgency' => 'normal',
            ])
                ->withBody($encryptedBody, 'application/octet-stream')
                ->timeout(10)
                ->connectTimeout(5)
                ->post($endpoint);

            $status = $response->status();

            if (in_array($status, [404, 410], true)) {
                return [
                    'success' => false,
                    'status' => $status,
                    'expired' => true,
                    'message' => "Subscription kedaluwarsa (HTTP {$status}).",
                ];
            }

            if ($status >= 200 && $status < 300) {
                return [
                    'success' => true,
                    'status' => $status,
                    'expired' => false,
                    'message' => 'Notifikasi push berhasil dikirim.',
                ];
            }

            return [
                'success' => false,
                'status' => $status,
                'expired' => false,
                'message' => "Push service merespons HTTP {$status}: ".mb_substr($response->body(), 0, 200),
            ];
        } catch (\Throwable $e) {
            Log::warning('WebPushVapidService gagal mengirim ke endpoint: '.$e->getMessage());

            return [
                'success' => false,
                'status' => null,
                'expired' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Enkripsi payload sesuai RFC 8291 Content-Encoding: aes128gcm.
     */
    public function encryptPayload(string $payload, string $userPublicKeyB64, string $userAuthB64): string
    {
        $uaPublic = self::base64UrlDecode($userPublicKeyB64);
        $authSecret = self::base64UrlDecode($userAuthB64);

        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04") {
            throw new \InvalidArgumentException('Kunci publik p256dh subscriber tidak valid (harus 65 byte uncompressed P-256).');
        }

        if (strlen($authSecret) !== 16) {
            throw new \InvalidArgumentException('Secret auth subscriber tidak valid (harus 16 byte).');
        }

        $ephemeralPrivateKey = self::createEcKeyPair();

        $ephemeralDetails = openssl_pkey_get_details($ephemeralPrivateKey);
        $asPublic = "\x04"
            .str_pad($ephemeralDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            .str_pad($ephemeralDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $uaPublicKeyPem = $this->rawPublicToPem($uaPublic);
        $uaPublicResource = openssl_pkey_get_public($uaPublicKeyPem);
        if ($uaPublicResource === false) {
            throw new \RuntimeException('Gagal memuat kunci publik P-256 subscriber.');
        }

        $sharedSecret = openssl_pkey_derive($uaPublicResource, $ephemeralPrivateKey, 32);
        if ($sharedSecret === false) {
            throw new \RuntimeException('Gagal melakukan ECDH key derive.');
        }

        $salt = random_bytes(16);
        $authInfo = "WebPush: info\x00".$uaPublic.$asPublic;
        $ikm = hash_hkdf('sha256', $sharedSecret, 32, $authInfo, $authSecret);

        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        $paddedPlaintext = $payload."\x02";
        $tag = '';
        $ciphertext = openssl_encrypt($paddedPlaintext, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);

        if ($ciphertext === false) {
            throw new \RuntimeException('Gagal mengenkripsi payload Web Push dengan AES-128-GCM.');
        }

        $header = $salt.pack('N', 4096).chr(strlen($asPublic)).$asPublic;

        return $header.$ciphertext.$tag;
    }

    /**
     * Membuat VAPID JWT ES256 (RFC 8292).
     */
    public function createVapidJwt(string $audience, ?int $expiration = null): string
    {
        $header = self::base64UrlEncode(json_encode([
            'typ' => 'JWT',
            'alg' => 'ES256',
        ], JSON_THROW_ON_ERROR));

        $claims = self::base64UrlEncode(json_encode([
            'aud' => $audience,
            'exp' => $expiration ?? (time() + 43200),
            'sub' => $this->getSubject(),
        ], JSON_THROW_ON_ERROR));

        $signingInput = "{$header}.{$claims}";
        $privateKeyPem = $this->rawKeysToPem($this->getPrivateKey(), $this->getPublicKey());
        $privateResource = openssl_pkey_get_private($privateKeyPem);

        if ($privateResource === false) {
            throw new \RuntimeException('Kunci privat VAPID tidak valid untuk OpenSSL.');
        }

        $derSignature = '';
        if (! openssl_sign($signingInput, $derSignature, $privateResource, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Gagal menandatangani VAPID JWT.');
        }

        $rawSignature = $this->derSignatureToRaw($derSignature);

        return $signingInput.'.'.self::base64UrlEncode($rawSignature);
    }

    protected function extractAudience(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return "{$scheme}://{$host}{$port}";
    }

    protected function rawPublicToPem(string $raw65): string
    {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$raw65;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    protected function rawKeysToPem(string $privateB64, string $publicB64): string
    {
        $d = str_pad(self::base64UrlDecode($privateB64), 32, "\x00", STR_PAD_LEFT);
        $pub = self::base64UrlDecode($publicB64);

        if (strlen($pub) !== 65 || $pub[0] !== "\x04") {
            throw new \RuntimeException('VAPID_PUBLIC_KEY tidak valid (harus 65 byte uncompressed P-256).');
        }

        $der = hex2bin('30770201010420')
            .$d
            .hex2bin('a00a06082a8648ce3d030107a144034200')
            .$pub;

        return "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
    }

    /**
     * Mengubah signature ASN.1 DER ECDSA menjadi raw R||S 64 byte sesuai spesifikasi JWT ES256.
     */
    protected function derSignatureToRaw(string $der): string
    {
        $pos = 0;
        if (ord($der[$pos++]) !== 0x30) {
            throw new \RuntimeException('Format DER signature tidak valid.');
        }
        $len = ord($der[$pos++]);
        if ($len & 0x80) {
            $pos += ($len & 0x7F);
        }

        if (ord($der[$pos++]) !== 0x02) {
            throw new \RuntimeException('Komponen R DER tidak valid.');
        }
        $rLen = ord($der[$pos++]);
        $r = substr($der, $pos, $rLen);
        $pos += $rLen;

        if (ord($der[$pos++]) !== 0x02) {
            throw new \RuntimeException('Komponen S DER tidak valid.');
        }
        $sLen = ord($der[$pos++]);
        $s = substr($der, $pos, $sLen);

        $r = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT);
        $s = str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);

        return $r.$s;
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $data): string
    {
        $b64 = strtr($data, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }

        return (string) base64_decode($b64, true);
    }
}
