<?php

namespace App\Enums;

enum HabilitationDocumentKind: string
{
    case Course = 'course';
    case Policy = 'policy';

    public function label(): string
    {
        return match ($this) {
            self::Course => 'Curso',
            self::Policy => 'Póliza',
        };
    }
}
