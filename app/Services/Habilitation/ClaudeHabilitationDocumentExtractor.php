<?php

namespace App\Services\Habilitation;

use App\Contracts\HabilitationDocumentExtractor;
use App\Enums\HabilitationDocumentKind;
use App\Exceptions\HabilitationExtractionException;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser;

/**
 * Extrae los datos de certificados de cursos y pólizas con la API de Claude (Messages API).
 *
 * Si el PDF tiene capa de texto se envía solo el texto de las primeras páginas; si es un
 * escaneo o una imagen se envía el archivo para lectura visual. La respuesta se pide con
 * structured outputs (output_config.format) para recibir JSON válido.
 */
class ClaudeHabilitationDocumentExtractor implements HabilitationDocumentExtractor
{
    private const API_VERSION = '2023-06-01';

    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /**
     * @var array<string, list<string>>
     */
    private const FIELDS = [
        'course' => ['course_name', 'course_prosanet_id', 'holder_name', 'holder_document', 'issuer', 'issued_at', 'expires_at', 'hours', 'other_certificates'],
        'policy' => ['insurer', 'policy_number', 'insured_name', 'insured_document', 'insured_amount', 'amount_unit', 'issued_at', 'valid_from', 'valid_until', 'profession'],
    ];

    public function __construct(private Parser $pdfParser) {}

    public function extract(HabilitationDocument $document): array
    {
        $contents = Storage::disk($document->file_disk)->get($document->file_path);

        if ($contents === null) {
            throw new HabilitationExtractionException('No se encontró el archivo del documento.');
        }

        return $this->extractContents($contents, $document->file_mime, $document->kind);
    }

    /**
     * Extrae los datos de un archivo en memoria; permite indicar el modelo (usado por la evaluación).
     *
     * @return array<string, mixed>
     *
     * @throws HabilitationExtractionException
     */
    public function extractContents(string $contents, string $mime, HabilitationDocumentKind $kind, ?string $model = null): array
    {
        if (blank(config('services.anthropic.api_key'))) {
            throw new HabilitationExtractionException('No hay API key de Anthropic configurada.');
        }

        $model ??= (string) config('services.anthropic.model');
        $startedAt = microtime(true);
        [$block, $mode, $pages] = $this->contentBlock($contents, $mime);
        $result = $this->request($block, $kind, $model);
        $data = $this->normalize($kind->value, $result['data']);

        // Algunos PDF tienen datos clave como imagen (p. ej. el valor asegurado): si faltan, se reintenta con lectura visual.
        if ($mode === 'text' && $this->missingKeyFields($kind, $data)) {
            $retry = $this->request($this->pdfBlock($contents), $kind, $model);

            // La lectura visual solo completa lo que faltó: lo leído del texto (incluido el curso elegido) no se reemplaza.
            foreach ($this->normalize($kind->value, $retry['data']) as $field => $value) {
                if (($data[$field] ?? null) === null && $value !== null) {
                    $data[$field] = $value;
                }
            }

            $mode = 'text+vision';
            $result['input_tokens'] += $retry['input_tokens'];
            $result['output_tokens'] += $retry['output_tokens'];
        }

        return [
            ...$data,
            '_meta' => [
                'model' => $result['model'],
                'mode' => $mode,
                'pages_sent' => $pages,
                'input_tokens' => $result['input_tokens'],
                'output_tokens' => $result['output_tokens'],
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array{data: array<string, mixed>, model: string, input_tokens: int, output_tokens: int}
     *
     * @throws HabilitationExtractionException
     */
    private function request(array $block, HabilitationDocumentKind $kind, string $model): array
    {
        $headers = ['x-api-key' => config('services.anthropic.api_key'), 'anthropic-version' => self::API_VERSION];
        $payload = [
            'model' => $model,
            'max_tokens' => 2048,
            'system' => $this->systemPrompt($kind),
            'output_config' => [
                'effort' => $kind === HabilitationDocumentKind::Course ? 'medium' : 'low',
                'format' => ['type' => 'json_schema', 'schema' => $this->schema($kind->value)],
            ],
            'messages' => [[
                'role' => 'user',
                'content' => [$block, ['type' => 'text', 'text' => 'Extrae los datos del documento.']],
            ]],
        ];

        if (in_array($model, config('habilitation.fallback_models', []), true)) {
            $headers['anthropic-beta'] = self::FALLBACK_BETA;
            $payload['fallbacks'] = 'default';
        }

        try {
            $response = Http::baseUrl(rtrim((string) config('services.anthropic.base_url'), '/'))
                ->timeout((int) config('services.anthropic.timeout', 60))
                ->withHeaders($headers)
                ->post('/v1/messages', $payload);
        } catch (ConnectionException $exception) {
            throw new HabilitationExtractionException('No fue posible conectarse con el servicio de IA.', previous: $exception);
        }

        if ($response->failed()) {
            Log::warning('Error de la API de Claude en extracción de documento de habilitación', [
                'status' => $response->status(),
                'error_type' => $response->json('error.type'),
                'model' => $model,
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

        return [
            'data' => $data,
            'model' => (string) $response->json('model', $model),
            'input_tokens' => (int) $response->json('usage.input_tokens', 0),
            'output_tokens' => (int) $response->json('usage.output_tokens', 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function missingKeyFields(HabilitationDocumentKind $kind, array $data): bool
    {
        $keys = $kind === HabilitationDocumentKind::Course
            ? ['holder_document', 'issued_at', 'issuer']
            : ['insured_document', 'insured_amount', 'valid_until'];

        return collect($keys)->contains(fn (string $key) => blank($data[$key] ?? null));
    }

    /**
     * @return array<string, mixed>
     */
    private function pdfBlock(string $contents): array
    {
        return ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($contents)]];
    }

    /**
     * Bloque de contenido: texto de las primeras páginas si el PDF lo tiene; si no, el archivo.
     *
     * @return array{0: array<string, mixed>, 1: string, 2: int|null}
     */
    private function contentBlock(string $contents, string $mime): array
    {
        if ($mime !== 'application/pdf') {
            return [['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($contents)]], 'vision', null];
        }

        $maxPages = max(1, (int) config('habilitation.extraction_pages', 3));

        try {
            $pages = $this->pdfParser->parseContent($contents)->getPages();
            $text = collect(array_slice($pages, 0, $maxPages))
                ->map(fn ($page, int $index) => '--- Página '.($index + 1)." ---\n".trim($page->getText()))
                ->implode("\n\n");
        } catch (\Throwable) {
            $pages = [];
            $text = '';
        }

        if (mb_strlen(preg_replace('/\s+|--- Página \d+ ---/u', '', $text) ?? '') >= (int) config('habilitation.min_text_chars', 200)) {
            return [['type' => 'text', 'text' => "Texto extraído del documento PDF:\n\n".$text], 'text', min(count($pages), $maxPages)];
        }

        return [$this->pdfBlock($contents), 'vision', count($pages) ?: null];
    }

    /**
     * @return Collection<int, HabilitationCourseType>
     */
    private function catalogCourses(): Collection
    {
        return HabilitationCourseType::query()
            ->active()
            ->whereNotNull('prosanet_id')
            ->orderBy('prosanet_id')
            ->get(['prosanet_id', 'name', 'aliases']);
    }

    private function systemPrompt(HabilitationDocumentKind $kind): string
    {
        $rules = <<<'RULES'
        Extrae únicamente la información que aparece en el documento; no la inventes.
        - Fechas en formato AAAA-MM-DD. Si una fecha no aparece, deja el campo vacío.
        - Números de documento de identidad solo con dígitos.
        - Si un dato no aparece o no es legible, deja el campo como cadena vacía.
        RULES;

        if ($kind === HabilitationDocumentKind::Course) {
            $catalog = $this->catalogCourses()
                ->map(function (HabilitationCourseType $course) {
                    $aliases = collect($course->aliases ?? [])->reject(fn (string $alias) => $alias === $course->name)->implode('; ');

                    return "{$course->prosanet_id}: {$course->name}".($aliases !== '' ? " (también: {$aliases})" : '');
                })
                ->implode("\n");

            return <<<PROMPT
            Recibes un certificado de un curso requerido para la habilitación de un trabajador de la salud en Colombia.
            {$rules}
            - course_name: el nombre del curso tal como aparece en el certificado (el título que sigue a frases como "realizó y aprobó el curso" o "asistió a"), sin números de resolución ni de decreto.
            - course_prosanet_id: el número del curso del catálogo cuyo tema principal es el del título del certificado, aunque esté escrito distinto (por ejemplo "Higiene y lavado de manos" es HIGIENE DE MANOS). Decide por el tema central del título, no por palabras sueltas: "Integridad, transparencia y lucha contra la corrupción" es LUCHA CONTRA LA CORRUPCION y "Acompañamiento en proceso de duelo" es GESTION DEL DUELO. Los cursos del catálogo que terminan con el nombre de un hospital (por ejemplo "- HMFS") son versiones propias de ese hospital: elígelos solo si el certificado menciona ese hospital; si no, usa el curso general. Usa "0" si ningún curso corresponde.
            - issuer: la institución que certifica el curso (fundación, universidad, IPS, hospital o centro de formación). Suele estar en el encabezado, el logo, el sello o la firma; no uses el ministerio ni la secretaría que solo aparecen como aval.
            - issued_at: fecha de emisión o expedición del certificado (si no aparece, la de finalización del curso).
            - expires_at: la fecha de vencimiento si el certificado la indica. Si indica una vigencia relativa (por ejemplo "vigencia de un año a partir de su expedición"), calcula la fecha a partir de issued_at. Si no indica vencimiento ni vigencia, déjalo vacío.
            - hours: intensidad horaria, solo dígitos.
            - other_certificates: si el archivo contiene más de un certificado, extrae los datos del primero y escribe aquí los nombres de los demás cursos separados por punto y coma; si solo hay uno, déjalo vacío.

            Catálogo de cursos:
            {$catalog}
            PROMPT;
        }

        return <<<PROMPT
        Recibes una póliza de responsabilidad civil de un trabajador de la salud en Colombia, o un certificado equivalente (por ejemplo, de FEPASDE).
        {$rules}
        - insurer: la aseguradora o entidad que expide la póliza o el certificado.
        - insured_name e insured_document: los datos del asegurado (el profesional de la salud), no del tomador si es una empresa.
        - insured_amount: el valor asegurado principal de responsabilidad civil, solo dígitos. amount_unit: "COP" si está en pesos o "SMMLV" si está expresado en salarios mínimos.
        - issued_at: fecha de expedición del documento.
        - valid_from y valid_until: inicio y fin de la vigencia del seguro (si es un certificado, la fecha hasta la que es válido va en valid_until).
        - profession: profesión, especialidad u oficio asegurado.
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

        if ($kind === 'policy') {
            $properties['amount_unit'] = ['type' => 'string', 'enum' => ['COP', 'SMMLV', '']];
        }

        if ($kind === 'course') {
            $properties['course_prosanet_id'] = [
                'type' => 'string',
                'enum' => ['0', ...$this->catalogCourses()->map(fn (HabilitationCourseType $course) => (string) $course->prosanet_id)->all()],
            ];
        }

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => self::FIELDS[$kind],
            'additionalProperties' => false,
        ];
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
                in_array($field, ['issued_at', 'expires_at', 'valid_from', 'valid_until'], true) => $this->normalizeDate($value),
                $field === 'insured_amount' => $this->normalizeAmount($value),
                in_array($field, ['hours', 'course_prosanet_id'], true) => ($digits = preg_replace('/\D/', '', $value)) !== '' ? (int) $digits : null,
                in_array($field, ['holder_document', 'insured_document'], true) => preg_replace('/\D/', '', $value) ?: null,
                default => $value,
            };
        }

        if ($kind === 'course' && $normalized['course_prosanet_id'] === 0) {
            $normalized['course_prosanet_id'] = null;
        }

        if ($kind === 'policy') {
            $normalized['issued_at'] ??= $normalized['valid_from'];
            $normalized['expires_at'] = $normalized['valid_until'];

            if ($normalized['amount_unit'] === 'SMMLV' && $normalized['insured_amount'] !== null) {
                $normalized['insured_amount_smmlv'] = $normalized['insured_amount'];
                $normalized['insured_amount'] = $normalized['insured_amount'] * (int) config('habilitation.smmlv');
            }
        }

        return $normalized;
    }

    /**
     * Monto en pesos sin decimales: "$ ***600,000,000.00" → 600000000; "400.000.000" → 400000000.
     */
    private function normalizeAmount(string $value): ?int
    {
        $clean = preg_replace('/[^\d.,]/', '', $value) ?? '';
        $clean = preg_replace('/[.,]\d{1,2}$/', '', $clean) ?? $clean;
        $digits = preg_replace('/\D/', '', $clean) ?? '';

        return $digits !== '' ? (int) $digits : null;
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
