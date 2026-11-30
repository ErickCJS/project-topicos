<?php

namespace App\Services\Citizen;

use App\Models\admin\Programming;
use App\Models\admin\Zone;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class CitizenProgrammingService
{
    public function paginate(
        Zone $zone,
        string $from,
        string $to,
        ?string $status,
        int $perPage,
        int $page
    ): LengthAwarePaginator {
        $statusExpression = '
            CASE
                WHEN programmings.finished_at IS NOT NULL
                    OR programmings.status = ?
                    THEN ?
                WHEN programmings.started_at IS NOT NULL
                    OR programmings.status = ?
                    THEN ?
                ELSE programmings.status
            END
        ';

        $bindings = [
            Programming::STATUS_FINISHED,
            Programming::STATUS_FINISHED,
            Programming::STATUS_STARTED,
            Programming::STATUS_STARTED,
        ];

        $query = Programming::query()
            ->select('programmings.*')
            ->selectRaw(
                $statusExpression.' AS effective_status',
                $bindings
            )
            ->with([
                'shift:id,name,start_time,end_time',
                'vehicle:id,name,plate',
            ])
            ->where('programmings.zone_id', $zone->id)
            ->whereBetween('programmings.date', [$from, $to])
            ->whereIn('programmings.status', [
                Programming::STATUS_PROGRAMMED,
                Programming::STATUS_RESCHEDULED,
                Programming::STATUS_STARTED,
                Programming::STATUS_FINISHED,
            ])
            ->whereNotExists(function ($replacement) {
                $replacement
                    ->selectRaw('1')
                    ->from('programmings as replacement')
                    ->whereColumn(
                        'replacement.parent_programming_id',
                        'programmings.id'
                    )
                    ->whereNull('replacement.deleted_at');
            });

        if ($status !== null) {
            $query->whereRaw(
                '('.$statusExpression.') = ?',
                [...$bindings, $status]
            );
        }

        $paginator = $query
            ->orderBy('programmings.date')
            ->orderBy('programmings.id')
            ->paginate($perPage, ['*'], 'page', $page);

        return $paginator->through(
            fn (Programming $programming) =>
                $this->serialize($programming, $zone)
        );
    }

    private function serialize(
        Programming $programming,
        Zone $zone
    ): array {
        $snapshot = $programming->snapshot ?? [];
        $shift = $programming->shift;
        $vehicle = $programming->vehicle;

        $fallbackHours = null;

        if ($shift?->start_time && $shift?->end_time) {
            $fallbackHours = substr($shift->start_time, 0, 5)
                .' - '.substr($shift->end_time, 0, 5);
        }

        $status = $programming->effective_status;

        return [
            'id' => (int) $programming->id,
            'zone_id' => (int) $programming->zone_id,
            'zone' => $this->text($snapshot['zone'] ?? null)
                ?? $zone->name,

            'date' => $programming->date->toDateString(),

            'shift' => $this->text($snapshot['shift'] ?? null)
                ?? $shift?->name,

            'hours' => $this->text($snapshot['hours'] ?? null)
                ?? $fallbackHours,

            'vehicle' => $this->text($snapshot['vehicle'] ?? null)
                ?? $vehicle?->name,

            'plate' => $this->text($snapshot['plate'] ?? null)
                ?? $vehicle?->plate,

            'status' => $status,

            'route_started' => $programming->started_at !== null,

            'route_finished' => $status === Programming::STATUS_FINISHED,

            'started_at' => $programming->started_at
                ?->copy()
                ->timezone('America/Lima')
                ->toIso8601String(),

            'finished_at' => $programming->finished_at
                ?->copy()
                ->timezone('America/Lima')
                ->toIso8601String(),
        ];
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== ''
            ? trim($value)
            : null;
    }
}
