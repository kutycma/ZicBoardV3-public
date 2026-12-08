<?php

namespace App\Services\Core;

/**
 * cert_mode = remote: panel tự tạo chứng chỉ TLS tự ký và gửi cho node trong tls_settings.
 * Chỉ agent v2node hiểu chế độ này; zicnode báo "unsupported certmode".
 */
class RemoteTlsCertificate
{
    private const CERT_PIN_KEYS = ['pinned_peer_cert_sha256', 'pinnedPeerCertSha256', 'certSha256', 'pcs'];
    private const PUBLIC_KEY_PIN_KEYS = ['certificate_public_key_sha256', 'publicKeySha256', 'public_key_sha256'];

    public static function isRemote(array $settings): bool
    {
        return strtolower(trim((string)($settings['cert_mode'] ?? ''))) === 'remote';
    }

    /**
     * @param int $tls chế độ TLS thực tế của node
     * @param array $incoming tls_settings sắp lưu
     * @param array $existing tls_settings đang lưu
     * @throws \RuntimeException
     */
    public static function apply(int $tls, array $incoming, array $existing, string $host): array
    {
        if ($tls !== 1 || !self::isRemote($incoming)) {
            return self::release($incoming, $existing);
        }

        $cert = trim((string)($incoming['tls_cert'] ?? ''));
        $key = trim((string)($incoming['tls_key'] ?? ''));
        $savedCert = trim((string)($existing['tls_cert'] ?? ''));
        $savedKey = trim((string)($existing['tls_key'] ?? ''));

        if (!self::isKeyPair($cert, $key)) {
            if ($cert !== '' && $key !== '' && ($cert !== $savedCert || $key !== $savedKey)) {
                throw new \RuntimeException('Chứng chỉ TLS và khóa riêng không khớp');
            }
            if (self::isKeyPair($savedCert, $savedKey)) {
                $cert = $savedCert;
                $key = $savedKey;
            } else {
                list($cert, $key) = self::generate(self::commonName($incoming, $host));
            }
        }

        foreach (array_merge(self::CERT_PIN_KEYS, self::PUBLIC_KEY_PIN_KEYS, ['auto_cert']) as $name) {
            unset($incoming[$name]);
        }
        $incoming['cert_mode'] = 'remote';
        $incoming['tls_cert'] = $cert . "\n";
        $incoming['tls_key'] = $key . "\n";
        $incoming['pinned_peer_cert_sha256'] = hash('sha256', self::pemToDer($cert));

        $publicKey = openssl_pkey_get_public($cert);
        $details = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
        if (is_array($details) && !empty($details['key'])) {
            $incoming['certificate_public_key_sha256'] = base64_encode(hash('sha256', self::pemToDer($details['key']), true));
        }

        return $incoming;
    }

    /**
     * Node không (còn) dùng remote: bỏ cert/key và các pin do panel tạo, giữ pin admin tự nhập.
     */
    private static function release(array $incoming, array $existing): array
    {
        unset($incoming['tls_cert'], $incoming['tls_key']);
        if (!self::isRemote($existing)) {
            return $incoming;
        }

        $certPin = self::hexPin($existing['pinned_peer_cert_sha256'] ?? '');
        foreach (self::CERT_PIN_KEYS as $name) {
            if ($certPin !== '' && self::hexPin($incoming[$name] ?? '') === $certPin) {
                unset($incoming[$name]);
            }
        }
        $publicKeyPin = (string)($existing['certificate_public_key_sha256'] ?? '');
        foreach (self::PUBLIC_KEY_PIN_KEYS as $name) {
            if ($publicKeyPin !== '' && ($incoming[$name] ?? null) === $publicKeyPin) {
                unset($incoming[$name]);
            }
        }

        return $incoming;
    }

    private static function generate(string $commonName): array
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        $csr = $key === false ? false : openssl_csr_new(['commonName' => $commonName], $key, ['digest_alg' => 'sha256']);
        $cert = $csr === false ? false : openssl_csr_sign($csr, null, $key, 3650, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
        if ($cert === false || !openssl_pkey_export($key, $keyPem) || !openssl_x509_export($cert, $certPem)) {
            throw new \RuntimeException('Không tạo được chứng chỉ TLS');
        }

        return [trim($certPem), trim($keyPem)];
    }

    private static function commonName(array $settings, string $host): string
    {
        $name = trim((string)($settings['server_name'] ?? ''));
        if ($name === '') {
            $name = trim($host);
        }
        // commonName của X.509 tối đa 64 ký tự; client xác thực bằng pin nên cắt ngắn là đủ.
        return $name === '' ? 'example.com' : substr($name, 0, 64);
    }

    private static function isKeyPair(string $cert, string $key): bool
    {
        // Chỉ nhận nội dung PEM, không để openssl đọc đường dẫn file://.
        if (strpos($cert, '-----BEGIN CERTIFICATE-----') !== 0 || strpos($key, '-----BEGIN') !== 0) {
            return false;
        }
        $x509 = @openssl_x509_read($cert);
        return $x509 !== false && openssl_x509_check_private_key($x509, $key);
    }

    private static function pemToDer(string $pem): string
    {
        preg_match('/-----BEGIN [A-Z ]+-----(.+?)-----END [A-Z ]+-----/s', $pem, $match);
        return (string)base64_decode(preg_replace('/\s+/', '', $match[1] ?? ''));
    }

    private static function hexPin($value): string
    {
        return is_string($value) ? strtolower(preg_replace('/[^a-fA-F0-9]/', '', $value)) : '';
    }
}
