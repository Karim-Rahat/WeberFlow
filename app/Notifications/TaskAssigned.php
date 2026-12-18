<?php

namespace App\Notifications;

use App\Models\Task;
use App\Notifications\Concerns\SendsInAppAndPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TaskAssigned extends Notification implements ShouldQueue
{
    use Queueable, SendsInAppAndPush;

    public function __construct(public Task $task) {}

    public function via(object $notifiable): array
    {
        $preference = $notifiable->notificationPreference;
        $channels = $this->inAppChannels($notifiable);

        if ($preference?->assignments_email ?? true) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('New task: '.$this->task->title)
            ->greeting('Hello '.$notifiable->name.',')
            ->line('You were assigned a task in WeberFlow.')
            ->line($this->task->title)
            ->action('Open task', $this->task->appUrl());
    }

    public function toArray(object $notifiable): array
    {
        return ['task_id' => $this->task->id, 'title' => $this->task->title, 'message' => 'You were assigned a task.'];
    }

    /**
     * @return array{title: string, body: string, url: string, tag: string}
     */
    public function toPush(object $notifiable): array
    {
        return $this->pushMessage($this->task->title, 'You were assigned this task.', $this->task->appUrl());
    }
}
