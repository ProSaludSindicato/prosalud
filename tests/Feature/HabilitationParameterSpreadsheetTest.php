<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationHospital;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
use App\Models\HabilitationRequirementProfile;
use App\Models\User;
use App\Services\Habilitation\HabilitationParameterSpreadsheetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class HabilitationParameterSpreadsheetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $this->seed(\Database\Seeders\HabilitationCatalogSeeder::class);
    }

    private function signIn(string $permission = 'habilitation.manage'): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permission);
        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create(['user_id' => $user->id, 'name' => 'phpunit', 'token' => hash('sha256', $plainToken), 'expires_at' => now()->addDay()]);
        $this->withCredentials()->withUnencryptedCookie('prosalud_auth_token', $plainToken);
    }

    /**
     * Excel exportado con los parámetros actuales, modificado con $edit.
     */
    private function editedWorkbook(callable $edit): UploadedFile
    {
        $spreadsheet = app(HabilitationParameterSpreadsheetService::class)->export();
        $edit($spreadsheet);

        $path = tempnam(sys_get_temp_dir(), 'params_test_').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'parametros.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function appendRow(Spreadsheet $spreadsheet, string $sheet, array $values): void
    {
        $worksheet = $spreadsheet->getSheetByName($sheet);
        $worksheet->fromArray($values, null, 'A'.($worksheet->getHighestDataRow() + 1), true);
    }

    private function sheetSummary(array $response, string $sheet): array
    {
        return collect($response['data']['sheets'])->firstWhere('sheet', $sheet);
    }

    public function test_export_contains_every_parameter_sheet_with_current_data(): void
    {
        $this->signIn('habilitation.view');

        $response = $this->get('/api/admin/habilitation/parameters/spreadsheet')->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'export_').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $spreadsheet = IOFactory::load($path);

        $this->assertSame(['Instrucciones', 'Cursos', 'Checklist', 'Hospitales', 'Aseguradoras', 'Montos', 'ListaCursos'], $spreadsheet->getSheetNames());
        $this->assertSame('1', (string) $spreadsheet->getSheetByName('Cursos')->getCell('A2')->getValue());
        $this->assertStringContainsString(':', (string) $spreadsheet->getSheetByName('Checklist')->getCell('D2')->getValue());
    }

    public function test_unchanged_export_imports_without_changes(): void
    {
        $this->signIn();

        $response = $this->post('/api/admin/habilitation/parameters/spreadsheet', ['file' => $this->editedWorkbook(fn () => null)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.errors', [])
            ->json();

        foreach ($response['data']['sheets'] as $sheet) {
            $this->assertSame(0, $sheet['created'] + $sheet['updated'], "La hoja {$sheet['sheet']} no debería tener cambios.");
        }
    }

    public function test_preview_reports_changes_and_apply_saves_them(): void
    {
        $this->signIn();
        $file = fn () => $this->editedWorkbook(function (Spreadsheet $spreadsheet) {
            $spreadsheet->getSheetByName('Cursos')->setCellValue('E2', 24);
            $this->appendRow($spreadsheet, 'Cursos', [99, 'curso nuevo de prueba', 'NUEVO; PRUEBA', 'NO', null, 'SI']);
            $this->appendRow($spreadsheet, 'Hospitales', ['HOSPITAL NUEVO', 'NUEVO HOSPITAL']);
            $this->appendRow($spreadsheet, 'Aseguradoras', ['Seguros Bolívar', 'BOLIVAR', 'SI']);
            $this->appendRow($spreadsheet, 'Montos', ['PROCESO DE PRUEBA', '$ 700.000.000']);
            $this->appendRow($spreadsheet, 'Checklist', ['HOSPITAL NUEVO', 'ENFERMERIA', 'AUXILIAR DE ENFERMERIA; JEFE DE ENFERMERIA', '99:CURSO NUEVO DE PRUEBA']);
            $this->appendRow($spreadsheet, 'Checklist', ['nuevo hospital', 'Enfermeria', null, '1']);
        });

        $preview = $this->post('/api/admin/habilitation/parameters/spreadsheet', ['file' => $file()], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.applied', false)
            ->json();

        $this->assertSame(['created' => 1, 'updated' => 1], array_intersect_key($this->sheetSummary($preview, 'Cursos'), ['created' => 0, 'updated' => 0]));
        $this->assertSame(1, $this->sheetSummary($preview, 'Checklist')['created']);
        $this->assertSame(1, $this->sheetSummary($preview, 'Montos')['created']);
        $this->assertNull(HabilitationCourseType::query()->where('prosanet_id', 99)->first());

        $this->post('/api/admin/habilitation/parameters/spreadsheet', ['file' => $file(), 'apply' => '1'], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.applied', true);

        $course = HabilitationCourseType::query()->where('prosanet_id', 99)->firstOrFail();
        $this->assertSame('CURSO NUEVO DE PRUEBA', $course->name);
        $this->assertSame(['NUEVO', 'PRUEBA'], $course->aliases);
        $this->assertFalse($course->has_expiration);
        $this->assertSame(24, HabilitationCourseType::query()->where('prosanet_id', 1)->value('validity_months'));
        $this->assertSame(700000000, HabilitationMinInsuredAmount::query()->where('process', 'PROCESO DE PRUEBA')->value('min_amount'));
        $this->assertTrue(HabilitationInsurer::query()->where('name', 'Seguros Bolívar')->exists());

        $profile = HabilitationRequirementProfile::query()->where('name', 'ENFERMERIA')->firstOrFail();
        $this->assertSame(HabilitationHospital::query()->where('name', 'HOSPITAL NUEVO')->value('id'), $profile->habilitation_hospital_id);
        $this->assertSame(['AUXILIAR DE ENFERMERIA', 'JEFE DE ENFERMERIA'], $profile->process_aliases);
        $this->assertEqualsCanonicalizing([1, 99], $profile->courseTypes()->pluck('prosanet_id')->all());
    }

    public function test_checklist_rows_replace_the_courses_of_the_listed_profile_only(): void
    {
        $this->signIn();
        $profile = HabilitationRequirementProfile::query()->with('hospital')->firstOrFail();
        $otherProfiles = HabilitationRequirementProfile::query()->whereKeyNot($profile->id)->withCount('courseTypes')->pluck('course_types_count', 'id');

        $file = $this->editedWorkbook(function (Spreadsheet $spreadsheet) use ($profile) {
            $spreadsheet->removeSheetByIndex($spreadsheet->getIndex($spreadsheet->getSheetByName('Checklist')));
            $checklist = $spreadsheet->createSheet()->setTitle('Checklist');
            $checklist->fromArray(['Hospital', 'Perfil', 'Procesos', 'Curso'], null, 'A1');
            $checklist->fromArray([$profile->hospital->name, $profile->name, null, '22:HUMANIZACION'], null, 'A2');
        });

        $this->post('/api/admin/habilitation/parameters/spreadsheet', ['file' => $file, 'apply' => '1'], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame([22], $profile->courseTypes()->pluck('prosanet_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame($profile->process_aliases, $profile->fresh()->process_aliases);
        $this->assertEquals($otherProfiles, HabilitationRequirementProfile::query()->whereKeyNot($profile->id)->withCount('courseTypes')->pluck('course_types_count', 'id'));
    }

    public function test_file_with_errors_is_rejected_without_saving_anything(): void
    {
        $this->signIn();
        $file = $this->editedWorkbook(function (Spreadsheet $spreadsheet) {
            $this->appendRow($spreadsheet, 'Cursos', [98, 'OTRO CURSO', null, 'TAL VEZ', null, 'SI']);
            $this->appendRow($spreadsheet, 'Cursos', [1, 'SOPORTE VITAL BASICO', null, 'SI', null, 'SI']);
            $this->appendRow($spreadsheet, 'Checklist', ['LA MARIA', 'NUEVO PERFIL', null, '500:CURSO INEXISTENTE']);
            $this->appendRow($spreadsheet, 'Checklist', ['HOSPITAL FANTASMA', 'PERFIL', null, '1']);
            $this->appendRow($spreadsheet, 'Aseguradoras', ['Seguros Bolívar', null, 'SI']);
        });

        $response = $this->post('/api/admin/habilitation/parameters/spreadsheet', ['file' => $file, 'apply' => '1'], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('data.applied', false)
            ->json();

        $messages = collect($response['data']['errors'])->pluck('message')->implode(' | ');
        $this->assertStringContainsString('"TAL VEZ" no es válido', $messages);
        $this->assertStringContainsString('id_curso 1 está repetido', $messages);
        $this->assertStringContainsString('500:CURSO INEXISTENTE', $messages);
        $this->assertStringContainsString('HOSPITAL FANTASMA no existe', $messages);
        $this->assertFalse(HabilitationInsurer::query()->where('name', 'Seguros Bolívar')->exists());
    }

    public function test_viewer_cannot_import_and_only_xlsx_is_accepted(): void
    {
        $this->signIn('habilitation.view');
        $this->post('/api/admin/habilitation/parameters/spreadsheet', ['file' => $this->editedWorkbook(fn () => null)], ['Accept' => 'application/json'])->assertForbidden();

        $this->signIn();
        $this->post('/api/admin/habilitation/parameters/spreadsheet', ['file' => UploadedFile::fake()->create('parametros.csv', 10, 'text/csv')], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }
}
