<?php

namespace App\Notifications;

use App\Models\Task;
use App\Notifications\Concerns\SendsInAppAndPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ApprovalDecided extends Notification implements ShouldQueue
{
    use Queueable, SendsInAppAndPush;

    public function __construct(public Task $task, public string $deciderName) {}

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
            ->subject('Approval update: '.$this->task->title)
            ->greeting('Hello '.$notifiable->name.',')
            ->line($this->deciderName.' '.$this->decisionText().' your approval request.')
            ->line($this->task->title)
            ->action('Open task', $this->task->appUrl());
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

    /**
     * @return array{title: string, body: string, url: string, tag: string}
     */
    public function toPush(object $notifiable): array
    {
        return $this->pushMessage($this->task->title, $this->deciderName.' '.$this->decisionText().' your approval request.', $this->task->appUrl());
    }
}
