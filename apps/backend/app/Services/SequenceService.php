<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NumberSequence;
use App\Support\DomainException;
use Illuminate\Database\UniqueConstraintViolationException;

final class SequenceService
{
    public function ensure(int $branchId, string $series): void
    {
        $exists = NumberSequence::query()->where('branch_id', $branchId)->where('series', $series)->exists();
        if ($exists) {
            return;
        }

        try {
            NumberSequence::query()->create([
                'branch_id' => $branchId,
                'series' => $series,
                'current' => 0,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request created the row first.
        }
    }

    public function next(int $branchId, string $series): int
    {
        $row = NumberSequence::query()
            ->where('branch_id', $branchId)
            ->where('series', $series)
            ->lockForUpdate()
            ->first();

        if (! $row) {
            throw new DomainException('Numbering is not configured for this branch.');
        }

        $row->current++;
        $row->save();

        return (int) $row->current;
    }
}
