<?php

namespace App\Services\Habilitation;

use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use App\Models\HabilitationExportBatch;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Genera los archivos Excel de documentos de habilitación.
 *
 * Las columnas del lote para ProSanet son provisionales hasta recibir el formato oficial de ProSalud.
 */
class HabilitationExcelExportService
{
    private const BATCH_HEADERS = [
        'Tipo documento', 'Número documento', 'Nombre completo', 'Proceso', 'Tipo',
        'Curso / Aseguradora', 'Número póliza', 'Monto asegurado', 'Fecha expedición', 'Fecha vencimiento',
        'Aprobado por', 'Fecha aprobación', 'Radicado',
    ];

    public function __construct(private HabilitationDocumentService $documentService) {}

    /**
     * Exporta los documentos aprobados que aún no se han exportado y los marca con el lote generado.
     */
    public function exportApproved(User $user): ?HabilitationExportBatch
    {
        $documents = HabilitationDocument::query()
            ->with('reviewer:id,name')
            ->where('status', HabilitationDocumentStatus::Approved)
            ->whereNull('exported_at')
            ->orderBy('reviewed_at')
            ->get();

        if ($documents->isEmpty()) {
            return null;
        }

        $disk = config('habilitation.storage_disk');
        $path = 'habilitation/exports/lote-'.now()->format('Ymd-His').'.xlsx';
        Storage::disk($disk)->put($path, $this->render($this->batchSheet($documents)));

        return DB::transaction(function () use ($documents, $user, $disk, $path) {
            $batch = HabilitationExportBatch::query()->create([
                'user_id' => $user->id,
                'documents_count' => $documents->count(),
                'disk' => $disk,
                'path' => $path,
            ]);

            foreach ($documents as $document) {
                $document->update(['export_batch_id' => $batch->id, 'exported_at' => now()]);
                $this->documentService->log($document, 'exported', user: $user, meta: ['batch_id' => $batch->id]);
            }

            return $batch;
        });
    }

    /**
     * Excel con los vencimientos vencidos y próximos (resumen semanal).
     *
     * @param  Collection<int, HabilitationExpiration>  $expirations
     */
    public function expirationsSpreadsheet(Collection $expirations): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Vencimientos');

        $rows = $expirations->map(fn (HabilitationExpiration $expiration) => [
            $expiration->document_type,
            $expiration->document_number,
            $expiration->full_name,
            $expiration->email,
            $expiration->kind->label(),
            $expiration->item_name,
            $expiration->expires_at->format('d/m/Y'),
            (int) today()->diffInDays($expiration->expires_at, false),
        ])->all();

        $this->fillSheet($sheet, ['Tipo documento', 'Número documento', 'Nombre', 'Correo', 'Tipo', 'Curso / Aseguradora', 'Vence', 'Días restantes'], $rows);

        return $this->render($spreadsheet);
    }

    /**
     * @param  Collection<int, HabilitationDocument>  $documents
     */
    private function batchSheet(Collection $documents): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Documentos aprobados');

        $rows = $documents->map(function (HabilitationDocument $document) {
            $data = $document->effectiveData();
            $isCourse = $document->kind === HabilitationDocumentKind::Course;

            return [
                $document->document_type,
                $document->document_number,
                $document->full_name,
                $document->process,
                $document->kind->label(),
                $isCourse ? ($data['course_name'] ?? '') : ($data['insurer_canonical'] ?? $data['insurer'] ?? ''),
                $isCourse ? '' : ($data['policy_number'] ?? ''),
                $isCourse ? '' : ($data['insured_amount'] ?? ''),
                $this->formatDate($data['issued_at'] ?? null),
                $this->formatDate($data['expires_at'] ?? null) ?: ($isCourse ? 'Sin vencimiento' : ''),
                $document->reviewer?->name,
                $document->reviewed_at?->timezone('America/Bogota')->format('d/m/Y H:i'),
                'HAB-'.str_pad((string) $document->id, 6, '0', STR_PAD_LEFT),
            ];
        })->all();

        $this->fillSheet($sheet, self::BATCH_HEADERS, $rows);
        $sheet->getStyle('H2:H'.(count($rows) + 1))->getNumberFormat()->setFormatCode('#,##0');

        return $spreadsheet;
    }

    /**
     * @param  list<string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function fillSheet(Worksheet $sheet, array $headers, array $rows): void
    {
        $sheet->fromArray($headers, null, 'A1');
        $sheet->fromArray($rows, null, 'A2', true);

        $lastColumn = $sheet->getHighestColumn();
        $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '00529B']],
        ]);
        $sheet->freezePane('A2');

        foreach (range('A', $lastColumn) as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
    }

    private function render(Spreadsheet $spreadsheet): string
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'habilitation_');

        try {
            (new Xlsx($spreadsheet))->save($tempFile);

            return (string) file_get_contents($tempFile);
        } finally {
            @unlink($tempFile);
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function formatDate(?string $date): string
    {
        return $date ? \Carbon\Carbon::parse($date)->format('d/m/Y') : '';
    }
}
