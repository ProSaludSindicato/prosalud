<?php

namespace App\Services\Habilitation;

use App\Contracts\HabilitationExpirationSource;
use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use App\Mail\HabilitationExpirationReminder;
use App\Mail\HabilitationMissingRequirementsReminder;
use App\Mail\HabilitationWeeklyDigest;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use App\Models\HabilitationReminderLog;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

class HabilitationReminderService
{
    private const UPCOMING_DAYS = 30;

    private const RECENT_SUBMISSION_DAYS = 30;

    public function __construct(
        private HabilitationExpirationSource $source,
        private HabilitationExcelExportService $excelExportService,
        private HabilitationCatalogService $catalog,
        private HabilitationComplianceService $complianceService,
    ) {}

    /**
     * Actualiza la copia local de afiliados (hospital y cargo) y de sus vencimientos desde la fuente configurada.
     *
     * @return array{affiliates: int, synced: int, removed: int}
     */
    public function syncExpirations(): array
    {
        $startedAt = now();
        $affiliates = 0;
        $synced = 0;

        foreach ($this->source->fetch() as $record) {
            $affiliate = $record['affiliate'];

            HabilitationAffiliateSnapshot::query()->updateOrCreate(
                ['document_number' => $affiliate['document_number']],
                [
                    'document_type' => $affiliate['document_type'],
                    'full_name' => $affiliate['full_name'],
                    'email' => $affiliate['email'],
                    'hospital' => $affiliate['hospital'],
                    'process' => $affiliate['process'],
                    'synced_at' => $startedAt,
                ],
            );
            $affiliates++;

            foreach ($record['items'] as $item) {
                $courseType = $item['kind'] === HabilitationDocumentKind::Course->value ? $this->catalog->matchCourseType($item['item_name']) : null;

                HabilitationExpiration::query()->updateOrCreate(
                    [
                        'document_number' => $affiliate['document_number'],
                        'kind' => $item['kind'],
                        'item_name' => $item['item_name'],
                    ],
                    [
                        'document_type' => $affiliate['document_type'],
                        'full_name' => $affiliate['full_name'],
                        'email' => $affiliate['email'],
                        'habilitation_course_type_id' => $courseType?->id,
                        'issued_at' => $item['issued_at'],
                        'expires_at' => $item['expires_at'],
                        // ProSanet registra los cursos sin vencimiento con la misma fecha de expedición y vencimiento.
                        'has_registered_expiration' => $item['issued_at'] === null || $item['issued_at'] !== $item['expires_at'],
                        'source_status' => $item['source_status'],
                        'synced_at' => $startedAt,
                    ],
                );
                $synced++;
            }
        }

        $removed = HabilitationExpiration::query()->where('synced_at', '<', $startedAt)->delete();
        HabilitationAffiliateSnapshot::query()->where('synced_at', '<', $startedAt)->delete();

        return ['affiliates' => $affiliates, 'synced' => $synced, 'removed' => $removed];
    }

    /**
     * Envía los recordatorios de las etapas configuradas (30, 15, 7, 1 y 0 días) sin duplicar envíos.
     *
     * @return array{sent: int, failed: int, skipped: int}
     */
    public function sendDueReminders(CarbonInterface $today, bool $dryRun = false): array
    {
        $stages = config('habilitation.reminder_stages');
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];

        $expirations = HabilitationExpiration::query()
            ->whereNotNull('email')
            ->where('has_registered_expiration', true)
            ->whereBetween('expires_at', [$today->toDateString(), $today->copy()->addDays(max($stages))->toDateString()])
            ->get();

        foreach ($expirations as $expiration) {
            $daysLeft = $this->daysLeft($today, $expiration);

            if (! in_array($daysLeft, $stages, true)) {
                continue;
            }

            $log = HabilitationReminderLog::query()->firstOrNew([
                'habilitation_expiration_id' => $expiration->id,
                'stage' => (string) $daysLeft,
                'expires_at' => $expiration->expires_at->toDateString(),
            ]);

            if ($log->exists && $log->status === HabilitationReminderLog::STATUS_SENT) {
                $result['skipped']++;

                continue;
            }

            if ($this->hasRecentSubmission($expiration, $today)) {
                $result['skipped']++;

                continue;
            }

            if ($dryRun) {
                $result['sent']++;

                continue;
            }

            $this->deliver($log, $expiration->email, fn () => Mail::to($expiration->email)->send(new HabilitationExpirationReminder($expiration, $daysLeft)))
                ? $result['sent']++
                : $result['failed']++;
        }

        return $result;
    }

    /**
     * Envía al equipo interno el resumen semanal con el Excel de vencidos y próximos a vencer.
     *
     * @return array{recipients: int, expired: int, upcoming: int}
     */
    public function sendWeeklyDigest(CarbonInterface $today, bool $dryRun = false): array
    {
        $expirations = HabilitationExpiration::query()
            ->where('has_registered_expiration', true)
            ->where('expires_at', '<=', $today->copy()->addDays(self::UPCOMING_DAYS)->toDateString())
            ->orderBy('expires_at')
            ->get();

        $summary = [
            'expired' => $expirations->filter(fn (HabilitationExpiration $expiration) => $expiration->expires_at->lt($today->copy()->startOfDay()))->count(),
            'upcoming' => $expirations->filter(fn (HabilitationExpiration $expiration) => $expiration->expires_at->gte($today->copy()->startOfDay()))->count(),
            'pending_review' => HabilitationDocument::query()->whereIn('status', [HabilitationDocumentStatus::PreValidated, HabilitationDocumentStatus::NeedsReview])->count(),
            'pending_export' => HabilitationDocument::query()->where('status', HabilitationDocumentStatus::Approved)->whereNull('exported_at')->count(),
        ];
        $pendingRequirements = $this->complianceService->forAll(today: $today)->filter(fn (array $row) => $row['compliance']['pending'] > 0)->values();
        $summary['pending_requirements'] = $pendingRequirements->count();

        $recipients = $this->digestRecipients();

        if (! $dryRun && $recipients !== []) {
            $spreadsheet = $this->excelExportService->expirationsSpreadsheet($expirations, $pendingRequirements);
            $fileName = 'vencimientos-habilitacion-'.$today->format('Y-m-d').'.xlsx';

            foreach ($recipients as $recipient) {
                $log = HabilitationReminderLog::query()->firstOrNew([
                    'habilitation_expiration_id' => null,
                    'stage' => HabilitationReminderLog::STAGE_WEEKLY_DIGEST,
                    'recipient' => $recipient,
                    'expires_at' => $today->toDateString(),
                ]);

                if (! ($log->exists && $log->status === HabilitationReminderLog::STATUS_SENT)) {
                    $this->deliver($log, $recipient, fn () => Mail::to($recipient)->send(new HabilitationWeeklyDigest($summary, $spreadsheet, $fileName)));
                }
            }
        }

        return ['recipients' => count($recipients), 'expired' => $summary['expired'], 'upcoming' => $summary['upcoming'], 'pending_requirements' => $summary['pending_requirements']];
    }

    /**
     * Recordatorio mensual al afiliado con los cursos obligatorios de su cargo que le faltan o están vencidos.
     *
     * @return array{sent: int, failed: int, skipped: int}
     */
    public function sendMissingRequirementReminders(CarbonInterface $today, bool $dryRun = false): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $period = $today->copy()->startOfMonth()->toDateString();

        $rows = $this->complianceService
            ->forAll(fn ($query) => $query->whereNotNull('email'), $today)
            ->filter(fn (array $row) => $row['compliance']['pending'] > 0);

        foreach ($rows as $row) {
            $snapshot = $row['snapshot'];
            $log = HabilitationReminderLog::query()->firstOrNew([
                'habilitation_expiration_id' => null,
                'stage' => HabilitationReminderLog::STAGE_MISSING_MONTHLY,
                'recipient' => $snapshot->email,
                'expires_at' => $period,
            ]);

            if ($log->exists && $log->status === HabilitationReminderLog::STATUS_SENT) {
                $result['skipped']++;

                continue;
            }

            if ($dryRun) {
                $result['sent']++;

                continue;
            }

            $pendingItems = collect($row['compliance']['items'])->whereIn('status', HabilitationComplianceService::PENDING_STATUSES)->values()->all();

            $this->deliver($log, $snapshot->email, fn () => Mail::to($snapshot->email)->send(new HabilitationMissingRequirementsReminder($snapshot, $pendingItems)))
                ? $result['sent']++
                : $result['failed']++;
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    public function digestRecipients(): array
    {
        $configured = config('habilitation.digest_recipients');

        if ($configured !== []) {
            return $configured;
        }

        try {
            return User::permission('habilitation.manage')
                ->whereNotNull('email')
                ->pluck('email')
                ->unique()
                ->values()
                ->all();
        } catch (PermissionDoesNotExist) {
            return [];
        }
    }

    private function daysLeft(CarbonInterface $today, HabilitationExpiration $expiration): int
    {
        return (int) $today->copy()->startOfDay()->diffInDays($expiration->expires_at->copy()->startOfDay(), false);
    }

    /**
     * Evita recordar a quien ya cargó un documento del mismo tipo recientemente y no fue rechazado.
     */
    private function hasRecentSubmission(HabilitationExpiration $expiration, CarbonInterface $today): bool
    {
        return HabilitationDocument::query()
            ->where('document_number', $expiration->document_number)
            ->where('kind', $expiration->kind)
            ->where('status', '!=', HabilitationDocumentStatus::Rejected)
            ->where('created_at', '>=', $today->copy()->subDays(self::RECENT_SUBMISSION_DAYS))
            ->exists();
    }

    private function deliver(HabilitationReminderLog $log, string $recipient, callable $send): bool
    {
        try {
            $send();
            $log->fill(['recipient' => $recipient, 'status' => HabilitationReminderLog::STATUS_SENT, 'error' => null, 'sent_at' => now()])->save();

            return true;
        } catch (\Throwable $exception) {
            Log::warning('No se pudo enviar el recordatorio de habilitación', [
                'stage' => $log->stage,
                'error' => $exception->getMessage(),
            ]);

            $log->fill(['recipient' => $recipient, 'status' => HabilitationReminderLog::STATUS_FAILED, 'error' => $exception->getMessage()])->save();

            return false;
        }
    }
}
