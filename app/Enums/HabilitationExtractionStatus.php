<?php

namespace App\Enums;

enum HabilitationExtractionStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
}
