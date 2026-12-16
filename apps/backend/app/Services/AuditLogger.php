<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Request;

final class AuditLogger
{
    /** @param  array<string, mixed>  $context */
    public function log(?int $restaurantId, ?int $userId, string $action, ?string $subjectType = null, ?int $subjectId = null, array $context = []): void
    {
        foreach (array_keys($context) as $key) {
            if (preg_match('/password|pin|secret|token|groq|cvv|pan/i', (string) $key)) {
                $context[$key] = '[redacted]';
            }
        }

        AuditLog::withoutGlobalScopes()->create([
            'restaurant_id' => $restaurantId,
            'user_id' => $userId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'context' => $context,
            'ip' => Request::ip(),
        ]);
    }
}
