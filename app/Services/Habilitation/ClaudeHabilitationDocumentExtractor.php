<?php

namespace App\Services\Habilitation;

use App\Contracts\HabilitationDocumentExtractor;
use App\Enums\HabilitationDocumentKind;
use App\Exceptions\HabilitationExtractionException;
use App\Models\HabilitationDocument;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Extrae los datos de certificados de cursos y pólizas con la API de Claude (Messages API).
 *
 * Se usa structured outputs (output_config.format) para recibir JSON válido y
 * fallbacks "default" para que una negativa del modelo se reintente en el servidor.
 */
class ClaudeHabilitationDocumentExtractor implements HabilitationDocumentExtractor
{
    private const API_VERSION = '2023-06-01';

    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /**
     * @var array<string, list<string>>
     */
    private const FIELDS = [
        'course' => ['course_name', 'holder_name', 'holder_document', 'issuer', 'issued_at', 'expires_at'],
        'policy' => ['policy_number', 'insurer', 'insured_name', 'insured_document', 'insured_amount', 'issued_at', 'expires_at'],
    ];

    public function extract(HabilitationDocument $document): array
    {
        $apiKey = config('services.anthropic.api_key');

        if (blank($apiKey)) {
            throw new HabilitationExtractionException('No hay API key de Anthropic configurada.');
        }

        $contents = Storage::disk($document->file_disk)->get($document->file_path);

        if ($contents === null) {
            throw new HabilitationExtractionException('No se encontró el archivo del documento.');
        }

        $kind = $document->kind->value;

        try {
            $response = Http::baseUrl(rtrim((string) config('services.anthropic.base_url'), '/'))
                ->timeout((int) config('services.anthropic.timeout', 60))
                ->withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => self::API_VERSION,
                    'anthropic-beta' => self::FALLBACK_BETA,
                ])
                ->post('/v1/messages', [
                    'model' => config('services.anthropic.model'),
                    'max_tokens' => 2048,
                    'fallbacks' => 'default',
                    'system' => $this->systemPrompt($document->kind),
                    'output_config' => [
                        'effort' => 'medium',
                        'format' => [
                            'type' => 'json_schema',
                            'schema' => $this->schema($kind),
                        ],
                    ],
                    'messages' => [[
                        'role' => 'user',
                        'content' => [
                            $this->fileBlock($document->file_mime, base64_encode($contents)),
                            ['type' => 'text', 'text' => 'Extrae los datos del documento adjunto.'],
                        ],
                    ]],
                ]);
        } catch (ConnectionException $exception) {
            throw new HabilitationExtractionException('No fue posible conectarse con el servicio de IA.', previous: $exception);
        }

        if ($response->failed()) {
            Log::warning('Error de la API de Claude en extracción de documento de habilitación', [
                'document_id' => $document->id,
                'status' => $response->status(),
                'error_type' => $response->json('error.type'),
            ]);

            throw new HabilitationExtractionException("El servicio de IA respondió con estado {$response->status()}.");
        }

        if ($response->json('stop_reason') === 'refusal') {
            throw new HabilitationExtractionException('El servicio de IA no procesó el documento.');
        }

        $text = collect($response->json('content', []))->firstWhere('type', 'text')['text'] ?? null;
        $data = is_string($text) ? json_decode($text, true) : null;

        if (! is_array($data)) {
            throw new HabilitationExtractionException('La respuesta del servicio de IA no es un JSON válido.');
        }

        return $this->normalize($kind, $data);
    }

    private function systemPrompt(HabilitationDocumentKind $kind): string
    {
        $documentDescription = $kind === HabilitationDocumentKind::Course
            ? 'un certificado de un curso requerido para la habilitación de un trabajador de la salud en Colombia (por ejemplo Código Fucsia, RCP o soporte vital)'
            : 'una póliza de responsabilidad civil de un trabajador de la salud en Colombia';

        return <<<PROMPT
        Recibes {$documentDescription}. Extrae únicamente la información que aparece en el documento; no la inventes ni la deduzcas.
        - Fechas en formato AAAA-MM-DD. Si el documento no indica una fecha, deja el campo vacío.
        - Números de documento de identidad solo con dígitos.
        - El monto asegurado en pesos colombianos, solo dígitos, sin puntos ni símbolos.
        - Si un dato no aparece o no es legible, deja el campo como cadena vacía.
        PROMPT;
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(string $kind): array
    {
        $properties = [];

        foreach (self::FIELDS[$kind] as $field) {
            $properties[$field] = ['type' => 'string'];
        }

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => self::FIELDS[$kind],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fileBlock(string $mime, string $base64): array
    {
        if ($mime === 'application/pdf') {
            return ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $base64]];
        }

        return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $base64]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(string $kind, array $data): array
    {
        $normalized = [];

        foreach (self::FIELDS[$kind] as $field) {
            $value = trim((string) ($data[$field] ?? ''));

            $normalized[$field] = match (true) {
                $value === '' => null,
                in_array($field, ['issued_at', 'expires_at'], true) => $this->normalizeDate($value),
                $field === 'insured_amount' => ($digits = preg_replace('/\D/', '', $value)) !== '' ? (int) $digits : null,
                in_array($field, ['holder_document', 'insured_document'], true) => preg_replace('/\D/', '', $value) ?: null,
                default => $value,
            };
        }

        return $normalized;
    }

    private function normalizeDate(string $value): ?string
    {
        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
