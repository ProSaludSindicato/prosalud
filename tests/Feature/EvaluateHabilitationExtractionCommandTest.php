<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EvaluateHabilitationExtractionCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_evaluates_each_document_with_each_model_without_touching_the_database(): void
    {
        config(['services.anthropic.api_key' => 'test-key']);
        $directory = storage_path('framework/testing/habilitation-eval');
        File::deleteDirectory($directory);
        File::ensureDirectoryExists("{$directory}/POLIZAS");
        File::ensureDirectoryExists("{$directory}/CURSOS");
        File::put("{$directory}/POLIZAS/poliza.pdf", '%PDF-1.4 escaneo');
        File::put("{$directory}/CURSOS/curso.png", 'png');
        File::put("{$directory}/CURSOS/notas.txt", 'ignorado');
        $output = "{$directory}/resultados.jsonl";

        Http::fake(['api.anthropic.com/*' => Http::response([
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
            'content' => [['type' => 'text', 'text' => '{}']],
        ])]);

        $this->artisan('habilitation:evaluate-extraction', ['path' => $directory, '--models' => 'claude-haiku-5-5,claude-sonnet-5-5', '--output' => $output])
            ->assertSuccessful();

        $rows = collect(File::lines($output))->filter()->map(fn (string $line) => json_decode($line, true));
        $this->assertCount(4, $rows);
        $this->assertSame(['course', 'policy'], $rows->where('model', 'claude-haiku-5-5')->pluck('kind')->sort()->values()->all());
        $this->assertDatabaseCount('habilitation_documents', 0);
        Http::assertSent(fn (Request $request) => $request['model'] === 'claude-sonnet-5-5' && $request['fallbacks'] === 'default');
        Http::assertSent(fn (Request $request) => $request['model'] === 'claude-haiku-5-5' && ! isset($request['fallbacks']));

        File::deleteDirectory($directory);
    }

    public function test_reports_course_accuracy_against_the_course_in_the_file_name(): void
    {
        config(['services.anthropic.api_key' => 'test-key']);
        $this->seed(\Database\Seeders\HabilitationCatalogSeeder::class);
        $directory = storage_path('framework/testing/habilitation-eval-accuracy');
        File::deleteDirectory($directory);
        File::ensureDirectoryExists("{$directory}/CURSOS");
        File::put("{$directory}/CURSOS/PEREZ MARIA - 123 - LUCHA CONTRA LA CORRUPCION.png", 'png');
        File::put("{$directory}/CURSOS/PEREZ MARIA - 123 - GESTION DEL DUELO.png", 'png');
        $output = "{$directory}/resultados.jsonl";

        Http::fakeSequence('api.anthropic.com/*')
            ->push(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode(['course_name' => 'Acompañamiento en proceso de duelo', 'course_prosanet_id' => '31'])]]])
            ->push(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode(['course_name' => 'Integridad y lucha contra la corrupción', 'course_prosanet_id' => '24'])]]]);

        $this->artisan('habilitation:evaluate-extraction', ['path' => $directory, '--models' => 'claude-haiku-5-5', '--output' => $output])
            ->expectsOutputToContain('100.0% (2/2)')
            ->assertSuccessful();

        $rows = collect(File::lines($output))->filter()->map(fn (string $line) => json_decode($line, true))->keyBy('expected_prosanet_id');
        $this->assertSame(12, $rows[12]['resolved_prosanet_id']);
        $this->assertSame(24, $rows[24]['resolved_prosanet_id']);

        File::deleteDirectory($directory);
    }
}
