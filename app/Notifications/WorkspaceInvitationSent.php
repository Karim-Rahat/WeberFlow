<?php

namespace App\Notifications;

use App\Models\WorkspaceInvitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent straight away (not queued) so the person inviting knows at once whether the email went out.
 */
class WorkspaceInvitationSent extends Notification
{
    public function __construct(public WorkspaceInvitation $invitation) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $inviter = $this->invitation->inviter?->name ?? 'A teammate';
        $workspace = $this->invitation->workspace->name;

        return (new MailMessage)
            ->subject("{$inviter} invited you to {$workspace} on WeberFlow")
            ->greeting('Hello,')
            ->line("{$inviter} invited you to join the {$workspace} workspace on WeberFlow as a {$this->invitation->role}.")
            ->line("Create your account with this email address ({$this->invitation->email}) and you will be added automatically.")
            ->action('Join '.$workspace, route('app', ['invite' => $this->invitation->email]))
            ->line('If you already have an account under this email, just sign in.');
    }
}
