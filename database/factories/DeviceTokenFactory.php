<?php

namespace Database\Factories;

use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeviceToken>
 */
class DeviceTokenFactory extends Factory
{
    public function definition(): array
    {
        $token = fake()->sha256().':'.fake()->uuid();

        return [
            'user_id' => User::factory(),
            'platform' => 'android',
            'token' => $token,
            'token_hash' => DeviceToken::hashFor($token),
            'label' => 'Android phone',
        ];
    }

    public function web(): static
    {
        return $this->state(function (): array {
            $endpoint = 'https://fcm.googleapis.com/fcm/send/'.fake()->uuid();

            return ['platform' => 'web', 'token' => $endpoint, 'token_hash' => DeviceToken::hashFor($endpoint), 'keys' => ['p256dh' => 'key', 'auth' => 'auth'], 'label' => 'Chrome'];
        });
    }
}
