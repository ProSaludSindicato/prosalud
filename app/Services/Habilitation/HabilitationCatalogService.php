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

        foreach ($candidates as $candidate) {
            foreach ($candidate->searchableNames() as $searchable) {
                if (self::containsWords($normalizedName, self::normalize($searchable))) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
