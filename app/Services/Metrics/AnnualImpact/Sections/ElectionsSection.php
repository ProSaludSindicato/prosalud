<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\CandidateVotingPeriod;
use App\Models\Vote;

class ElectionsSection extends AbstractSection
{
    public function key(): string
    {
        return 'elections';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('votes')) {
            return ['available' => false];
        }

        $base = $this->inPeriod(Vote::query(), 'vote_timestamp');
        $periodNames = $this->hasTables('candidate_voting_periods')
            ? CandidateVotingPeriod::query()->pluck('name', 'election_key')
            : collect();

        $elections = [];
        foreach ($this->countBy($base, 'candidate_election_key', null, '(sin clave)') as $key => $votes) {
            $electionVotes = $key === '(sin clave)'
                ? (clone $base)->whereNull('candidate_election_key')
                : (clone $base)->where('candidate_election_key', $key);

            $elections[] = [
                'election_key' => $key,
                'name' => $periodNames->get($key) ?? $key,
                'votes' => $votes,
                'unique_voters' => (clone $electionVotes)->distinct()->count('voter_document_number'),
                'first_vote_at' => (clone $electionVotes)->min('vote_timestamp'),
                'last_vote_at' => (clone $electionVotes)->max('vote_timestamp'),
                'by_hospital' => $this->countBy($electionVotes, 'voter_hospital'),
                'by_day' => (clone $electionVotes)
                    ->selectRaw('DATE(vote_timestamp) as day, COUNT(*) as total')
                    ->groupBy('day')
                    ->orderBy('day')
                    ->toBase()
                    ->pluck('total', 'day')
                    ->map(fn ($value): int => (int) $value)
                    ->all(),
            ];
        }

        return [
            'available' => true,
            'total_votes' => (clone $base)->count(),
            'unique_voters' => (clone $base)->distinct()->count('voter_document_number'),
            'by_month' => $this->monthly(Vote::query(), 'vote_timestamp'),
            'by_hour' => (clone $base)
                ->selectRaw('HOUR(vote_timestamp) as hour, COUNT(*) as total')
                ->groupBy('hour')
                ->orderBy('hour')
                ->toBase()
                ->pluck('total', 'hour')
                ->map(fn ($value): int => (int) $value)
                ->all(),
            'elections' => $elections,
        ];
    }
}
