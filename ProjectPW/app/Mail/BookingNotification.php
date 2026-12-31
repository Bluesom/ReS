<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class BookingNotification extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(
        public string $notificationSubject,
        public string $body
    ) {}

    public function build(): self
    {
        return $this->subject($this->notificationSubject)
            ->text('emails.booking-notification', ['body' => $this->body]);
    }
}
