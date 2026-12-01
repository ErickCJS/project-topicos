<?php

namespace App\Services\Citizen;

use App\Models\admin\Programming;
use App\Models\admin\Zone;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CitizenProgrammingService
{
    private const STATUS_EXPRESSION = '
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

    private const STATUS_BINDINGS = [
        Programming::STATUS_FINISHED,
        Programming::STATUS_FINISHED,
        Programming::STATUS_STARTED,
        Programming::STATUS_STARTED,
    ];

    private function visibleQuery(Zone $zone): Builder
    {
        return Programming::query()
            ->select('programmings.*')
            ->selectRaw(
                self::STATUS_EXPRESSION.' AS effective_status',
                self::STATUS_BINDINGS
            )
            ->with([
                'shift:id,name,start_time,end_time',
                'vehicle:id,name,plate',
            ])
            ->where('programmings.zone_id', $zone->id)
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
    }

    public function paginate(
        Zone $zone,
        string $from,
        string $to,
        ?string $status,
        int $perPage,
        int $page
    ): LengthAwarePaginator {
        $query = $this->visibleQuery($zone)
            ->whereBetween(
                'programmings.date',
                [$from, $to]
            );

        if ($status !== null) {
            $query->whereRaw(
                '('.self::STATUS_EXPRESSION.') = ?',
                [...self::STATUS_BINDINGS, $status]
            );
        }

        return $query
            ->orderBy('programmings.date')
            ->orderBy('programmings.id')
            ->paginate($perPage, ['*'], 'page', $page)
            ->through(
                fn (Programming $programming) =>
                    $this->serialize($programming, $zone)
            );
    }

    public function detail(
        Zone $zone,
        int $programmingId
    ): ?array {
        $programming = $this->visibleQuery($zone)
            ->whereKey($programmingId)
            ->first();

        if ($programming === null) {
            return null;
        }

        $snapshot = $programming->snapshot ?? [];

        $driver = $this->text($snapshot['driver'] ?? null);

        if ($driver === null && $programming->driver_id !== null) {
            $employee = DB::table('employees')
                ->where('id', $programming->driver_id)
                ->first(['first_name', 'last_name']);

            if ($employee !== null) {
                $driver = $this->employeeName($employee);
            }
        }

        $helpers = $this->snapshotHelpers(
            $snapshot['helpers'] ?? null
        );

        if ($helpers === null) {
            $helpers = $this->relatedHelpers($programming);
        }

        return [
            ...$this->serialize($programming, $zone),
            'driver' => $driver,
            'helpers' => $helpers,
            'perimeter' => $zone->perimeter,
        ];
    }

    private function snapshotHelpers(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $helpers = [];

        foreach ($value as $name) {
            $text = $this->text($name);

            if ($text === null) {
                return null;
            }

            $helpers[] = $text;
        }

        return $helpers;
    }

    private function relatedHelpers(
        Programming $programming
    ): array {
        return DB::table('programming_employees as assigned')
            ->join(
                'employees as employee',
                'employee.id',
                '=',
                'assigned.employee_id'
            )
            ->where(
                'assigned.programming_id',
                $programming->id
            )
            ->when(
                $programming->driver_id !== null,
                fn ($query) => $query->where(
                    'employee.id',
                    '!=',
                    $programming->driver_id
                )
            )
            ->select([
                'employee.id',
                'employee.first_name',
                'employee.last_name',
            ])
            ->distinct()
            ->orderBy('employee.id')
            ->get()
            ->map(fn ($employee) => $this->employeeName($employee))
            ->filter(fn ($name) => $name !== null)
            ->values()
            ->all();
    }

    private function employeeName(object $employee): ?string
    {
        return $this->text(
            trim(
                ($employee->first_name ?? '').' '.
                ($employee->last_name ?? '')
            )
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

    private const TRACKING_POLL_SECONDS = 15;

    private const TRACKING_STALE_SECONDS = 120;

    private const TRACKING_MAX_POINTS = 500;

    public function tracking(
        Zone $zone,
        int $programmingId
    ): ?array {
        $programming = $this->visibleQuery($zone)
            ->whereKey($programmingId)
            ->first();

        if ($programming === null) {
            return null;
        }

        $summary = $this->serialize($programming, $zone);

        $now = \Carbon\CarbonImmutable::now('UTC');

        $finished = $summary['route_finished'];

        $active = !$finished
            && $summary['status'] === Programming::STATUS_STARTED
            && $programming->started_at !== null;

        $state = $finished ? 'finished' : 'pending';

        $route = collect();

        $latestLocation = null;

        $ageSeconds = null;

        $isStale = false;

        $truncated = false;

        if ($active) {
            $state = 'waiting_location';

            $startedUtc = $programming->started_at
                ->copy()
                ->timezone('UTC')
                ->toDateTimeString();

            $locations = DB::table('programming_locations')
                ->where('programming_id', $programming->id)
                ->where('employee_id', $programming->driver_id)
                ->whereBetween('latitude', [-90, 90])
                ->whereBetween('longitude', [-180, 180])
                ->where('recorded_at', '>=', $startedUtc)
                ->where(
                    'recorded_at',
                    '<=',
                    $now->toDateTimeString()
                )
                ->orderByDesc('id')
                ->limit(self::TRACKING_MAX_POINTS + 1)
                ->get([
                    'id',
                    'latitude',
                    'longitude',
                    'accuracy',
                    'recorded_at',
                ]);

            $truncated = $locations->count()
                > self::TRACKING_MAX_POINTS;

            $route = $locations
                ->take(self::TRACKING_MAX_POINTS)
                ->reverse()
                ->values()
                ->map(function ($location) {
                    return [
                        'id' => (int) $location->id,
                        'latitude' => (float) $location->latitude,
                        'longitude' => (float) $location->longitude,
                        'accuracy' => $location->accuracy === null
                            ? null
                            : (float) $location->accuracy,
                        'recorded_at' => \Carbon\CarbonImmutable::parse(
                            $location->recorded_at,
                            'UTC'
                        )->timezone('America/Lima')
                            ->toIso8601String(),
                    ];
                });

            $latestLocation = $route->last();

            if ($latestLocation !== null) {
                $recordedAt = \Carbon\CarbonImmutable::parse(
                    $latestLocation['recorded_at']
                );

                $ageSeconds = max(
                    0,
                    (int) floor($recordedAt->diffInSeconds($now))
                );

                $isStale = $ageSeconds
                    > self::TRACKING_STALE_SECONDS;

                $state = $isStale ? 'stale' : 'live';
            }
        }

        return [
            'programming_id' => (int) $programming->id,
            'zone_id' => (int) $zone->id,
            'zone' => $summary['zone'],
            'date' => $summary['date'],
            'shift' => $summary['shift'],
            'hours' => $summary['hours'],
            'vehicle' => $summary['vehicle'],
            'plate' => $summary['plate'],
            'status' => $summary['status'],
            'route_started' => $summary['route_started'],
            'route_finished' => $finished,
            'started_at' => $summary['started_at'],
            'finished_at' => $summary['finished_at'],
            'tracking_state' => $state,
            'is_active' => $active,
            'has_location' => $latestLocation !== null,
            'is_stale' => $isStale,
            'location_age_seconds' => $ageSeconds,
            'poll_interval_seconds' => self::TRACKING_POLL_SECONDS,
            'stale_after_seconds' => self::TRACKING_STALE_SECONDS,
            'server_time' => $now
                ->timezone('America/Lima')
                ->toIso8601String(),
            'latest_location' => $latestLocation,
            'perimeter' => $zone->perimeter,
            'route' => $route->all(),
            'point_count' => $route->count(),
            'route_truncated' => $truncated,
        ];
    }

    public function ratingTarget(
        Zone $zone,
        int $programmingId
    ): ?array {
        $programming = $this->visibleQuery($zone)
            ->whereKey($programmingId)
            ->lockForUpdate()
            ->first();

        if ($programming === null) {
            return null;
        }

        return $this->serialize($programming, $zone);
    }

    private const HISTORY_ROUTE_PAGE_SIZE = 500;

    private function historyQuery(Zone $zone)
    {
        return $this->visibleQuery($zone)
            ->where(function ($query) {
                $query->whereNotNull('programmings.finished_at')
                    ->orWhere(
                        'programmings.status',
                        Programming::STATUS_FINISHED
                    );
            });
    }

    public function historyList(
        Zone $zone,
        int $citizenId,
        ?string $from,
        ?string $to,
        int $perPage,
        int $page
    ): array {
        $query = $this->historyQuery($zone);

        if ($from !== null && $to !== null) {
            $query->whereBetween('programmings.date', [
                $from,
                $to,
            ]);
        }

        $paginator = $query
            ->reorder('programmings.date', 'desc')
            ->orderByDesc('programmings.id')
            ->paginate($perPage, ['*'], 'page', $page);

        $ratings = \App\Models\CitizenRating::query()
            ->where('citizen_id', $citizenId)
            ->whereIn(
                'programming_id',
                $paginator->getCollection()->pluck('id')
            )
            ->get()
            ->keyBy('programming_id');

        $items = $paginator->getCollection()
            ->map(function ($programming) use ($zone, $ratings) {
                $summary = $this->serialize($programming, $zone);

                $rating = $ratings->get($programming->id);

                return array_merge($summary, [
                    'already_rated' => $rating !== null,
                    'can_rate' => $rating === null,
                    'rating_stars' => $rating === null
                        ? null
                        : (int) $rating->stars,
                ]);
            })
            ->values()
            ->all();

        return [
            'zone' => [
                'id' => (int) $zone->id,
                'name' => $zone->name,
            ],
            'filters' => [
                'from' => $from,
                'to' => $to,
            ],
            'total' => $paginator->total(),
            'data' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more_pages' => $paginator->hasMorePages(),
            ],
        ];
    }

    public function historyDetail(
        Zone $zone,
        int $citizenId,
        int $programmingId,
        int $routePage = 1
    ): ?array {
        $programming = $this->historyQuery($zone)
            ->whereKey($programmingId)
            ->first();

        if ($programming === null) {
            return null;
        }

        $detail = $this->detail($zone, $programmingId);

        if ($detail === null || !$detail['route_finished']) {
            return null;
        }

        $rating = \App\Models\CitizenRating::query()
            ->where('citizen_id', $citizenId)
            ->where('programming_id', $programmingId)
            ->first();

        $route = [];
        $routeTotal = 0;
        $routeLastPage = 1;
        $hasMoreRoutePoints = false;

        $hasRouteBounds =
            $programming->started_at !== null &&
            $programming->finished_at !== null &&
            $programming->finished_at->gte(
                $programming->started_at
            );

        if ($hasRouteBounds) {
            $startedUtc = $programming->started_at
                ->copy()
                ->timezone('UTC')
                ->toDateTimeString();

            $finishedUtc = $programming->finished_at
                ->copy()
                ->timezone('UTC')
                ->toDateTimeString();

            $locations = DB::table('programming_locations')
                ->where('programming_id', $programming->id)
                ->where('employee_id', $programming->driver_id)
                ->whereBetween('latitude', [-90, 90])
                ->whereBetween('longitude', [-180, 180])
                ->whereBetween('recorded_at', [
                    $startedUtc,
                    $finishedUtc,
                ])
                ->orderBy('id')
                ->paginate(
                    self::HISTORY_ROUTE_PAGE_SIZE,
                    [
                        'id',
                        'latitude',
                        'longitude',
                        'accuracy',
                        'recorded_at',
                    ],
                    'route_page',
                    $routePage
                );

            $route = $locations->getCollection()
                ->map(function ($location) {
                    return [
                        'id' => (int) $location->id,
                        'latitude' => (float) $location->latitude,
                        'longitude' => (float) $location->longitude,
                        'accuracy' => $location->accuracy === null
                            ? null
                            : (float) $location->accuracy,
                        'recorded_at' =>
                            \Carbon\CarbonImmutable::parse(
                                $location->recorded_at,
                                'UTC'
                            )
                            ->timezone('America/Lima')
                            ->toIso8601String(),
                    ];
                })
                ->values()
                ->all();

            $routeTotal = $locations->total();
            $routeLastPage = $locations->lastPage();
            $hasMoreRoutePoints = $locations->hasMorePages();
        }

        $ratingData = $rating === null ? null : [
            'id' => (int) $rating->id,
            'stars' => (int) $rating->stars,
            'comment' => $rating->comment,
            'created_at' => $rating->created_at
                ?->timezone('America/Lima')
                ->toIso8601String(),
        ];

        return array_merge($detail, [
            'already_rated' => $rating !== null,
            'can_rate' => $rating === null,
            'rating' => $ratingData,
            'route' => $route,
            'point_count' => count($route),
            'route_total' => $routeTotal,
            'route_pagination' => [
                'current_page' => $routePage,
                'last_page' => $routeLastPage,
                'per_page' => self::HISTORY_ROUTE_PAGE_SIZE,
                'total' => $routeTotal,
                'has_more_pages' => $hasMoreRoutePoints,
            ],
        ]);
    }
}
