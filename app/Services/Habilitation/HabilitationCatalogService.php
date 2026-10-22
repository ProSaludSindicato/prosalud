<?php

namespace App\Services\Habilitation;

use App\Models\HabilitationCourseType;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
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

    public static function normalize(?string $value): string
    {
        return Str::of((string) $value)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->squish()->toString();
    }

    public function matchCourseType(?string $name): ?HabilitationCourseType
    {
        $this->courseTypes ??= HabilitationCourseType::query()->active()->get();

        return $this->matchByNames($this->courseTypes, $name);
    }

    public function matchInsurer(?string $name): ?HabilitationInsurer
    {
        $this->insurers ??= HabilitationInsurer::query()->active()->get();

        return $this->matchByNames($this->insurers, $name);
    }

    /**
     * Monto mínimo asegurado para el proceso; admite coincidencia parcial ("AUXILIAR" ⊂ "AUXILIAR DE ENFERMERIA").
     */
    public function minInsuredAmountFor(?string $process): ?int
    {
        $normalizedProcess = self::normalize($process);

        if ($normalizedProcess === '') {
            return null;
        }

        $amounts = HabilitationMinInsuredAmount::query()->get();

        $exact = $amounts->first(fn (HabilitationMinInsuredAmount $amount) => self::normalize($amount->process) === $normalizedProcess);

        if ($exact) {
            return $exact->min_amount;
        }

        return $amounts
            ->filter(fn (HabilitationMinInsuredAmount $amount) => str_contains($normalizedProcess, self::normalize($amount->process)))
            ->max('min_amount');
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
                $normalizedSearchable = self::normalize($searchable);

                if ($normalizedSearchable !== '' && ($normalizedName === $normalizedSearchable || str_contains($normalizedName, $normalizedSearchable))) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
