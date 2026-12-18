<?php

namespace App\Services\Push;

use App\Models\DeviceToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Sends push notifications to the Android app through Firebase Cloud Messaging (HTTP v1 API),
 * signing in with the Firebase service account named in FIREBASE_CREDENTIALS.
 */
class FcmSender
{
    public static function isConfigured(): bool
    {
        $path = config('services.fcm.credentials');

        return filled($path) && is_file($path);
    }

    /**
     * @param  array{title: string, body: string, url: string, tag: string}  $payload
     * @return bool false when the app was uninstalled or its token expired, so it should be forgotten
     */
    public function send(DeviceToken $device, array $payload): bool
    {
        $credentials = $this->credentials();
        $response = Http::withToken($this->accessToken($credentials))->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send", ['message' => [
                'token' => $device->token,
                'notification' => ['title' => $payload['title'], 'body' => $payload['body']],
                'data' => ['url' => $payload['url'], 'tag' => $payload['tag']],
                'android' => ['priority' => 'high', 'notification' => ['tag' => $payload['tag']]],
            ]]);

        $error = $response->json('error.details.0.errorCode') ?? $response->json('error.status');

        return ! ($response->status() === 404 || $error === 'UNREGISTERED');
    }

    /**
     * @return array{project_id: string, client_email: string, private_key: string, token_uri?: string}
     */
    private function credentials(): array
    {
        $credentials = json_decode((string) file_get_contents((string) config('services.fcm.credentials')), true);

        if (! isset($credentials['project_id'], $credentials['client_email'], $credentials['private_key'])) {
            throw new RuntimeException('FIREBASE_CREDENTIALS must point to a Firebase service account key file.');
        }

        return $credentials;
    }

    /**
     * A Google access token for the service account, reused until shortly before it expires.
     *
     * @param  array{client_email: string, private_key: string, token_uri?: string}  $credentials
     */
    private function accessToken(array $credentials): string
    {
        return Cache::remember('fcm-access-token:'.md5($credentials['client_email']), now()->addMinutes(50), function () use ($credentials): string {
            $tokenUri = $credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token';
            $now = time();
            $unsigned = WebPushSender::base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.WebPushSender::base64UrlEncode(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ], JSON_UNESCAPED_SLASHES));
            openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256);

            return Http::asForm()->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned.'.'.WebPushSender::base64UrlEncode($signature),
            ])->throw()->json('access_token');
        });
    }
}
