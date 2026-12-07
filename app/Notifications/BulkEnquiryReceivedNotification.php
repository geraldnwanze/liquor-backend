<?php

namespace App\Notifications;

use App\Models\BulkEnquiry;
use App\Notifications\Concerns\RetriesWithDelay;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the shop a quote is wanted. Nothing the sender typed freely is put in the email, so the public form cannot
 * be used to send staff a message or a link of the sender's choosing; they read those in the admin.
 */
class BulkEnquiryReceivedNotification extends Notification implements ShouldQueue
{
    use Queueable, RetriesWithDelay;

    public function __construct(public BulkEnquiry $enquiry) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $about = $this->enquiry->event_type->label();
        $date = $this->enquiry->event_date?->format('j F Y') ?? 'no date given';

        return (new MailMessage)
            ->subject("New bulk order enquiry: {$about}")
            ->line("Someone asked for a quote. Event: {$about} ({$date}).")
            ->action('Open enquiries', rtrim((string) config('app.frontend_url'), '/').'/admin/enquiries')
            ->line('Reply soon: people usually ask more than one shop.');
    }
}
