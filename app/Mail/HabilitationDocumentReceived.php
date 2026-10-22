<?php

namespace App\Mail;

use App\Models\HabilitationDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class HabilitationDocumentReceived extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public HabilitationDocument $document) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Recibimos tu documento de habilitación - ProSalud');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.habilitation.document_received');
    }
}
