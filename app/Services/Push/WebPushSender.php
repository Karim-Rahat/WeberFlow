<?php

namespace App\Services\Push;

use App\Models\DeviceToken;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Sends Web Push messages to browsers: the payload is encrypted for the browser (RFC 8291)
 * and the request is signed with the server's VAPID key (RFC 8292).
 */
class WebPushSender
{
    /** DER prefix that turns a raw uncompressed P-256 point into a public key OpenSSL can read. */
    private const P256_PUBLIC_KEY_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function isConfigured(): bool
    {
        return filled(config('services.webpush.private_key'));
    }

    /**
     * The public half of the VAPID key, as browsers expect it for `applicationServerKey`.
     */
    public static function publicKey(): ?string
    {
        if (! self::isConfigured()) {
            return null;
        }

        return self::base64UrlEncode(self::rawPublicKey(self::privateKey()));
    }

    /**
     * Create a new VAPID key pair: the private key as stored in `VAPID_PRIVATE_KEY`.
     */
    public static function generatePrivateKey(): string
    {
        openssl_pkey_export(self::newKey(), $pem, null, self::openSslConfig());

        return base64_encode($pem);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return bool false when the browser has unsubscribed and the subscription should be forgotten
     */
    public function send(DeviceToken $device, array $payload): bool
    {
        $body = $this->encrypt(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $device->keys['p256dh'] ?? '', $device->keys['auth'] ?? '');
        $response = Http::withHeaders([
            'Authorization' => $this->authorization($device->token),
            'Content-Encoding' => 'aes128gcm',
            'Content-Type' => 'application/octet-stream',
            'TTL' => '86400',
            'Urgency' => 'normal',
        ])->withBody($body, 'application/octet-stream')->timeout(10)->post($device->token);

        return ! in_array($response->status(), [404, 410], true);
    }

    /**
     * Encrypt a message for one browser subscription (aes128gcm content coding, one record).
     */
    public function encrypt(string $plaintext, string $browserPublicKey, string $authSecret, ?OpenSSLAsymmetricKey $serverKey = null, ?string $salt = null): string
    {
        $browserPublic = self::base64UrlDecode($browserPublicKey);
        $auth = self::base64UrlDecode($authSecret);

        if (strlen($browserPublic) !== 65 || strlen($auth) !== 16) {
            throw new RuntimeException('The browser subscription keys are not valid.');
        }

        $serverKey ??= self::newKey();
        $serverPublic = self::rawPublicKey($serverKey);
        $salt ??= random_bytes(16);

        $sharedSecret = openssl_pkey_derive(self::publicKeyFromRaw($browserPublic), $serverKey, 32);
        $inputKey = hash_hkdf('sha256', $sharedSecret, 32, "WebPush: info\0".$browserPublic.$serverPublic, $auth);
        $contentKey = hash_hkdf('sha256', $inputKey, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $inputKey, 12, "Content-Encoding: nonce\0", $salt);

        $cipherText = openssl_encrypt($plaintext."\x02", 'aes-128-gcm', $contentKey, OPENSSL_RAW_DATA, $nonce, $tag);

        return $salt.pack('N', 4096).chr(65).$serverPublic.$cipherText.$tag;
    }

    /**
     * The VAPID header: a short-lived ES256 token for the push service's origin.
     */
    private function authorization(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        $claims = ['aud' => $parts['scheme'].'://'.$parts['host'], 'exp' => time() + 12 * 3600, 'sub' => $this->subject()];
        $unsigned = self::base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])).'.'.self::base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES));
        $privateKey = self::privateKey();
        openssl_sign($unsigned, $derSignature, $privateKey, OPENSSL_ALGO_SHA256);

        return 'vapid t='.$unsigned.'.'.self::base64UrlEncode(self::rawSignature($derSignature)).', k='.self::base64UrlEncode(self::rawPublicKey($privateKey));
    }

    private function subject(): string
    {
        $subject = (string) config('services.webpush.subject');

        return str_starts_with($subject, 'mailto:') || str_starts_with($subject, 'https://') ? $subject : 'https://'.parse_url($subject, PHP_URL_HOST);
    }

    /**
     * A fresh P-256 key. PHP on Windows only creates keys when pointed at an OpenSSL config file.
     */
    private static function newKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC, ...self::openSslConfig()]);

        if ($key === false) {
            throw new RuntimeException('OpenSSL could not create a key: '.openssl_error_string());
        }

        return $key;
    }

    /**
     * @return array{config?: string}
     */
    private static function openSslConfig(): array
    {
        if (getenv('OPENSSL_CONF') || PHP_OS_FAMILY !== 'Windows') {
            return [];
        }

        $bundled = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';

        return is_file($bundled) ? ['config' => $bundled] : [];
    }

    private static function privateKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_private(base64_decode((string) config('services.webpush.private_key')));

        if ($key === false) {
            throw new RuntimeException('VAPID_PRIVATE_KEY is not a valid key. Create one with `php artisan push:keys`.');
        }

        return $key;
    }

    private static function rawPublicKey(OpenSSLAsymmetricKey $key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];

        return "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    private static function publicKeyFromRaw(string $raw): OpenSSLAsymmetricKey
    {
        $der = hex2bin(self::P256_PUBLIC_KEY_PREFIX).$raw;
        $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n");

        if ($key === false) {
            throw new RuntimeException('The browser subscription key is not a P-256 public key.');
        }

        return $key;
    }

    /**
     * OpenSSL signs ECDSA in DER; JWTs need the two 32-byte numbers side by side.
     */
    private static function rawSignature(string $der): string
    {
        $offset = 3;
        $rLength = ord($der[$offset]);
        $r = substr($der, $offset + 1, $rLength);
        $offset += 1 + $rLength + 1;
        $sLength = ord($der[$offset]);
        $s = substr($der, $offset + 1, $sLength);

        return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT).str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }

    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
