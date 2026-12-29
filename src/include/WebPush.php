<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

namespace Raidboard;

/**
 * Web Push: RFC 8030 (delivery), RFC 8188 and RFC 8291 (encryption), RFC 8292 (VAPID).
 * The push service sees when a message is sent and to which phone, never the text.
 */
final class WebPush
{
    /** Only these services may ever be contacted. No other outgoing connection exists. */
    public const HOSTS = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'ntfy.sh'];

    // DER header of an uncompressed P-256 public key (SubjectPublicKeyInfo)
    private const SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';
    private const RECORD_SIZE = 4096;
    private const BLOCK = 256;             // texts are padded so that their length says little
    public const MAX_PLAINTEXT = 3000;
    private const CONTACT = 'https://github.com/phil1998n/Raidboard';

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode(string $text): string
    {
        $bytes = preg_match('/^[A-Za-z0-9_-]+$/D', $text) === 1 ? base64_decode(strtr($text, '-_', '+/'), true) : false;
        if ($bytes === false) {
            throw new Failure('invalid', 'base64');
        }
        return $bytes;
    }

    /** @return array{private: string, public: string} */
    public static function createKey(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new Failure('crypto', 'create key');
        }
        return ['private' => $pem, 'public' => self::encode(self::rawPublicKey($key))];
    }

    /** The stored public point must belong to the stored P-256 private key, not another key. */
    public static function validKeyPair(array $pair): bool
    {
        $private = $pair['private'] ?? null;
        if (!is_string($private) || !is_string($pair['public'] ?? null)
            || !preg_match('/^-----BEGIN (?:EC )?PRIVATE KEY-----\r?\n/', $private)) {
            return false;
        }
        try {
            $key = openssl_pkey_get_private($private);
            return $key !== false && self::encode(self::rawPublicKey($key)) === $pair['public'];
        } catch (Failure) {
            return false;
        }
    }

    private static function rawPublicKey(\OpenSSLAsymmetricKey $key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'] ?? null;
        if (!is_array($ec) || ($ec['curve_name'] ?? '') !== 'prime256v1') {
            throw new Failure('crypto', 'key type');
        }
        return "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    /** Fails unless the bytes are a valid point on the curve. */
    public static function publicKey(string $raw): \OpenSSLAsymmetricKey
    {
        if (strlen($raw) !== 65 || $raw[0] !== "\x04") {
            throw new Failure('invalid', 'public key');
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode(hex2bin(self::SPKI) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new Failure('invalid', 'public key');
        }
        return $key;
    }

    public static function checkEndpoint(string $endpoint): string
    {
        $parts = strlen($endpoint) <= 1024 && preg_match('#^https://[a-z0-9.]+/[A-Za-z0-9_\-:/.%=?&~]+$#D', $endpoint) === 1
            ? parse_url($endpoint) : false;
        if (!is_array($parts) || !in_array($parts['host'] ?? '', self::HOSTS, true)
            || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new Failure('invalid', 'endpoint');
        }
        return $endpoint;
    }

    /** $salt and $sender are only given by the test that replays the example of RFC 8291. */
    public static function encrypt(
        string $plain,
        string $receiverRaw,
        string $auth,
        ?string $salt = null,
        ?\OpenSSLAsymmetricKey $sender = null,
        bool $pad = true
    ): string {
        if (strlen($auth) !== 16 || strlen($plain) > self::MAX_PLAINTEXT) {
            throw new Failure('invalid', 'message');
        }
        $receiver = self::publicKey($receiverRaw);
        $sender ??= openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $secret = $sender ? openssl_pkey_derive($receiver, $sender) : false;
        if ($secret === false || strlen($secret) !== 32) {
            throw new Failure('crypto', 'key agreement');
        }
        $salt ??= random_bytes(16);
        $senderRaw = self::rawPublicKey($sender);
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $receiverRaw . $senderRaw, $auth);
        $key = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        $record = $plain . "\x02";
        if ($pad) {
            $record = str_pad($record, (int)ceil(strlen($record) / self::BLOCK) * self::BLOCK, "\0");
        }
        $cipher = openssl_encrypt($record, 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false) {
            throw new Failure('crypto', 'encrypt');
        }
        return $salt . pack('N', self::RECORD_SIZE) . chr(65) . $senderRaw . $cipher . $tag;
    }

    public static function authorization(string $endpoint, array $vapid, ?int $now = null): string
    {
        $claims = [
            'aud' => 'https://' . parse_url($endpoint, PHP_URL_HOST),
            'exp' => ($now ?? time()) + 12 * 3600,
            'sub' => self::CONTACT,
        ];
        $input = self::encode('{"typ":"JWT","alg":"ES256"}') . '.' . self::encode(encodeJson($claims));
        $key = openssl_pkey_get_private((string)($vapid['private'] ?? ''));
        if ($key === false || !openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new Failure('crypto', 'sign');
        }
        return 'vapid t=' . $input . '.' . self::encode(self::rawSignature($der)) . ', k=' . $vapid['public'];
    }

    /** OpenSSL returns SEQUENCE(INTEGER r, INTEGER s), the token needs r and s with 32 bytes each. */
    private static function rawSignature(string $der): string
    {
        $offset = 2;
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $number = ltrim(substr($der, $offset + 2, $length), "\0");
            $raw .= str_pad($number, 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }
        if (strlen($raw) !== 64) {
            throw new Failure('crypto', 'signature');
        }
        return $raw;
    }

    /** Sends one message and returns the HTTP status, or 0 when no answer came. */
    public static function send(array $device, string $plain, array $vapid, bool $urgent): int
    {
        $endpoint = self::checkEndpoint((string)$device['endpoint']);
        $body = self::encrypt($plain, self::decode((string)$device['p256dh']), self::decode((string)$device['auth']));
        $curl = curl_init($endpoint);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Authorization: ' . self::authorization($endpoint, $vapid),
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'TTL: 86400',
                'Urgency: ' . ($urgent ? 'high' : 'normal'),
                'Expect:',
            ],
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_USERAGENT => 'raidboard-plugin',
            // The answer is not needed. Reading at most 16 KB protects the memory.
            CURLOPT_WRITEFUNCTION => function ($curl, string $chunk): int {
                static $seen = 0;
                $seen += strlen($chunk);
                return $seen > 16384 ? 0 : strlen($chunk);
            },
        ]);
        curl_exec($curl);
        return (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    }
}
