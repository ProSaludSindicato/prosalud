<?php

namespace Tests\Feature;

use App\Exceptions\HabilitationExtractionException;
use App\Models\HabilitationDocument;
use App\Services\Habilitation\ClaudeHabilitationDocumentExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClaudeHabilitationDocumentExtractorTest extends TestCase
{
    use RefreshDatabase;

    private HabilitationDocument $document;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('prosalud-private');
        Storage::disk('prosalud-private')->put('habilitation/poliza.pdf', '%PDF-1.4 fake');
        config([
            'services.anthropic.api_key' => 'test-key',
            'services.anthropic.model' => 'claude-opus-5-5',
            'services.anthropic.base_url' => 'https://api.anthropic.com',
        ]);

        $this->document = HabilitationDocument::factory()->policy()->create(['file_path' => 'habilitation/poliza.pdf']);
    }

    private function fakeResponse(array $data, string $stopReason = 'end_turn'): void
    {
        Http::fake([
            'api.anthropic.com/v1/messages' => Http::response([
                'stop_reason' => $stopReason,
                'content' => [['type' => 'text', 'text' => json_encode($data)]],
            ]),
        ]);
    }

    public function test_extracts_and_normalizes_policy_data(): void
    {
        $this->fakeResponse([
            'policy_number' => 'RC-123',
            'insurer' => 'Seguros del Estado',
            'insured_name' => 'MARIA PEREZ',
            'insured_document' => '1.234.567',
            'insured_amount' => '$ 400.000.000',
            'issued_at' => '2026-01-15',
            'expires_at' => '',
        ]);

        $data = app(ClaudeHabilitationDocumentExtractor::class)->extract($this->document);

        $this->assertSame('1234567', $data['insured_document']);
        $this->assertSame(400_000_000, $data['insured_amount']);
        $this->assertSame('2026-01-15', $data['issued_at']);
        $this->assertNull($data['expires_at']);

        Http::assertSent(function (Request $request) {
            return $request->hasHeader('x-api-key', 'test-key')
                && $request->hasHeader('anthropic-beta', 'server-side-fallback-2026-07-01')
                && $request['model'] === 'claude-opus-5-5'
                && $request['fallbacks'] === 'default'
                && $request['output_config']['format']['type'] === 'json_schema'
                && $request['messages'][0]['content'][0]['type'] === 'document';
        });
    }

    public function test_refusal_raises_extraction_exception(): void
    {
        $this->fakeResponse([], 'refusal');

        $this->expectException(HabilitationExtractionException::class);

        app(ClaudeHabilitationDocumentExtractor::class)->extract($this->document);
    }

    public function test_api_error_raises_extraction_exception(): void
    {
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['error' => ['type' => 'overloaded_error']], 529)]);

        $this->expectException(HabilitationExtractionException::class);

        app(ClaudeHabilitationDocumentExtractor::class)->extract($this->document);
    }

    public function test_missing_api_key_raises_extraction_exception(): void
    {
        config(['services.anthropic.api_key' => null]);
        Http::fake();

        $this->expectException(HabilitationExtractionException::class);

        try {
            app(ClaudeHabilitationDocumentExtractor::class)->extract($this->document);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_extractor_driver_is_selected_by_configuration(): void
    {
        config(['habilitation.extractor' => 'claude']);
        $this->assertInstanceOf(ClaudeHabilitationDocumentExtractor::class, app(\App\Contracts\HabilitationDocumentExtractor::class));

        config(['habilitation.extractor' => 'mock']);
        $this->assertInstanceOf(\App\Services\Habilitation\MockHabilitationDocumentExtractor::class, app(\App\Contracts\HabilitationDocumentExtractor::class));
    }

    /**
     * PDF mínimo con una capa de texto real (una línea por elemento).
     *
     * @param  list<string>  $lines
     */
    private function textPdf(array $lines): string
    {
        $stream = "BT /F1 11 Tf 40 780 Td 14 TL\n".collect($lines)->map(fn (string $line) => '('.addcslashes($line, '()\\').') Tj T*')->implode("\n")."\nET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }

    private function certificateText(): array
    {
        return array_merge(['Hace constar que', 'Maria Soledad Lopez Canas', 'CC 43657157', 'Realizo y aprobo el Curso Higiene y Lavado de Manos'], array_fill(0, 12, 'con un total de 48 horas de formacion en el marco de la Resolucion 3100 de 2019'), ['Fecha de emision: 2026-08-21', 'Fecha de vencimiento: 2028-08-21']);
    }

    public function test_pdf_with_text_layer_is_sent_as_text_with_course_catalog(): void
    {
        $this->seed(\Database\Seeders\HabilitationCatalogSeeder::class);
        config(['services.anthropic.model' => 'claude-haiku-5-5']);
        Http::fake(['api.anthropic.com/v1/messages' => Http::response([
            'stop_reason' => 'end_turn',
            'model' => 'claude-haiku-5-5',
            'usage' => ['input_tokens' => 1500, 'output_tokens' => 90],
            'content' => [['type' => 'text', 'text' => json_encode([
                'course_prosanet_id' => '23', 'course_name' => 'Higiene y Lavado de Manos', 'holder_name' => 'Maria Soledad Lopez Canas',
                'holder_document' => '43657157', 'issuer' => 'Fundacion Educativa', 'issued_at' => '2026-08-21', 'expires_at' => '2028-08-21', 'hours' => '48',
            ])]],
        ])]);

        $data = app(ClaudeHabilitationDocumentExtractor::class)->extractContents($this->textPdf($this->certificateText()), 'application/pdf', \App\Enums\HabilitationDocumentKind::Course);

        $this->assertSame(23, $data['course_prosanet_id']);
        $this->assertSame('text', $data['_meta']['mode']);
        $this->assertSame(1500, $data['_meta']['input_tokens']);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['messages'][0]['content'][0]['type'] === 'text'
            && str_contains($request['messages'][0]['content'][0]['text'], 'Fecha de vencimiento: 2028-08-21')
            && str_contains($request['system'], '23: HIGIENE DE MANOS')
            && ! isset($request['fallbacks'])
            && ! $request->hasHeader('anthropic-beta'));
    }

    public function test_text_extraction_missing_key_fields_is_retried_with_vision(): void
    {
        config(['services.anthropic.model' => 'claude-haiku-5-5']);
        $policyText = array_merge(['POLIZA DE SEGURO DE RESPONSABILIDAD CIVIL PROFESIONAL', 'ASEGURADO JESSICA REINA CC 1.140.841.719'], array_fill(0, 12, 'VIGENCIA DESDE 05/11/2026 HASTA 05/11/2027 TOTAL SUMA ASEGURADA'));
        Http::fakeSequence('api.anthropic.com/*')
            ->push(['stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 2000, 'output_tokens' => 100], 'content' => [['type' => 'text', 'text' => json_encode([
                'insurer' => 'Seguros del Estado', 'policy_number' => '65-03-101088502', 'insured_name' => 'JESSICA REINA', 'insured_document' => '1140841719',
                'insured_amount' => '', 'amount_unit' => '', 'issued_at' => '2026-11-05', 'valid_from' => '2026-11-05', 'valid_until' => '2027-11-05', 'profession' => '',
            ])]]])
            ->push(['stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 9000, 'output_tokens' => 120], 'content' => [['type' => 'text', 'text' => json_encode([
                'insurer' => 'Seguros del Estado S.A.', 'policy_number' => '65-03-101088502', 'insured_name' => 'JESSICA REINA', 'insured_document' => '1140841719',
                'insured_amount' => '600,000,000.00', 'amount_unit' => 'COP', 'issued_at' => '2026-11-05', 'valid_from' => '2026-11-05', 'valid_until' => '2027-11-05', 'profession' => 'ENFERMERA JEFE',
            ])]]]);

        $data = app(ClaudeHabilitationDocumentExtractor::class)->extractContents($this->textPdf($policyText), 'application/pdf', \App\Enums\HabilitationDocumentKind::Policy);

        $this->assertSame(600_000_000, $data['insured_amount']);
        $this->assertSame('2027-11-05', $data['expires_at']);
        $this->assertSame('text+vision', $data['_meta']['mode']);
        $this->assertSame(11000, $data['_meta']['input_tokens']);
        Http::assertSentCount(2);
    }

    public function test_course_without_issuer_in_text_is_retried_with_vision(): void
    {
        config(['services.anthropic.model' => 'claude-haiku-5-5']);
        $course = [
            'course_prosanet_id' => '6', 'course_name' => 'Administracion de Medicamentos', 'holder_name' => 'Edwin Betancur',
            'holder_document' => '1035418753', 'issuer' => '', 'issued_at' => '2026-08-01', 'expires_at' => '2028-08-01', 'hours' => '48',
        ];
        Http::fakeSequence('api.anthropic.com/*')
            ->push(['stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 2000, 'output_tokens' => 100], 'content' => [['type' => 'text', 'text' => json_encode($course)]]])
            ->push(['stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 6000, 'output_tokens' => 110], 'content' => [['type' => 'text', 'text' => json_encode(['issuer' => 'Fundacion Nuestra Senora de la Esperanza'] + $course)]]]);

        $data = app(ClaudeHabilitationDocumentExtractor::class)->extractContents($this->textPdf($this->certificateText()), 'application/pdf', \App\Enums\HabilitationDocumentKind::Course);

        $this->assertSame('Fundacion Nuestra Senora de la Esperanza', $data['issuer']);
        $this->assertSame('2026-08-01', $data['issued_at']);
        $this->assertSame('text+vision', $data['_meta']['mode']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['messages'][0]['content'][0]['type'] === 'document');
    }

    public function test_vision_retry_only_fills_missing_fields_and_keeps_the_course_read_from_text(): void
    {
        config(['services.anthropic.model' => 'claude-haiku-5-5']);
        $fromText = [
            'course_name' => 'Curso de Integridad, Transparencia y Lucha Contra la Corrupcion', 'course_prosanet_id' => '24', 'holder_name' => 'Edwin Betancur',
            'holder_document' => '1035418753', 'issuer' => '', 'issued_at' => '2026-08-01', 'expires_at' => '2028-08-01', 'hours' => '48',
        ];
        Http::fakeSequence('api.anthropic.com/*')
            ->push(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($fromText)]]])
            ->push(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode(['course_prosanet_id' => '27', 'issuer' => 'Fundacion Educativa', 'issued_at' => '2026-01-01'] + $fromText)]]]);

        $data = app(ClaudeHabilitationDocumentExtractor::class)->extractContents($this->textPdf($this->certificateText()), 'application/pdf', \App\Enums\HabilitationDocumentKind::Course);

        $this->assertSame(24, $data['course_prosanet_id']);
        $this->assertSame('2026-08-01', $data['issued_at']);
        $this->assertSame('Fundacion Educativa', $data['issuer']);
    }

    public function test_course_schema_asks_for_the_name_first_and_restricts_the_catalog_id(): void
    {
        $this->seed(\Database\Seeders\HabilitationCatalogSeeder::class);
        $this->fakeResponse(['course_name' => 'Higiene y Lavado de Manos', 'course_prosanet_id' => '23', 'holder_document' => '1', 'issuer' => 'X', 'issued_at' => '2026-08-21']);

        app(ClaudeHabilitationDocumentExtractor::class)->extractContents($this->textPdf($this->certificateText()), 'application/pdf', \App\Enums\HabilitationDocumentKind::Course);

        Http::assertSent(function (Request $request) {
            $properties = $request['output_config']['format']['schema']['properties'];
            $keys = array_keys($properties);

            return array_search('course_name', $keys, true) < array_search('course_prosanet_id', $keys, true)
                && in_array('0', $properties['course_prosanet_id']['enum'], true)
                && in_array('23', $properties['course_prosanet_id']['enum'], true)
                && ! in_array('999', $properties['course_prosanet_id']['enum'], true)
                && $request['output_config']['effort'] === 'medium'
                && str_contains($request['system'], '23: HIGIENE DE MANOS (también: LAVADO DE MANOS)');
        });
    }

    public function test_amount_in_minimum_wages_is_converted_to_pesos(): void
    {
        config(['habilitation.smmlv' => 1_750_905]);
        $this->fakeResponse([
            'insurer' => 'S.C.A.R.E. - FEPASDE', 'policy_number' => 'CERT-28247', 'insured_name' => 'ANA MEJIA', 'insured_document' => '1234567',
            'insured_amount' => '400', 'amount_unit' => 'SMMLV', 'issued_at' => '2026-11-11', 'valid_from' => '2025-08-15', 'valid_until' => '2026-12-04', 'profession' => 'MICROBIOLOGIA',
        ]);

        $data = app(ClaudeHabilitationDocumentExtractor::class)->extract($this->document);

        $this->assertSame(400, $data['insured_amount_smmlv']);
        $this->assertSame(700_362_000, $data['insured_amount']);
    }
}
