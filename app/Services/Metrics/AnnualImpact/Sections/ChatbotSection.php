<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\ChatbotConversation;
use Illuminate\Support\Str;

class ChatbotSection extends AbstractSection
{
    public function key(): string
    {
        return 'chatbot';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('chatbot_conversations')) {
            return ['available' => false];
        }

        $base = $this->inPeriod(ChatbotConversation::query(), 'created_at');
        $questions = (clone $base)->count();
        $conversations = (clone $base)->distinct()->count('conversation_id');
        $likes = (clone $base)->where('feedback', 'like')->count();
        $dislikes = (clone $base)->where('feedback', 'dislike')->count();

        return [
            'available' => true,
            'total_questions' => $questions,
            'conversations' => $conversations,
            'average_questions_per_conversation' => $conversations > 0 ? round($questions / $conversations, 1) : null,
            'by_month' => $this->monthly(ChatbotConversation::query(), 'created_at'),
            'by_hour' => (clone $base)
                ->selectRaw('HOUR(created_at) as hour, COUNT(*) as total')
                ->groupBy('hour')
                ->orderBy('hour')
                ->toBase()
                ->pluck('total', 'hour')
                ->map(fn ($value): int => (int) $value)
                ->all(),
            'feedback' => [
                'like' => $likes,
                'dislike' => $dislikes,
                'none' => $questions - $likes - $dislikes,
                'feedback_rate' => $this->percentage($likes + $dislikes, $questions),
                'positive_rate' => $this->percentage($likes, $likes + $dislikes),
            ],
            'disliked_samples' => (clone $base)
                ->where('feedback', 'dislike')
                ->latest()
                ->limit(50)
                ->get(['created_at', 'user_question', 'bot_answer'])
                ->map(fn (ChatbotConversation $conversation): array => [
                    'date' => $conversation->created_at?->toDateTimeString(),
                    'question' => Str::limit((string) $conversation->user_question, 500),
                    'answer' => Str::limit((string) $conversation->bot_answer, 500),
                ])
                ->all(),
        ];
    }
}
