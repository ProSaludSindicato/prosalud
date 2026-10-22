<?php

namespace App\Mail;

use App\Enums\HabilitationDocumentStatus;
use App\Models\HabilitationDocument;
use App\Support\HabilitationUploadUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class HabilitationDocumentReviewed extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public HabilitationDocument $document) {}

    public function envelope(): Envelope
    {
        $result = $this->isApproved() ? 'aprobado' : 'rechazado';

        return new Envelope(subject: "Tu documento de habilitación fue {$result} - ProSalud");
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.habilitation.document_reviewed',
            with: [
                'approved' => $this->isApproved(),
                'uploadUrl' => HabilitationUploadUrl::make(),
            ],
        );
    }

    private function isApproved(): bool
    {
        return $this->document->status === HabilitationDocumentStatus::Approved;
    }
}
