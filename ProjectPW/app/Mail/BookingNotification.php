<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class BookingNotification extends Mailable
{
    use Queueable, SerializesModels;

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
