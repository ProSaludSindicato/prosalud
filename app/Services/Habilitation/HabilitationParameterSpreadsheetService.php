<?php

namespace App\Services\Habilitation;

use App\Models\HabilitationCourseType;
use App\Models\HabilitationHospital;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
use App\Models\HabilitationRequirementProfile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Exporta e importa en un solo Excel los parámetros de habilitación: catálogo de cursos, checklist por hospital,
 * hospitales, aseguradoras y montos asegurados.
 *
 * La importación agrega o actualiza por clave (no borra nada) y se puede simular antes de aplicarla.
 * El checklist usa el mismo formato de ProSanet: una fila por curso, con el curso como "id:NOMBRE".
 */
class HabilitationParameterSpreadsheetService
{
    public const SHEET_COURSES = 'Cursos';

    public const SHEET_CHECKLIST = 'Checklist';

    public const SHEET_HOSPITALS = 'Hospitales';

    public const SHEET_INSURERS = 'Aseguradoras';

    public const SHEET_AMOUNTS = 'Montos';

    private const SHEET_COURSE_LIST = 'ListaCursos';

    private const VALIDATION_ROWS = 2000;

    /**
     * @var array<string, list<string>>
     */
    private const HEADERS = [
        self::SHEET_COURSES => ['id_curso', 'Nombre', 'Alias (separados por ;)', 'Tiene vencimiento (SI/NO)', 'Vigencia en meses', 'Activo (SI/NO)'],
        self::SHEET_CHECKLIST => ['Hospital', 'Perfil', 'Procesos ProSanet (separados por ;)', 'Curso'],
        self::SHEET_HOSPITALS => ['Hospital', 'Nombres en ProSanet (separados por ;)'],
        self::SHEET_INSURERS => ['Aseguradora', 'Alias (separados por ;)', 'Activo (SI/NO)'],
        self::SHEET_AMOUNTS => ['Proceso', 'Valor asegurado'],
    ];

    /**
     * @var list<array{sheet: string, row: int, message: string}>
     */
    private array $errors = [];

    public function export(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        $courses = HabilitationCourseType::query()->whereNotNull('prosanet_id')->orderBy('prosanet_id')->get();

        $this->writeInstructions($spreadsheet->createSheet());

        $this->writeSheet($spreadsheet, self::SHEET_COURSES, $courses->map(fn (HabilitationCourseType $course) => [
            $course->prosanet_id,
            $course->name,
            implode('; ', $course->aliases ?? []),
            $course->has_expiration ? 'SI' : 'NO',
            $course->validity_months,
            $course->is_active ? 'SI' : 'NO',
        ])->all(), [3 => 'SI/NO', 5 => 'SI/NO']);

        $checklistRows = [];
        $hospitals = HabilitationHospital::query()
            ->with(['profiles' => fn ($query) => $query->orderBy('name'), 'profiles.courseTypes' => fn ($query) => $query->orderBy('prosanet_id')])
            ->orderBy('name')
            ->get();
        foreach ($hospitals as $hospital) {
            foreach ($hospital->profiles as $profile) {
                foreach ($profile->courseTypes->values() as $index => $course) {
                    $checklistRows[] = [
                        $hospital->name,
                        $profile->name,
                        $index === 0 ? implode('; ', $profile->process_aliases ?? []) : null,
                        $this->courseLabel($course->prosanet_id, $course->name),
                    ];
                }
            }
        }
        $checklist = $this->writeSheet($spreadsheet, self::SHEET_CHECKLIST, $checklistRows);
        $this->addListValidation($checklist, 'D', '='.self::SHEET_COURSE_LIST.'!$A$2:$A$'.max(2, $courses->count() + 1));

        $this->writeSheet($spreadsheet, self::SHEET_HOSPITALS, $hospitals->map(fn (HabilitationHospital $hospital) => [
            $hospital->name,
            implode('; ', $hospital->aliases ?? []),
        ])->all());

        $this->writeSheet($spreadsheet, self::SHEET_INSURERS, HabilitationInsurer::query()->orderBy('name')->get()->map(fn (HabilitationInsurer $insurer) => [
            $insurer->name,
            implode('; ', $insurer->aliases ?? []),
            $insurer->is_active ? 'SI' : 'NO',
        ])->all(), [2 => 'SI/NO']);

        $amounts = $this->writeSheet($spreadsheet, self::SHEET_AMOUNTS, HabilitationMinInsuredAmount::query()->orderBy('process')->get()->map(fn (HabilitationMinInsuredAmount $amount) => [
            $amount->process,
            $amount->min_amount,
        ])->all());
        $amounts->getStyle('B2:B'.self::VALIDATION_ROWS)->getNumberFormat()->setFormatCode('#,##0');

        $list = $spreadsheet->createSheet()->setTitle(self::SHEET_COURSE_LIST);
        $list->setCellValue('A1', 'id_curso');
        foreach ($courses->values() as $index => $course) {
            $list->setCellValue('A'.($index + 2), $this->courseLabel($course->prosanet_id, $course->name));
        }
        $list->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Valida el archivo y, si no hay errores y $apply es true, guarda los cambios en una sola transacción.
     *
     * @return array{applied: bool, sheets: list<array{sheet: string, created: int, updated: int, unchanged: int}>, errors: list<array{sheet: string, row: int, message: string}>}
     */
    public function import(string $path, bool $apply): array
    {
        $this->errors = [];
        $spreadsheet = IOFactory::load($path);

        $courses = $this->planCourses($this->rows($spreadsheet, self::SHEET_COURSES));
        $hospitals = $this->planHospitals($this->rows($spreadsheet, self::SHEET_HOSPITALS));
        $insurers = $this->planInsurers($this->rows($spreadsheet, self::SHEET_INSURERS));
        $amounts = $this->planAmounts($this->rows($spreadsheet, self::SHEET_AMOUNTS));
        $profiles = $this->planProfiles($this->rows($spreadsheet, self::SHEET_CHECKLIST), $courses, $hospitals);

        $plans = [
            self::SHEET_COURSES => $courses,
            self::SHEET_CHECKLIST => $profiles,
            self::SHEET_HOSPITALS => $hospitals,
            self::SHEET_INSURERS => $insurers,
            self::SHEET_AMOUNTS => $amounts,
        ];

        $sheets = collect($plans)
            ->filter(fn (?array $plan) => $plan !== null)
            ->map(fn (array $plan, string $sheet) => [
                'sheet' => $sheet,
                'created' => count(array_filter($plan, fn (array $item) => $item['action'] === 'create')),
                'updated' => count(array_filter($plan, fn (array $item) => $item['action'] === 'update')),
                'unchanged' => count(array_filter($plan, fn (array $item) => $item['action'] === 'none')),
            ])
            ->values()
            ->all();

        if ($sheets === [] && $this->errors === []) {
            $this->error('Archivo', 0, 'No se encontró ninguna hoja de parámetros. Descarga la plantilla y usa sus mismos nombres de hoja.');
        }

        $applied = false;
        if ($apply && $this->errors === []) {
            DB::transaction(function () use ($courses, $hospitals, $insurers, $amounts, $profiles) {
                $this->applyCourses($courses ?? []);
                $this->applyHospitals($hospitals ?? []);
                $this->applySimple($insurers ?? []);
                $this->applySimple($amounts ?? []);
                $this->applyProfiles($profiles ?? []);
            });
            $applied = true;
        }

        return ['applied' => $applied, 'sheets' => $sheets, 'errors' => $this->errors];
    }

    /**
     * @param  list<array{row: int, values: array<int, mixed>}>|null  $rows
     * @return list<array<string, mixed>>|null
     */
    private function planCourses(?array $rows): ?array
    {
        if ($rows === null) {
            return null;
        }

        $existing = HabilitationCourseType::query()->whereNotNull('prosanet_id')->get()->keyBy('prosanet_id');
        $plan = [];
        $seen = [];

        foreach ($rows as ['row' => $row, 'values' => $values]) {
            $prosanetId = $this->courseId($values[0] ?? null);
            if ($prosanetId === null) {
                $this->error(self::SHEET_COURSES, $row, 'El id_curso debe ser un número (por ejemplo 12 o "12:GESTION DEL DUELO").');

                continue;
            }
            if (isset($seen[$prosanetId])) {
                $this->error(self::SHEET_COURSES, $row, "El id_curso {$prosanetId} está repetido (también en la fila {$seen[$prosanetId]}).");

                continue;
            }
            $seen[$prosanetId] = $row;

            $course = $existing->get($prosanetId);
            $name = $this->text($values[1] ?? null);
            if ($name === null && $course === null) {
                $this->error(self::SHEET_COURSES, $row, "Falta el nombre del curso nuevo {$prosanetId}.");

                continue;
            }

            $validity = $this->text($values[4] ?? null);
            if ($validity !== null && (! ctype_digit($validity) || (int) $validity < 1 || (int) $validity > 240)) {
                $this->error(self::SHEET_COURSES, $row, 'La vigencia debe ser un número de meses entre 1 y 240, o quedar vacía.');

                continue;
            }

            $hasExpiration = $this->yesNo($values[3] ?? null, $course->has_expiration ?? true, self::SHEET_COURSES, $row);
            $isActive = $this->yesNo($values[5] ?? null, $course->is_active ?? true, self::SHEET_COURSES, $row);
            if ($hasExpiration === null || $isActive === null) {
                continue;
            }

            $attributes = [
                'name' => $name !== null ? mb_strtoupper($name) : $course->name,
                'aliases' => $this->list($values[2] ?? null),
                'has_expiration' => $hasExpiration,
                'validity_months' => $validity !== null ? (int) $validity : null,
                'is_active' => $isActive,
            ];

            $plan[] = $this->planItem($course, $attributes, ['prosanet_id' => $prosanetId, 'code' => 'PS'.$prosanetId]);
        }

        return $plan;
    }

    /**
     * @param  list<array{row: int, values: array<int, mixed>}>|null  $rows
     * @return list<array<string, mixed>>|null
     */
    private function planHospitals(?array $rows): ?array
    {
        if ($rows === null) {
            return null;
        }

        $existing = HabilitationHospital::query()->get();
        $plan = [];
        $seen = [];

        foreach ($rows as ['row' => $row, 'values' => $values]) {
            $name = $this->text($values[0] ?? null);
            if ($name === null) {
                $this->error(self::SHEET_HOSPITALS, $row, 'Falta el nombre del hospital.');

                continue;
            }
            $key = $this->key($name);
            if (isset($seen[$key])) {
                $this->error(self::SHEET_HOSPITALS, $row, "El hospital {$name} está repetido (también en la fila {$seen[$key]}).");

                continue;
            }
            $seen[$key] = $row;

            $hospital = $existing->first(fn (HabilitationHospital $hospital) => $this->key($hospital->name) === $key);
            $plan[] = $this->planItem($hospital, ['aliases' => $this->list($values[1] ?? null)], ['name' => $name], HabilitationHospital::class) + ['key' => $key];
        }

        return $plan;
    }

    /**
     * @param  list<array{row: int, values: array<int, mixed>}>|null  $rows
     * @return list<array<string, mixed>>|null
     */
    private function planInsurers(?array $rows): ?array
    {
        if ($rows === null) {
            return null;
        }

        $existing = HabilitationInsurer::query()->get();
        $plan = [];
        $seen = [];

        foreach ($rows as ['row' => $row, 'values' => $values]) {
            $name = $this->text($values[0] ?? null);
            if ($name === null) {
                $this->error(self::SHEET_INSURERS, $row, 'Falta el nombre de la aseguradora.');

                continue;
            }
            $key = $this->key($name);
            if (isset($seen[$key])) {
                $this->error(self::SHEET_INSURERS, $row, "La aseguradora {$name} está repetida (también en la fila {$seen[$key]}).");

                continue;
            }
            $seen[$key] = $row;

            $insurer = $existing->first(fn (HabilitationInsurer $insurer) => $this->key($insurer->name) === $key);
            $isActive = $this->yesNo($values[2] ?? null, $insurer->is_active ?? true, self::SHEET_INSURERS, $row);
            if ($isActive === null) {
                continue;
            }

            $plan[] = $this->planItem($insurer, ['aliases' => $this->list($values[1] ?? null), 'is_active' => $isActive], ['name' => $name], HabilitationInsurer::class);
        }

        return $plan;
    }

    /**
     * @param  list<array{row: int, values: array<int, mixed>}>|null  $rows
     * @return list<array<string, mixed>>|null
     */
    private function planAmounts(?array $rows): ?array
    {
        if ($rows === null) {
            return null;
        }

        $existing = HabilitationMinInsuredAmount::query()->get();
        $plan = [];
        $seen = [];

        foreach ($rows as ['row' => $row, 'values' => $values]) {
            $process = $this->text($values[0] ?? null);
            if ($process === null) {
                $this->error(self::SHEET_AMOUNTS, $row, 'Falta el proceso.');

                continue;
            }
            $key = $this->key($process);
            if (isset($seen[$key])) {
                $this->error(self::SHEET_AMOUNTS, $row, "El proceso {$process} está repetido (también en la fila {$seen[$key]}).");

                continue;
            }
            $seen[$key] = $row;

            $amount = $this->amount($values[1] ?? null);
            if ($amount === null) {
                $this->error(self::SHEET_AMOUNTS, $row, "El valor asegurado de {$process} debe ser un número mayor a cero.");

                continue;
            }

            $current = $existing->first(fn (HabilitationMinInsuredAmount $item) => $this->key($item->process) === $key);
            $plan[] = $this->planItem($current, ['min_amount' => $amount], ['process' => mb_strtoupper($process)], HabilitationMinInsuredAmount::class);
        }

        return $plan;
    }

    /**
     * @param  list<array{row: int, values: array<int, mixed>}>|null  $rows
     * @param  list<array<string, mixed>>|null  $coursePlan
     * @param  list<array<string, mixed>>|null  $hospitalPlan
     * @return list<array<string, mixed>>|null
     */
    private function planProfiles(?array $rows, ?array $coursePlan, ?array $hospitalPlan): ?array
    {
        if ($rows === null) {
            return null;
        }

        $knownCourseIds = HabilitationCourseType::query()->whereNotNull('prosanet_id')->pluck('prosanet_id')->map(fn ($id) => (int) $id)
            ->merge(collect($coursePlan ?? [])->pluck('create.prosanet_id')->filter())
            ->unique()
            ->flip();
        $hospitals = HabilitationHospital::query()->get();
        $hospitalNames = $this->hospitalNameMap($hospitals, $hospitalPlan ?? []);

        /** @var array<string, array{hospital: string, profile: string, rows: list<int>, processes: list<string>, courses: list<int>}> $groups */
        $groups = [];
        foreach ($rows as ['row' => $row, 'values' => $values]) {
            $hospitalName = $this->text($values[0] ?? null);
            $profileName = $this->text($values[1] ?? null);
            if ($hospitalName === null || $profileName === null) {
                $this->error(self::SHEET_CHECKLIST, $row, 'Cada fila necesita el hospital y el perfil.');

                continue;
            }

            $hospitalName = $hospitalNames[$this->key($hospitalName)] ?? $hospitalName;
            $groupKey = $this->key($hospitalName).'|'.$this->key($profileName);
            $groups[$groupKey] ??= ['hospital' => $hospitalName, 'profile' => $profileName, 'rows' => [], 'processes' => [], 'courses' => []];
            $groups[$groupKey]['rows'][] = $row;
            $groups[$groupKey]['processes'] = array_merge($groups[$groupKey]['processes'], $this->list($values[2] ?? null));

            $courseCell = $this->text($values[3] ?? null);
            if ($courseCell === null) {
                continue;
            }
            $courseId = $this->courseId($courseCell);
            if ($courseId === null || ! $knownCourseIds->has($courseId)) {
                $this->error(self::SHEET_CHECKLIST, $row, "El curso \"{$courseCell}\" no está en el catálogo. Elígelo de la lista o agrégalo en la hoja Cursos.");

                continue;
            }
            $groups[$groupKey]['courses'][] = $courseId;
        }

        $plan = [];
        foreach ($groups as $group) {
            $firstRow = $group['rows'][0];
            $hospital = $this->findHospital($hospitals, $group['hospital']);
            if ($hospital === null && ! isset($hospitalNames[$this->key($group['hospital'])])) {
                $this->error(self::SHEET_CHECKLIST, $firstRow, "El hospital {$group['hospital']} no existe. Agrégalo en la hoja Hospitales.");

                continue;
            }

            $courseIds = array_values(array_unique($group['courses']));
            sort($courseIds);
            if ($courseIds === []) {
                $this->error(self::SHEET_CHECKLIST, $firstRow, "El perfil {$group['profile']} ({$group['hospital']}) no tiene cursos.");

                continue;
            }

            $profile = $hospital?->profiles()->with('courseTypes:id,prosanet_id')->get()
                ->first(fn (HabilitationRequirementProfile $profile) => $this->key($profile->name) === $this->key($group['profile']));
            $processes = array_values(array_unique($group['processes']));
            $currentProcesses = $profile?->process_aliases ?? [];
            $currentCourses = $profile ? $profile->courseTypes->pluck('prosanet_id')->map(fn ($id) => (int) $id)->sort()->values()->all() : [];
            $newProcesses = $processes !== [] ? $processes : $currentProcesses;

            $plan[] = [
                'action' => $profile === null ? 'create' : ($currentProcesses === $newProcesses && $currentCourses === $courseIds ? 'none' : 'update'),
                'model' => $profile,
                'hospital' => $group['hospital'],
                'name' => $group['profile'],
                'process_aliases' => $newProcesses,
                'course_ids' => $courseIds,
            ];
        }

        return $plan;
    }

    /**
     * Nombre y nombres en ProSanet de cada hospital (los existentes y los que trae el archivo) => nombre del hospital.
     *
     * @param  Collection<int, HabilitationHospital>  $hospitals
     * @param  list<array<string, mixed>>  $hospitalPlan
     * @return array<string, string>
     */
    private function hospitalNameMap(Collection $hospitals, array $hospitalPlan): array
    {
        $map = [];
        foreach ($hospitals as $hospital) {
            $planned = collect($hospitalPlan)->first(fn (array $item) => ($item['model'] ?? null)?->is($hospital));
            foreach ([$hospital->name, ...($planned['attributes']['aliases'] ?? $hospital->aliases ?? [])] as $name) {
                $map[$this->key($name)] = $hospital->name;
            }
        }
        foreach (collect($hospitalPlan)->where('action', 'create') as $item) {
            foreach ([$item['create']['name'], ...$item['create']['aliases']] as $name) {
                $map[$this->key($name)] ??= $item['create']['name'];
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $identity
     * @param  class-string|null  $class
     * @return array<string, mixed>
     */
    private function planItem(mixed $model, array $attributes, array $identity, ?string $class = HabilitationCourseType::class): array
    {
        if ($model === null) {
            return ['action' => 'create', 'class' => $class, 'create' => $identity + $attributes];
        }

        $changed = collect($attributes)->contains(fn ($value, string $field) => $model->{$field} != $value || (is_array($value) && ($model->{$field} ?? []) !== $value));

        return ['action' => $changed ? 'update' : 'none', 'model' => $model, 'attributes' => $attributes];
    }

    /**
     * @param  list<array<string, mixed>>  $plan
     */
    private function applyCourses(array $plan): void
    {
        $this->applySimple($plan);
    }

    /**
     * @param  list<array<string, mixed>>  $plan
     */
    private function applyHospitals(array $plan): void
    {
        $this->applySimple($plan);
    }

    /**
     * @param  list<array<string, mixed>>  $plan
     */
    private function applySimple(array $plan): void
    {
        foreach ($plan as $item) {
            match ($item['action']) {
                'create' => $item['class']::query()->create($item['create']),
                'update' => $item['model']->update($item['attributes']),
                default => null,
            };
        }
    }

    /**
     * @param  list<array<string, mixed>>  $plan
     */
    private function applyProfiles(array $plan): void
    {
        $hospitals = HabilitationHospital::query()->get();
        $courseIds = HabilitationCourseType::query()->whereNotNull('prosanet_id')->pluck('id', 'prosanet_id');

        foreach ($plan as $item) {
            if ($item['action'] === 'none') {
                continue;
            }

            $profile = $item['model'] ?? new HabilitationRequirementProfile([
                'habilitation_hospital_id' => $this->findHospital($hospitals, $item['hospital'])->id,
                'name' => $item['name'],
            ]);
            $profile->process_aliases = $item['process_aliases'];
            $profile->save();
            $profile->courseTypes()->sync(collect($item['course_ids'])->map(fn (int $id) => $courseIds[$id])->all());
        }
    }

    /**
     * @param  Collection<int, HabilitationHospital>  $hospitals
     */
    private function findHospital(Collection $hospitals, string $name): ?HabilitationHospital
    {
        $key = $this->key($name);

        return $hospitals->first(fn (HabilitationHospital $hospital) => $this->key($hospital->name) === $key
            || collect($hospital->aliases ?? [])->contains(fn (string $alias) => $this->key($alias) === $key));
    }

    /**
     * Filas con datos de una hoja (desde la 2), o null si el archivo no trae esa hoja.
     *
     * @return list<array{row: int, values: array<int, mixed>}>|null
     */
    private function rows(Spreadsheet $spreadsheet, string $sheetName): ?array
    {
        $sheet = collect($spreadsheet->getAllSheets())->first(fn (Worksheet $sheet) => $this->key($sheet->getTitle()) === $this->key($sheetName));
        if ($sheet === null) {
            return null;
        }

        $columns = count(self::HEADERS[$sheetName]);
        $rows = [];
        foreach ($sheet->getRowIterator(2) as $row) {
            $values = [];
            foreach ($row->getCellIterator('A', chr(ord('A') + $columns - 1)) as $cell) {
                $values[] = $cell->getCalculatedValue();
            }
            if (collect($values)->every(fn ($value) => $this->text($value) === null)) {
                continue;
            }
            $rows[] = ['row' => $row->getRowIndex(), 'values' => $values];
        }

        return $rows;
    }

    /**
     * @param  array<int, list<mixed>>  $rows
     * @param  array<int, string>  $yesNoColumns  índice de columna (desde 0) => tipo de validación
     */
    private function writeSheet(Spreadsheet $spreadsheet, string $title, array $rows, array $yesNoColumns = []): Worksheet
    {
        $sheet = $spreadsheet->createSheet()->setTitle($title);
        $headers = self::HEADERS[$title];
        $sheet->fromArray($headers, null, 'A1');
        if ($rows !== []) {
            $sheet->fromArray($rows, null, 'A2', true);
        }

        $lastColumn = chr(ord('A') + count($headers) - 1);
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F5C99');
        $sheet->freezePane('A2');
        foreach (range('A', $lastColumn) as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        foreach (array_keys($yesNoColumns) as $index) {
            $this->addListValidation($sheet, chr(ord('A') + $index), '"SI,NO"');
        }

        return $sheet;
    }

    private function addListValidation(Worksheet $sheet, string $column, string $formula): void
    {
        $validation = new DataValidation;
        $validation->setType(DataValidation::TYPE_LIST)
            ->setErrorStyle(DataValidation::STYLE_STOP)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowErrorMessage(true)
            ->setErrorTitle('Valor no válido')
            ->setError('Elige un valor de la lista.')
            ->setFormula1($formula);
        $sheet->setDataValidation("{$column}2:{$column}".self::VALIDATION_ROWS, $validation);
    }

    private function writeInstructions(Worksheet $sheet): void
    {
        $sheet->setTitle('Instrucciones');
        $lines = [
            'Parámetros de documentos de habilitación',
            '',
            'Edita las hojas y vuelve a importar este archivo desde Parámetros › Importar Excel. Antes de guardar verás un resumen de los cambios.',
            'La importación agrega y actualiza; no borra nada. Para dejar de usar un curso o una aseguradora, pon NO en la columna Activo.',
            'Puedes quitar las hojas que no quieras modificar: solo se procesan las que estén en el archivo.',
            '',
            'Cursos: el id_curso es el de ProSanet. Si el id no existe, se crea el curso.',
            'Checklist: una fila por cada curso obligatorio del perfil, igual que la importación de cursos de ProSanet. El curso se elige de la lista ("id:NOMBRE").',
            '   Los cursos de cada perfil que aparezca en la hoja se reemplazan por los que estén listados. Los perfiles que no aparezcan no cambian.',
            '   Los procesos de ProSanet (cargos) que corresponden al perfil se escriben separados por ";" en cualquiera de sus filas.',
            'Hospitales: el nombre y los nombres con los que aparece en ProSanet, separados por ";".',
            'Aseguradoras: nombre y otras formas en que aparece en las pólizas, separadas por ";".',
            'Montos: valor asegurado mínimo por proceso, en pesos.',
        ];
        foreach ($lines as $index => $line) {
            $sheet->setCellValue('A'.($index + 1), $line);
        }
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getColumnDimension('A')->setWidth(140);
    }

    private function courseLabel(int|string|null $prosanetId, string $name): string
    {
        return "{$prosanetId}:".mb_strtoupper($name);
    }

    private function courseId(mixed $value): ?int
    {
        $text = $this->text($value);
        if ($text === null || ! preg_match('/^\s*(\d+)\s*(?::.*)?$/u', $text, $matches)) {
            return null;
        }

        return (int) $matches[1] > 0 ? (int) $matches[1] : null;
    }

    private function amount(mixed $value): ?int
    {
        if (is_int($value) || is_float($value)) {
            return $value > 0 ? (int) round($value) : null;
        }

        $text = preg_replace('/[.,]\d{2}$/', '', (string) $this->text($value));
        $digits = preg_replace('/\D/', '', (string) $text);

        return $digits !== '' && (int) $digits > 0 ? (int) $digits : null;
    }

    private function yesNo(mixed $value, bool $default, string $sheet, int $row): ?bool
    {
        $text = $this->text($value);
        if ($text === null) {
            return $default;
        }

        return match (Str::ascii(mb_strtolower($text))) {
            'si', 's', 'yes', 'x', '1', 'true', 'verdadero' => true,
            'no', 'n', '0', 'false', 'falso' => false,
            default => tap(null, fn () => $this->error($sheet, $row, "\"{$text}\" no es válido; escribe SI o NO.")),
        };
    }

    /**
     * @return list<string>
     */
    private function list(mixed $value): array
    {
        return collect(preg_split('/[;\n]/u', (string) $this->text($value)))
            ->map(fn (string $item) => mb_strtoupper(trim($item)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim(is_float($value) && floor($value) === $value ? (string) (int) $value : (string) $value);

        return $text === '' ? null : $text;
    }

    private function key(string $value): string
    {
        return Str::upper(Str::squish(Str::ascii($value)));
    }

    private function error(string $sheet, int $row, string $message): void
    {
        $this->errors[] = ['sheet' => $sheet, 'row' => $row, 'message' => $message];
    }
}
