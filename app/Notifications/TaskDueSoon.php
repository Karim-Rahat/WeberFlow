<?php

namespace App\Notifications;

use App\Models\Task;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TaskDueSoon extends Notification implements ShouldQueue
{
    use Queueable;

    /** @var int */
    public $tries = 3;

    /** @var list<int> */
    public $backoff = [60, 300];

    public function __construct(public Task $task) {}

    public function via(object $notifiable): array
    {
        $preference = $notifiable->notificationPreference;
        $channels = ($preference?->in_app_notifications ?? true) ? ['database'] : [];

        if ($preference?->deadlines_email ?? true) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Due soon: '.$this->task->title)
            ->greeting('Hello '.$notifiable->name.',')
            ->line('This task is due '.$this->dueText().'.')
            ->line($this->task->title)
            ->action('Open task', url('/app?task='.$this->task->id));
    }

    public function toArray(object $notifiable): array
    {
        return ['task_id' => $this->task->id, 'title' => $this->task->title, 'message' => 'Due '.$this->dueText().'.'];
    }

    private function dueText(): string
    {
        return $this->task->due_date?->isToday() ? 'today' : 'tomorrow';
    }
}
