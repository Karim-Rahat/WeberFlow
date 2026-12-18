<?php

namespace App\Notifications\Channels;

use App\Models\DeviceToken;
use App\Models\User;
use App\Services\Push\FcmSender;
use App\Services\Push\WebPushSender;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers a notification to every phone and browser the person turned push on for.
 * A device that has gone away is forgotten; one that fails for another reason is kept for next time.
 */
class PushChannel
{
    public function __construct(private WebPushSender $webPush, private FcmSender $fcm) {}

    public function send(User $notifiable, Notification $notification): void
    {
        if (! method_exists($notification, 'toPush')) {
            return;
        }

        /** @var array{title: string, body: string, url: string, tag: string} $payload */
        $payload = $notification->toPush($notifiable);

        foreach ($notifiable->deviceTokens as $device) {
            try {
                $stillThere = match ($device->platform) {
                    'web' => WebPushSender::isConfigured() ? $this->webPush->send($device, $payload) : true,
                    'android' => FcmSender::isConfigured() ? $this->fcm->send($device, $payload) : true,
                    default => true,
                };
            } catch (Throwable $exception) {
                Log::warning('Push notification not delivered', ['device' => $device->id, 'error' => $exception->getMessage()]);

                continue;
            }

            $stillThere ? $device->forceFill(['last_used_at' => now()])->save() : $device->delete();
        }
    }

    /**
     * Whether a person should get push notifications at all: they turned it on and have somewhere to get them.
     */
    public static function wanted(User $notifiable): bool
    {
        return ($notifiable->notificationPreference?->push_notifications ?? true)
            && $notifiable->deviceTokens()->whereIn('platform', DeviceToken::PLATFORMS)->exists();
    }
}
