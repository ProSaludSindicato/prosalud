<?php

namespace App\Jobs;

use App\Models\HabilitationDocument;
use App\Services\Habilitation\HabilitationDocumentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessHabilitationDocumentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120];

    public function __construct(public int $documentId) {}

    public function handle(HabilitationDocumentService $service): void
    {
        $document = HabilitationDocument::query()->find($this->documentId);

        if ($document) {
            $service->process($document);
        }
    }
}
