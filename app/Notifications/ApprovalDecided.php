<?php

namespace App\Notifications;

use App\Models\Task;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ApprovalDecided extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Task $task, public string $deciderName) {}

    public function via(object $notifiable): array
    {
        $preference = $notifiable->notificationPreference;
        $channels = ($preference?->in_app_notifications ?? true) ? ['database'] : [];

        if ($preference?->assignments_email ?? true) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Approval update: '.$this->task->title)
            ->greeting('Hello '.$notifiable->name.',')
            ->line($this->deciderName.' '.$this->decisionText().' your approval request.')
            ->line($this->task->title)
            ->action('Open task', url('/app?task='.$this->task->id));
    }

    public function toArray(object $notifiable): array
    {
        return ['task_id' => $this->task->id, 'title' => $this->task->title, 'message' => $this->deciderName.' '.$this->decisionText().' your approval request.'];
    }

    private function decisionText(): string
    {
        return match ($this->task->approval_status) {
            'approved' => 'approved',
            'rejected' => 'rejected',
            default => 'requested changes on',
        };
    }
}
