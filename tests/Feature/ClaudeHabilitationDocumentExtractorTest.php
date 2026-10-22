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
}
