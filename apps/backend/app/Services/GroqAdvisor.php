<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AiRequestLog;
use Illuminate\Support\Facades\Http;
use Throwable;

final class GroqAdvisor
{
    public function enabled(string $purpose): bool
    {
        return (bool) config('advisors.'.$purpose) && filled(config('advisors.groq_key'));
    }

    public function ask(int $restaurantId, string $purpose, string $system, array $facts): ?array
    {
        if (! $this->enabled($purpose)) {
            return null;
        }
        $begin = hrtime(true);
        $status = 'unavailable';
        try {
            $response = Http::withToken((string) config('advisors.groq_key'))->acceptJson()
                ->withoutRedirecting()->connectTimeout(2)->timeout(6)
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => config('advisors.groq_model'),
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => json_encode($facts, JSON_THROW_ON_ERROR)],
                    ],
                    'response_format' => ['type' => 'json_object'],
                    'temperature' => 0.1,
                    'max_completion_tokens' => 350,
                ]);
            if (! $response->successful()) {
                return null;
            }
            $content = $response->json('choices.0.message.content');
            $decoded = is_string($content) ? json_decode($content, true, 16, JSON_THROW_ON_ERROR) : null;
            $status = is_array($decoded) ? 'received' : 'invalid';

            return is_array($decoded) ? $decoded : null;
        } catch (Throwable) {
            return null;
        } finally {
            try {
                AiRequestLog::query()->create([
                    'restaurant_id' => $restaurantId, 'purpose' => $purpose, 'provider' => 'groq',
                    'status' => $status, 'latency_ms' => (int) ((hrtime(true) - $begin) / 1_000_000),
                ]);
            } catch (Throwable) {
                // Optional advice still returns its local fallback when logging is unavailable.
            }
        }
    }
}
