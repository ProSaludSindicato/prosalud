<?php

namespace App\Enums;

enum HabilitationDocumentStatus: string
{
    case Received = 'received';
    case Processing = 'processing';
    case PreValidated = 'pre_validated';
    case NeedsReview = 'needs_review';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Received => 'Recibido',
            self::Processing => 'En procesamiento',
            self::PreValidated => 'Prevalidado',
            self::NeedsReview => 'Requiere revisión',
            self::Approved => 'Aprobado',
            self::Rejected => 'Rechazado',
        };
    }

    public function isReviewable(): bool
    {
        return in_array($this, [self::PreValidated, self::NeedsReview], true);
    }
}
