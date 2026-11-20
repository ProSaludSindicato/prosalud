<?php

namespace App\Services\Habilitation;

use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use App\Models\HabilitationExportBatch;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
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
    private const TEMPLATE_PATH = 'templates/habilitation/Formato_Importacion_Cursos.xlsx';

    private const POLICY_PROSANET_ID = 46;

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
     * Excel del resumen semanal: vencimientos vencidos y próximos, y afiliados con cursos obligatorios pendientes.
     *
     * @param  Collection<int, HabilitationExpiration>  $expirations
     * @param  Collection<int, array{snapshot: HabilitationAffiliateSnapshot, compliance: array<string, mixed>}>|null  $pendingRequirements
     */
    public function expirationsSpreadsheet(Collection $expirations, ?Collection $pendingRequirements = null): string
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

        if ($pendingRequirements !== null) {
            $pendingSheet = $spreadsheet->createSheet();
            $pendingSheet->setTitle('Requisitos pendientes');
            $statusLabels = [HabilitationComplianceService::STATUS_MISSING => 'Faltante', HabilitationComplianceService::STATUS_EXPIRED => 'Vencido'];

            $pendingRows = $pendingRequirements->flatMap(fn (array $row) => collect($row['compliance']['items'])
                ->whereIn('status', HabilitationComplianceService::PENDING_STATUSES)
                ->map(fn (array $item) => [
                    $row['snapshot']->document_number,
                    $row['snapshot']->full_name,
                    $row['snapshot']->hospital,
                    $row['snapshot']->process,
                    $row['compliance']['profile']['name'] ?? '',
                    "{$item['course_prosanet_id']}:{$item['course_name']}",
                    $statusLabels[$item['status']] ?? $item['status'],
                    $item['expires_at'] ? Carbon::parse($item['expires_at'])->format('d/m/Y') : '',
                ]))->values()->all();

            $this->fillSheet($pendingSheet, ['Número documento', 'Nombre', 'Hospital', 'Cargo', 'Perfil', 'Curso', 'Estado', 'Venció'], $pendingRows);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $this->render($spreadsheet);
    }

    /**
     * Lote en el formato de importación de ProSanet: hoja "Datos" con documento, curso ("id:NOMBRE"),
     * fecha de expedición y de vencimiento (dd/mm/aaaa, como texto). Las pólizas se cargan como el
     * curso 46 con su vigencia; los cursos sin vencimiento repiten la fecha de expedición.
     *
     * @param  Collection<int, HabilitationDocument>  $documents
     */
    private function batchSheet(Collection $documents): Spreadsheet
    {
        $spreadsheet = IOFactory::load(resource_path(self::TEMPLATE_PATH));
        $sheet = $spreadsheet->getSheetByName('Datos') ?? $spreadsheet->getSheet(0);
        $sheet->removeRow(2, max(1, $sheet->getHighestRow() - 1));

        foreach ($documents->values() as $index => $document) {
            [$course, $start, $end] = $this->prosanetRow($document);
            $row = $index + 2;

            foreach (['A' => $document->document_number, 'B' => $course, 'C' => $start, 'D' => $end] as $column => $value) {
                $sheet->setCellValueExplicit("{$column}{$row}", (string) $value, DataType::TYPE_STRING);
            }
        }

        $spreadsheet->setActiveSheetIndex($spreadsheet->getIndex($sheet));

        return $spreadsheet;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function prosanetRow(HabilitationDocument $document): array
    {
        $data = $document->effectiveData();

        if ($document->kind === HabilitationDocumentKind::Policy) {
            $course = HabilitationCourseType::query()->where('prosanet_id', self::POLICY_PROSANET_ID)->first()?->prosanetLabel()
                ?? self::POLICY_PROSANET_ID.':POLIZA DE RESPONSABILIDAD CIVIL';
            $start = $this->formatDate($data['valid_from'] ?? $data['issued_at'] ?? null);

            return [$course, $start, $this->formatDate($data['valid_until'] ?? $data['expires_at'] ?? null) ?: $start];
        }

        $courseType = isset($data['course_prosanet_id'])
            ? HabilitationCourseType::query()->where('prosanet_id', (int) $data['course_prosanet_id'])->first()
            : null;
        $start = $this->formatDate($data['issued_at'] ?? null);

        return [$courseType?->prosanetLabel() ?? (string) ($data['course_name'] ?? ''), $start, $this->formatDate($data['expires_at'] ?? null) ?: $start];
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
        return $date ? Carbon::parse($date)->format('d/m/Y') : '';
    }
}
