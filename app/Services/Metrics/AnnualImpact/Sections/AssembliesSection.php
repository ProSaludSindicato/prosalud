<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyProxy;
use App\Models\AssemblyQuestion;
use App\Models\AssemblyVote;

class AssembliesSection extends AbstractSection
{
    public function key(): string
    {
        return 'assemblies';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('assemblies', 'assembly_attendances', 'assembly_votes', 'assembly_questions')) {
            return ['available' => false];
        }

        $attendances = $this->inPeriod(AssemblyAttendance::query(), 'authenticated_at');
        $votes = $this->inPeriod(AssemblyVote::query(), 'voted_at');
        $hasProxies = $this->hasTables('assembly_proxies');

        $assemblyIds = (clone $attendances)->whereNotNull('assembly_id')->distinct()->pluck('assembly_id')
            ->merge((clone $votes)->whereNotNull('assembly_id')->distinct()->pluck('assembly_id'))
            ->unique()
            ->values();

        $assemblies = Assembly::query()->whereIn('id', $assemblyIds)->orderBy('start_date')->get()
            ->map(function (Assembly $assembly) use ($hasProxies): array {
                $assemblyAttendances = AssemblyAttendance::query()->where('assembly_id', $assembly->id);
                $assemblyVotes = AssemblyVote::query()->where('assembly_id', $assembly->id);
                $questions = AssemblyQuestion::query()->where('assembly_id', $assembly->id)->count();
                $voteCount = (clone $assemblyVotes)->count();
                $firstCheckIn = (clone $assemblyAttendances)->min('authenticated_at');
                $lastVote = (clone $assemblyVotes)->max('voted_at');

                return [
                    'id' => $assembly->id,
                    'name' => $assembly->name,
                    'start_date' => $assembly->start_date?->toDateTimeString(),
                    'attendances' => (clone $assemblyAttendances)->count(),
                    'delegates' => (clone $assemblyAttendances)->where('is_delegate', true)->count(),
                    'questions' => $questions,
                    'votes' => $voteCount,
                    'average_votes_per_question' => $questions > 0 ? round($voteCount / $questions, 1) : null,
                    'proxies' => $hasProxies
                        ? AssemblyProxy::query()->where('assembly_id', $assembly->id)->whereNull('revoked_at')->count()
                        : 0,
                    'digital_signatures' => (clone $assemblyAttendances)->whereNotNull('signature_path')->count(),
                    'session_hours' => $firstCheckIn && $lastVote
                        ? round(max(0, strtotime((string) $lastVote) - strtotime((string) $firstCheckIn)) / 3600, 1)
                        : null,
                ];
            })
            ->all();

        $attendancesByMonth = $this->monthly(AssemblyAttendance::query(), 'authenticated_at');
        $votesByMonth = $this->monthly(AssemblyVote::query(), 'voted_at');

        return [
            'available' => true,
            'totals' => [
                'assemblies' => count($assemblies),
                'attendances' => (clone $attendances)->count(),
                'votes' => (clone $votes)->count(),
                'questions' => AssemblyQuestion::query()->whereIn('assembly_id', $assemblyIds)->count(),
                'digital_signatures' => (clone $attendances)->whereNotNull('signature_path')->count(),
            ],
            'attendances_by_month' => $attendancesByMonth,
            'votes_by_month' => $votesByMonth,
            'by_month' => $this->sumSeries($attendancesByMonth, $votesByMonth),
            'assemblies' => $assemblies,
        ];
    }
}
