<?php

namespace App\Console\Commands;

use App\Enums\HabilitationDocumentKind;
use App\Exceptions\HabilitationExtractionException;
use App\Services\Habilitation\ClaudeHabilitationDocumentExtractor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class EvaluateHabilitationExtractionCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'habilitation:evaluate-extraction
                            {path : Carpeta con documentos de muestra (las subcarpetas cuyo nombre contiene "POLIZA" se tratan como pólizas)}
                            {--models=claude-haiku-5-5,claude-sonnet-5-5 : Modelos a evaluar, separados por coma}
                            {--output= : Archivo JSON Lines donde guardar los resultados}';

    /**
     * @var string
     */
    protected $description = 'Ejecuta la extracción con IA sobre documentos de muestra (sin escribir en la base de datos) para comparar modelos';

    private const MIME_TYPES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    public function handle(ClaudeHabilitationDocumentExtractor $extractor): int
    {
        $files = collect(File::allFiles($this->argument('path')))
            ->filter(fn ($file) => isset(self::MIME_TYPES[strtolower($file->getExtension())]))
            ->sortBy(fn ($file) => $file->getRelativePathname())
            ->values();

        if ($files->isEmpty()) {
            $this->error('No se encontraron documentos PDF, JPG o PNG en la carpeta.');

            return self::FAILURE;
        }

        $models = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('models')))));
        $output = $this->option('output');
        $handle = $output ? fopen($output, 'w') : null;
        $totals = [];

        foreach ($models as $model) {
            $this->info("Modelo {$model}: {$files->count()} documentos");
            $bar = $this->output->createProgressBar($files->count());

            foreach ($files as $file) {
                $kind = Str::contains(Str::upper($file->getRelativePath()), 'POLIZA') ? HabilitationDocumentKind::Policy : HabilitationDocumentKind::Course;
                $row = ['model' => $model, 'file' => $file->getRelativePathname(), 'kind' => $kind->value];

                try {
                    $row['data'] = $extractor->extractContents(File::get($file->getPathname()), self::MIME_TYPES[strtolower($file->getExtension())], $kind, $model);
                    $totals[$model]['input_tokens'] = ($totals[$model]['input_tokens'] ?? 0) + $row['data']['_meta']['input_tokens'];
                    $totals[$model]['output_tokens'] = ($totals[$model]['output_tokens'] ?? 0) + $row['data']['_meta']['output_tokens'];
                } catch (HabilitationExtractionException $exception) {
                    $row['error'] = $exception->getMessage();
                    $totals[$model]['errors'] = ($totals[$model]['errors'] ?? 0) + 1;
                }

                if ($handle) {
                    fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE)."\n");
                }

                $bar->advance();
            }

            $bar->finish();
            $this->newLine();
        }

        if ($handle) {
            fclose($handle);
        }

        $this->table(
            ['Modelo', 'Tokens entrada', 'Tokens salida', 'Errores'],
            collect($totals)->map(fn (array $total, string $model) => [$model, $total['input_tokens'] ?? 0, $total['output_tokens'] ?? 0, $total['errors'] ?? 0])->values()->all(),
        );

        return self::SUCCESS;
    }
}
