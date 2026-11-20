<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class HabilitationWeeklyDigest extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array{expired: int, upcoming: int, pending_review: int, pending_export: int, pending_requirements?: int}  $summary
     */
    public function __construct(public array $summary, public string $spreadsheet, public string $fileName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Resumen semanal de vencimientos de habilitación - ProSalud');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.habilitation.weekly_digest');
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->spreadsheet, $this->fileName)
                ->withMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ];
    }
}
