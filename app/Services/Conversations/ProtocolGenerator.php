<?php

namespace App\Services\Conversations;

use App\Models\ProtocolSequence;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Sequential protocol numbers per tenant and year: 2026000001, 2026000002...
 */
class ProtocolGenerator
{
    public function next(?int $year = null): string
    {
        $year ??= (int) now()->year;

        return DB::transaction(function () use ($year) {
            $sequence = ProtocolSequence::query()->where('year', $year)->lockForUpdate()->first();

            if (! $sequence) {
                // Savepoint: a concurrent creation must not abort the outer transaction.
                try {
                    $sequence = DB::transaction(fn () => ProtocolSequence::create(['year' => $year, 'last_value' => 0]));
                } catch (UniqueConstraintViolationException) {
                    $sequence = ProtocolSequence::query()->where('year', $year)->lockForUpdate()->firstOrFail();
                }
            }

            $sequence->increment('last_value');

            return sprintf('%d%06d', $year, $sequence->last_value);
        });
    }
}
