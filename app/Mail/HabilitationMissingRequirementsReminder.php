<?php

namespace App\Mail;

use App\Models\HabilitationAffiliateSnapshot;
use App\Support\HabilitationUploadUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class HabilitationMissingRequirementsReminder extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<array{course_prosanet_id: ?int, course_name: string, status: string, expires_at: ?string, source: ?string}>  $items
     */
    public function __construct(public HabilitationAffiliateSnapshot $snapshot, public array $items) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Tienes cursos de habilitación pendientes - ProSalud');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.habilitation.missing_requirements',
            with: ['uploadUrl' => HabilitationUploadUrl::make()],
        );
    }
}
