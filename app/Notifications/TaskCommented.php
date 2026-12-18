<?php

namespace App\Notifications;

use App\Models\Comment;
use App\Notifications\Concerns\SendsInAppAndPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class TaskCommented extends Notification implements ShouldQueue
{
    use Queueable, SendsInAppAndPush;

    public function __construct(public Comment $comment, public bool $mentioned = false) {}

    public function via(object $notifiable): array
    {
        $preference = $notifiable->notificationPreference;
        $channels = $this->inAppChannels($notifiable);
        $emailEnabled = $this->mentioned ? ($preference?->mentions_email ?? true) : ($preference?->comments_email ?? true);

        return $emailEnabled ? [...$channels, 'mail'] : $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(($this->mentioned ? 'You were mentioned: ' : 'New comment: ').$this->comment->task->title)
            ->line($this->comment->author->name.' commented on '.$this->comment->task->title.'.')
            ->line($this->comment->body)
            ->action('Open task', $this->comment->task->appUrl());
    }

    public function toArray(object $notifiable): array
    {
        return ['task_id' => $this->comment->task_id, 'comment_id' => $this->comment->id, 'mentioned' => $this->mentioned, 'message' => $this->mentioned ? 'You were mentioned in a comment.' : 'A task has a new comment.'];
    }

    /**
     * @return array{title: string, body: string, url: string, tag: string}
     */
    public function toPush(object $notifiable): array
    {
        $comment = Str::limit(trim(html_entity_decode(strip_tags((string) $this->comment->body))), 140);

        return $this->pushMessage($this->comment->task->title, $this->comment->author->name.($this->mentioned ? ' mentioned you: ' : ': ').$comment, $this->comment->task->appUrl());
    }
}
