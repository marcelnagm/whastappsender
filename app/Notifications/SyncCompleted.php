<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SyncCompleted extends Notification
{
    use Queueable;

    /**
     * Create a new notification instance.
     *
     * @return void
     */

    private $count;

    private $skipped;
    private $failed;

    /**
     * @param int $count   contacts created or updated
     * @param int $skipped contacts that were already saved and unchanged
     * @param int $failed  contacts in blocks that could not be processed (the sync can simply be run again)
     */
    public function __construct($count, $skipped = 0, $failed = 0)
    {
        $this->count = $count;
        $this->skipped = $skipped;
        $this->failed = $failed;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @param  mixed  $notifiable
     * @return array
     */
    public function via($notifiable)
    {
        return ['database'];
    }

    /**
     * Get the mail representation of the notification.
     *
     * @param  mixed  $notifiable
     * @return \Illuminate\Notifications\Messages\MailMessage
     */
    public function toMail($notifiable)
    {
        return (new MailMessage)
            ->line('The introduction to the notification.')
            ->action('Notification Action', url('/'))
            ->line('Thank you for using our application!');
    }

    /**
     * Get the array representation of the notification.
     *
     * @param  mixed  $notifiable
     * @return array
     */
    public function toArray($notifiable)
    {
        return [
            'title' => 'Sync completed',
            'message' => "Successfully synced {$this->count} contacts.",
            'count' => $this->count,
            'skipped' => $this->skipped,
            'failed' => $this->failed,
            'icon' => 'fas fa-user-check'
        ];
    }

    public function toDatabase($notifiable)
    {
        return [
            'message' => $this->summary(),
            'count' => $this->count,
            'skipped' => $this->skipped,
            'failed' => $this->failed,
            'finished_at' => now()->toDateTimeString(),
        ];
    }

    private function summary(): string
    {
        $text = __('Contact sync finished: :count saved, :skipped already up to date.', ['count' => $this->count, 'skipped' => $this->skipped]);
        if ($this->failed > 0) {
            $text .= ' ' . __(':failed could not be processed: run the sync again, only the missing ones are added.', ['failed' => $this->failed]);
        }

        return $text;
    }
}
