<?php

namespace Tests\Feature;

use App\Actions\CreateUserWithWorkspace;
use App\Models\DeviceToken;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Notifications\Channels\PushChannel;
use App\Notifications\TaskAssigned;
use App\Services\Push\WebPushSender;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.webpush.private_key' => WebPushSender::generatePrivateKey(), 'services.webpush.subject' => 'https://weberflow.example', 'services.fcm.credentials' => null]);
    }

    public function test_a_browser_can_decrypt_what_the_server_sends_it(): void
    {
        $browserKey = $this->newKey();
        $browserPublic = $this->rawPublicKey($browserKey);
        $auth = random_bytes(16);

        $body = app(WebPushSender::class)->encrypt('{"title":"Hello"}', WebPushSender::base64UrlEncode($browserPublic), WebPushSender::base64UrlEncode($auth));

        $this->assertSame('{"title":"Hello"}', $this->decryptAsBrowser($body, $browserKey, $browserPublic, $auth));
    }

    public function test_assigning_a_task_pushes_it_to_the_persons_browser_signed_with_the_server_key(): void
    {
        Http::fake(['push.example/*' => Http::response(status: 201)]);
        [$owner, $assignee, $task] = $this->assignableTask();
        $browserKey = $this->newKey();
        $device = DeviceToken::factory()->web()->for($assignee)->create([
            'token' => 'https://push.example/send/abc',
            'token_hash' => DeviceToken::hashFor('https://push.example/send/abc'),
            'keys' => ['p256dh' => WebPushSender::base64UrlEncode($this->rawPublicKey($browserKey)), 'auth' => WebPushSender::base64UrlEncode(random_bytes(16))],
        ]);

        $assignee->notify(new TaskAssigned($task));

        Http::assertSent(function (HttpRequest $request) {
            $this->assertSame('https://push.example/send/abc', $request->url());
            $this->assertSame('aes128gcm', $request->header('Content-Encoding')[0]);
            $this->assertMatchesRegularExpression('/^vapid t=[\w-]+\.[\w-]+\.[\w-]+, k='.preg_quote(WebPushSender::publicKey(), '/').'$/', $request->header('Authorization')[0]);
            $this->assertTrue($this->vapidSignatureIsValid($request->header('Authorization')[0]));

            return true;
        });
        $this->assertNotNull($device->fresh()->last_used_at);
        $this->assertSame(1, $assignee->notifications()->count());
    }

    public function test_a_browser_that_unsubscribed_is_forgotten_and_others_still_get_it(): void
    {
        Http::fake([
            'push.example/gone' => Http::response(status: 410),
            'push.example/here' => Http::response(status: 201),
        ]);
        [, $assignee, $task] = $this->assignableTask();
        foreach (['gone', 'here'] as $name) {
            $browser = $this->rawPublicKey($this->newKey());
            DeviceToken::factory()->web()->for($assignee)->create(['token' => "https://push.example/{$name}", 'token_hash' => DeviceToken::hashFor("https://push.example/{$name}"), 'keys' => ['p256dh' => WebPushSender::base64UrlEncode($browser), 'auth' => WebPushSender::base64UrlEncode(random_bytes(16))]]);
        }

        $assignee->notify(new TaskAssigned($task));

        $this->assertSame(['https://push.example/here'], $assignee->deviceTokens()->pluck('token')->all());
    }

    public function test_notifications_go_live_to_the_open_app_and_push_only_when_wanted(): void
    {
        [, $assignee, $task] = $this->assignableTask();

        $this->assertSame(['database', 'broadcast', 'mail'], (new TaskAssigned($task))->via($assignee));

        DeviceToken::factory()->web()->for($assignee)->create();
        $this->assertSame(['database', 'broadcast', PushChannel::class, 'mail'], (new TaskAssigned($task))->via($assignee->fresh()));

        $assignee->notificationPreference->update(['push_notifications' => false]);
        $this->assertSame(['database', 'broadcast', 'mail'], (new TaskAssigned($task))->via($assignee->fresh()));
    }

    public function test_inbox_notifications_link_to_their_task_and_can_all_be_read_at_once(): void
    {
        [, $assignee, $task] = $this->assignableTask();
        $assignee->notify(new TaskAssigned($task));
        $assignee->notify(new TaskAssigned($task));

        $this->actingAs($assignee)->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 2)
            ->assertJsonPath('data.0.kind', 'assigned')
            ->assertJsonPath('data.0.task.title', 'Ship the release')
            ->assertJsonPath('data.0.task.project', $task->project->name)
            ->assertJsonPath('data.0.task.url', $task->appUrl());

        $this->actingAs($assignee)->postJson('/api/v1/notifications/read-all')->assertNoContent();
        $this->actingAs($assignee)->getJson('/api/v1/notifications')->assertJsonPath('unread_count', 0);

        $task->project->update(['privacy' => 'private']);
        $this->actingAs($assignee)->getJson('/api/v1/notifications')->assertJsonPath('data.0.task', null);
    }

    public function test_people_register_and_remove_their_own_browsers_and_phones(): void
    {
        [$owner] = $this->assignableTask();
        $subscription = ['platform' => 'web', 'token' => 'https://push.example/send/xyz', 'keys' => ['p256dh' => 'BKey', 'auth' => 'secret'], 'label' => 'Chrome on Windows'];

        $this->actingAs($owner)->getJson('/api/v1/push')->assertOk()->assertJsonPath('data.web_public_key', WebPushSender::publicKey())->assertJsonPath('data.android', false);
        $this->actingAs($owner)->postJson('/api/v1/push/devices', $subscription)->assertCreated();
        $this->actingAs($owner)->postJson('/api/v1/push/devices', $subscription)->assertOk();
        $this->actingAs($owner)->postJson('/api/v1/push/devices', ['platform' => 'android', 'token' => 'fcm-token-1'])->assertCreated();
        $this->actingAs($owner)->postJson('/api/v1/push/devices', ['platform' => 'web', 'token' => 'http://insecure.example'])->assertUnprocessable();
        $this->assertSame(2, $owner->deviceTokens()->count());

        $someoneElse = User::factory()->create();
        $this->actingAs($someoneElse)->deleteJson('/api/v1/push/devices', ['token' => 'fcm-token-1'])->assertNoContent();
        $this->assertSame(2, $owner->deviceTokens()->count(), 'Nobody can remove another person\'s device.');

        $this->actingAs($owner)->deleteJson('/api/v1/push/devices', ['token' => 'fcm-token-1'])->assertNoContent();
        $this->assertSame(['web'], $owner->deviceTokens()->pluck('platform')->all());
    }

    public function test_android_phones_get_it_through_firebase(): void
    {
        $credentials = storage_path('framework/testing/firebase.json');
        @mkdir(dirname($credentials), 0777, true);
        openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, ...$this->openSslConfig()]), $pem, null, $this->openSslConfig());
        file_put_contents($credentials, json_encode(['project_id' => 'weberflow-test', 'client_email' => 'push@weberflow-test.iam.gserviceaccount.com', 'private_key' => $pem]));
        config(['services.fcm.credentials' => $credentials]);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-token']),
            'fcm.googleapis.com/*' => Http::sequence()->push(['name' => 'ok'])->push(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
        ]);
        [, $assignee, $task] = $this->assignableTask();
        DeviceToken::factory()->for($assignee)->create(['token' => 'phone-1', 'token_hash' => DeviceToken::hashFor('phone-1')]);
        DeviceToken::factory()->for($assignee)->create(['token' => 'phone-2', 'token_hash' => DeviceToken::hashFor('phone-2')]);

        $assignee->notify(new TaskAssigned($task));

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://fcm.googleapis.com/v1/projects/weberflow-test/messages:send'
            && $request->hasHeader('Authorization', 'Bearer google-token')
            && $request['message']['token'] === 'phone-1'
            && $request['message']['notification']['title'] === $task->title
            && $request['message']['data']['url'] === $task->appUrl());
        $this->assertSame(['phone-1'], $assignee->deviceTokens()->pluck('token')->all(), 'A phone Firebase no longer knows is forgotten.');
        unlink($credentials);
    }

    /** @return array{0: User, 1: User, 2: Task} */
    private function assignableTask(): array
    {
        $owner = app(CreateUserWithWorkspace::class)->handle(['name' => 'Push Owner', 'email' => 'push-owner@example.com', 'password' => 'password', 'workspace_name' => 'Push', 'timezone' => 'UTC']);
        $assignee = User::factory()->create(['current_workspace_id' => $owner->current_workspace_id]);
        $owner->currentWorkspace->members()->attach($assignee->id, ['role' => 'member', 'status' => 'active', 'joined_at' => now()]);
        $assignee->notificationPreference()->create(['assignments_email' => true]);
        $project = Project::factory()->create(['workspace_id' => $owner->current_workspace_id, 'owner_id' => $owner->id]);
        $task = Task::factory()->create(['project_id' => $project->id, 'creator_id' => $owner->id, 'assignee_id' => $assignee->id, 'title' => 'Ship the release']);

        return [$owner, $assignee, $task];
    }

    private function newKey(): OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC, ...$this->openSslConfig()]);
    }

    /** @return array{config?: string} */
    private function openSslConfig(): array
    {
        $bundled = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';

        return PHP_OS_FAMILY === 'Windows' && ! getenv('OPENSSL_CONF') && is_file($bundled) ? ['config' => $bundled] : [];
    }

    private function rawPublicKey(OpenSSLAsymmetricKey $key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];

        return "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    /**
     * What a browser does with an incoming push (RFC 8291), written independently of the sender.
     */
    private function decryptAsBrowser(string $body, OpenSSLAsymmetricKey $browserKey, string $browserPublic, string $auth): string
    {
        $salt = substr($body, 0, 16);
        $keyIdLength = ord($body[20]);
        $serverPublic = substr($body, 21, $keyIdLength);
        $encrypted = substr($body, 21 + $keyIdLength);
        $serverKey = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$serverPublic), 64, "\n")."-----END PUBLIC KEY-----\n");

        $shared = openssl_pkey_derive($serverKey, $browserKey, 32);
        $prk = hash_hmac('sha256', $shared, $auth, true);
        $ikm = substr(hash_hmac('sha256', "WebPush: info\0".$browserPublic.$serverPublic."\x01", $prk, true), 0, 32);
        $prk2 = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk2, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk2, true), 0, 12);

        $plain = openssl_decrypt(substr($encrypted, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($encrypted, -16));
        $this->assertIsString($plain);
        $this->assertSame("\x02", substr($plain, -1), 'The last record ends with the 0x02 padding delimiter.');

        return substr($plain, 0, -1);
    }

    private function vapidSignatureIsValid(string $authorization): bool
    {
        preg_match('/^vapid t=([\w-]+\.[\w-]+)\.([\w-]+), k=([\w-]+)$/', $authorization, $parts);
        $signature = WebPushSender::base64UrlDecode($parts[2]);
        $publicKey = WebPushSender::base64UrlDecode($parts[3]);
        $der = fn (string $integer): string => "\x02".chr(strlen($integer = ltrim($integer, "\0") === '' ? "\0" : (ord(ltrim($integer, "\0")[0]) > 127 ? "\0".ltrim($integer, "\0") : ltrim($integer, "\0")))).$integer;
        $sequence = $der(substr($signature, 0, 32)).$der(substr($signature, 32));
        $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$publicKey), 64, "\n")."-----END PUBLIC KEY-----\n");
        $claims = json_decode(WebPushSender::base64UrlDecode(explode('.', $parts[1])[1]), true);

        return openssl_verify($parts[1], "\x30".chr(strlen($sequence)).$sequence, $key, OPENSSL_ALGO_SHA256) === 1
            && $claims['aud'] === 'https://push.example'
            && $claims['sub'] === 'https://weberflow.example';
    }
}
