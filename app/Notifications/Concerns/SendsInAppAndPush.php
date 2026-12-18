<?php

namespace App\Notifications\Concerns;

use App\Models\User;
use App\Notifications\Channels\PushChannel;
use Illuminate\Notifications\Messages\BroadcastMessage;

/**
 * The inbox entry, its live update over the websocket, and a push to the person's phone and browsers.
 */
trait SendsInAppAndPush
{
    /**
     * @return list<string>
     */
    protected function inAppChannels(object $notifiable): array
    {
        if (! ($notifiable->notificationPreference?->in_app_notifications ?? true)) {
            return [];
        }

        return $notifiable instanceof User && PushChannel::wanted($notifiable)
            ? ['database', 'broadcast', PushChannel::class]
            : ['database', 'broadcast'];
    }

    /**
     * What the open app receives over the websocket: the inbox entry plus the text and link a push would show.
     */
    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage([...$this->toArray($notifiable), ...$this->toPush($notifiable)]);
    }

    /**
     * @return array{title: string, body: string, url: string, tag: string}
     */
    protected function pushMessage(string $title, string $body, string $url): array
    {
        return ['title' => $title, 'body' => $body, 'url' => $url, 'tag' => 'weberflow-'.$this->id];
    }
}
