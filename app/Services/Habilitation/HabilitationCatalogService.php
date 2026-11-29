<?php

namespace App\Services\Habilitation;

use App\Models\HabilitationCourseType;
use App\Models\HabilitationHospital;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
use App\Models\HabilitationRequirementProfile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class HabilitationCatalogService
{
    /**
     * @var Collection<int, HabilitationCourseType>|null
     */
    private ?Collection $courseTypes = null;

    /**
     * @var Collection<int, HabilitationInsurer>|null
     */
    private ?Collection $insurers = null;

    /**
     * @var Collection<int, HabilitationHospital>|null
     */
    private ?Collection $hospitals = null;

    /**
     * @var array<string, HabilitationRequirementProfile|null>
     */
    private array $resolvedProfiles = [];

    /**
     * Normaliza para comparar: sin tildes, en minúsculas, sin sufijos de género como "(A)" y sin signos.
     */
    public static function normalize(?string $value): string
    {
        return Str::of((string) $value)
            ->ascii()
            ->lower()
            ->replaceMatches('/\(\s*[a-z]{1,2}\s*\)/', ' ')
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->squish()
            ->toString();
    }

    /**
     * Indica si $needle aparece en $haystack como palabras completas (ambos normalizados).
     */
    public static function containsWords(string $haystack, string $needle): bool
    {
        return $needle !== '' && str_contains(" {$haystack} ", " {$needle} ");
    }

    /**
     * @return Collection<int, HabilitationCourseType>
     */
    public function courseTypes(): Collection
    {
        return $this->courseTypes ??= HabilitationCourseType::query()->active()->get();
    }

    public function courseTypeByProsanetId(?int $prosanetId): ?HabilitationCourseType
    {
        return $prosanetId ? $this->courseTypes()->firstWhere('prosanet_id', $prosanetId) : null;
    }

    public function matchCourseType(?string $name): ?HabilitationCourseType
    {
        $normalizedName = self::normalize($name);

        return $this->courseTypes()->first(fn (HabilitationCourseType $course) => self::normalize($course->name) === $normalizedName)
            ?? $this->matchByNames($this->courseTypes(), $name);
    }

    /**
     * Curso del catálogo para un certificado leído por la IA.
     *
     * Contrasta el curso sugerido por la IA con el nombre que aparece en el certificado: si el nombre corresponde
     * claramente a otro curso del catálogo y no menciona el sugerido, prevalece el nombre. Si el curso tiene una
     * versión propia de un hospital (p. ej. "CODIGO ROJO" y "CODIGO ROJO - HMFS"), usa la que exige el perfil del afiliado.
     */
    public function resolveCourse(?int $suggestedProsanetId, ?string $certificateName, ?HabilitationRequirementProfile $profile = null): ?HabilitationCourseType
    {
        $suggested = $this->courseTypeByProsanetId($suggestedProsanetId);
        $byName = $this->matchCourseType($certificateName);

        $course = match (true) {
            $suggested === null => $byName,
            $byName === null, $byName->is($suggested) => $suggested,
            $this->isRefinementOf($this->longestMention($certificateName, $byName), $this->longestMention($certificateName, $suggested)) => $byName,
            $this->longestMention($certificateName, $suggested) !== null => $suggested,
            default => $byName,
        };

        return $course ? $this->canonicalCourse($this->preferProfileVariant($course, $profile)) : null;
    }

    /**
     * Ids de ProSanet de los cursos equivalentes al indicado (incluido él mismo).
     *
     * @return list<int>
     */
    public function equivalentProsanetIds(?int $prosanetId): array
    {
        if ($prosanetId === null) {
            return [];
        }

        foreach ((array) config('habilitation.course_equivalences', []) as $canonical => $equivalents) {
            $group = [(int) $canonical, ...array_map('intval', (array) $equivalents)];

            if (in_array($prosanetId, $group, true)) {
                return $group;
            }
        }

        return [$prosanetId];
    }

    /**
     * Curso con el que se registra un grupo de cursos equivalentes (p. ej. un certificado de sarampión se registra con el 48).
     */
    private function canonicalCourse(HabilitationCourseType $course): HabilitationCourseType
    {
        $canonicalId = $this->equivalentProsanetIds($course->prosanet_id)[0] ?? null;

        return $canonicalId !== null && $canonicalId !== $course->prosanet_id
            ? ($this->courseTypeByProsanetId($canonicalId) ?? $course)
            : $course;
    }

    /**
     * Si el curso tiene variantes por hospital, devuelve la que pertenece a los cursos obligatorios del perfil.
     */
    private function preferProfileVariant(HabilitationCourseType $course, ?HabilitationRequirementProfile $profile): HabilitationCourseType
    {
        if (! $profile) {
            return $course;
        }

        $baseName = $this->baseCourseName($course);
        $variants = $this->courseTypes()->filter(fn (HabilitationCourseType $candidate) => $this->baseCourseName($candidate) === $baseName);

        if ($variants->count() < 2) {
            return $course;
        }

        $requiredIds = $profile->courseTypes->pluck('id');

        if ($requiredIds->contains($course->id)) {
            return $course;
        }

        return $variants->first(fn (HabilitationCourseType $variant) => $requiredIds->contains($variant->id)) ?? $course;
    }

    /**
     * Nombre del curso sin el sufijo de hospital ("CODIGO ROJO - HMFS" → "codigo rojo").
     */
    private function baseCourseName(HabilitationCourseType $course): string
    {
        $name = self::normalize($course->name);

        foreach ($this->hospitalNames() as $hospitalName) {
            $name = preg_replace('/\s+'.preg_quote($hospitalName, '/').'$/', '', $name) ?? $name;
        }

        return $name;
    }

    /**
     * @return list<string>
     */
    private function hospitalNames(): array
    {
        $this->hospitals ??= HabilitationHospital::query()->with('profiles.courseTypes')->get()
            ->each(fn (HabilitationHospital $hospital) => $hospital->profiles->each->setRelation('hospital', $hospital));

        return $this->hospitals
            ->flatMap(fn (HabilitationHospital $hospital) => $hospital->searchableNames())
            ->map(fn (string $name) => self::normalize($name))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Nombre o alias más largo del curso que aparece en el nombre del certificado (normalizado), o null si no aparece.
     */
    private function longestMention(?string $certificateName, HabilitationCourseType $course): ?string
    {
        $normalizedName = self::normalize($certificateName);

        return collect($course->searchableNames())
            ->map(fn (string $searchable) => self::normalize($searchable))
            ->filter(fn (string $searchable) => self::containsWords($normalizedName, $searchable))
            ->sortByDesc(fn (string $searchable) => mb_strlen($searchable))
            ->first();
    }

    /**
     * Indica si una mención es una versión más específica de otra ("codigo rojo hmfs" respecto a "codigo rojo").
     */
    private function isRefinementOf(?string $specific, ?string $general): bool
    {
        return $specific !== null && $general !== null && $specific !== $general && self::containsWords($specific, $general);
    }

    public function matchInsurer(?string $name): ?HabilitationInsurer
    {
        $this->insurers ??= HabilitationInsurer::query()->active()->get();

        return $this->matchByNames($this->insurers, $name);
    }

    /**
     * Monto mínimo asegurado del proceso; usa el proceso configurado más específico contenido en el cargo.
     */
    public function minInsuredAmountFor(?string $process): ?int
    {
        $normalizedProcess = self::normalize($process);

        if ($normalizedProcess === '') {
            return null;
        }

        return HabilitationMinInsuredAmount::query()->get()
            ->filter(fn (HabilitationMinInsuredAmount $amount) => self::containsWords($normalizedProcess, self::normalize($amount->process)))
            ->sortByDesc(fn (HabilitationMinInsuredAmount $amount) => mb_strlen(self::normalize($amount->process)))
            ->first()
            ?->min_amount;
    }

    /**
     * Si el cliente del convenio es el personal administrativo del sindicato (p. ej. "ADMON").
     */
    public function isUnionStaff(?string $client): bool
    {
        $normalized = self::normalize($client);

        return $normalized !== '' && collect(config('habilitation.union_staff_clients', []))
            ->contains(fn (string $staffClient) => self::containsWords($normalized, self::normalize($staffClient)));
    }

    /**
     * Hospital del checklist que corresponde al cliente del convenio en ProSanet (p. ej. "HLM - GRUPO 1" → LA MARIA).
     */
    public function matchHospital(?string $client): ?HabilitationHospital
    {
        $compactClient = str_replace(' ', '', self::normalize($client));

        if ($compactClient === '') {
            return null;
        }

        $this->hospitals ??= HabilitationHospital::query()->with('profiles.courseTypes')->get();

        return $this->hospitals->first(fn (HabilitationHospital $hospital) => collect($hospital->searchableNames())
            ->contains(fn (string $alias) => ($compactAlias = str_replace(' ', '', self::normalize($alias))) !== '' && str_contains($compactClient, $compactAlias)));
    }

    /**
     * Perfil de requisitos del afiliado: dentro del hospital, el perfil con el alias de proceso más específico contenido en el cargo.
     */
    public function resolveProfile(?string $client, ?string $process): ?HabilitationRequirementProfile
    {
        // Muchos afiliados comparten hospital y cargo: se resuelve una vez por combinación.
        $cacheKey = "{$client}|{$process}";
        if (array_key_exists($cacheKey, $this->resolvedProfiles)) {
            return $this->resolvedProfiles[$cacheKey];
        }

        return $this->resolvedProfiles[$cacheKey] = $this->findProfile($client, $process);
    }

    private function findProfile(?string $client, ?string $process): ?HabilitationRequirementProfile
    {
        $hospital = $this->matchHospital($client);
        $normalizedProcess = self::normalize($process);

        if (! $hospital || $normalizedProcess === '') {
            return null;
        }

        return $hospital->profiles
            ->map(function (HabilitationRequirementProfile $profile) use ($normalizedProcess) {
                $longest = collect($profile->process_aliases ?? [])
                    ->map(fn (string $alias) => self::normalize($alias))
                    ->filter(fn (string $alias) => self::containsWords($normalizedProcess, $alias))
                    ->max(fn (string $alias) => mb_strlen($alias));

                return ['profile' => $profile, 'score' => $longest ?? 0];
            })
            ->filter(fn (array $match) => $match['score'] > 0)
            ->sortByDesc('score')
            ->first()['profile'] ?? null;
    }

    /**
     * @template TModel of HabilitationCourseType|HabilitationInsurer
     *
     * @param  Collection<int, TModel>  $candidates
     * @return TModel|null
     */
    private function matchByNames(Collection $candidates, ?string $name): HabilitationCourseType|HabilitationInsurer|null
    {
        $normalizedName = self::normalize($name);

        if ($normalizedName === '') {
            return null;
        }

        $best = null;
        $bestLength = 0;

        foreach ($candidates as $candidate) {
            foreach ($candidate->searchableNames() as $searchable) {
                $normalizedSearchable = self::normalize($searchable);

                if (mb_strlen($normalizedSearchable) > $bestLength && self::containsWords($normalizedName, $normalizedSearchable)) {
                    $best = $candidate;
                    $bestLength = mb_strlen($normalizedSearchable);
                }
            }
        }

        return $best;
    }
}
