<?php

namespace App\Mail;

use App\Models\HabilitationExpiration;
use App\Support\HabilitationUploadUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class HabilitationExpirationReminder extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public HabilitationExpiration $expiration, public int $daysLeft) {}

    public function envelope(): Envelope
    {
        $when = $this->daysLeft > 0 ? "vence en {$this->daysLeft} ".($this->daysLeft === 1 ? 'día' : 'días') : 'vence hoy';

        return new Envelope(subject: "Tu {$this->expiration->kind->label()} {$this->expiration->item_name} {$when} - ProSalud");
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.habilitation.expiration_reminder',
            with: ['uploadUrl' => HabilitationUploadUrl::make()],
        );
    }
}
