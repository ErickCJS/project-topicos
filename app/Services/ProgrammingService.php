<?php

namespace App\Services;

use App\Models\admin\Employee;
use App\Models\admin\Holiday;
use App\Models\admin\Programming;
use App\Models\admin\StaffGroup;
use App\Models\admin\Shift;
use App\Models\admin\Vehicle;
use App\Models\User;
use Carbon\CarbonPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProgrammingService
{
    /** @var array<int, Collection> Date-indexed route snapshots, scoped to this request. */
    private array $bulkRouteIndexes = [];

    /**
     * Load all reference data needed by a bulk availability inspection once.
     * Individual inspect() calls then operate on these in-memory collections.
     */
    public function prepareBulkInspectionContext(
        array $data,
        Collection $prefetchedRoutes,
        array $references = []
    ): array {
        $groupIds = collect($data['groups'])->pluck('staff_group_id')->map(fn ($id) => (int) $id)->unique()->values();
        $vehicleIds = collect($data['groups'])->pluck('vehicle_id')->map(fn ($id) => (int) $id)->unique()->values();
        $employeeIds = collect($data['groups'])
            ->flatMap(fn ($item) => array_merge([(int) $item['driver_id']], array_map('intval', $item['helpers'] ?? [])))
            ->unique()->values();

        $groups = $references['groups'] ?? StaffGroup::with(['zone', 'shift', 'vehicle', 'days'])
            ->whereIn('id', $groupIds)->get()->keyBy('id');
        $vehicles = $references['vehicles'] ?? Vehicle::whereIn('id', $vehicleIds)->get()->keyBy('id');
        $people = $references['people'] ?? Employee::with(['contracts', 'vacations'])
            ->whereIn('id', $employeeIds)->get()->keyBy('id');

        // Calendar data is shared across every group in this request.
        $holidayRecords = Holiday::where('state', true)
            ->whereDate('date', '>=', $data['start_date'])
            ->whereDate('date', '<=', $data['end_date'])
            ->get();

        $shiftIds = $groups->pluck('shift_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $duplicateRows = Programming::query()
            ->whereIn('staff_group_id', $groupIds)
            ->whereIn('shift_id', $shiftIds)
            ->where('status', '!=', 'Anulado')
            ->whereDate('date', '>=', $data['start_date'])
            ->whereDate('date', '<=', $data['end_date'])
            ->get(['staff_group_id', 'shift_id', 'date']);

        $duplicatesByGroupShift = $duplicateRows
            ->groupBy(fn ($row) => (int) $row->staff_group_id.':'.(int) $row->shift_id)
            ->map(fn ($rows) => $rows->map(fn ($row) => CarbonImmutable::parse($row->date)->toDateString())->all());

        $authorizedByIds = $prefetchedRoutes->map(function (Programming $route): ?int {
            $snapshot = is_array($route->snapshot) ? $route->snapshot : [];
            $id = data_get($snapshot, 'holiday_work.authorized_by');

            return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
        })->filter()->unique()->values();

        $authorNames = $authorizedByIds->isEmpty()
            ? collect()
            : User::whereIn('id', $authorizedByIds)->pluck('name', 'id');

        return compact(
            'groups',
            'vehicles',
            'people',
            'holidayRecords',
            'duplicatesByGroupShift',
            'authorNames'
        );
    }

    public function inspect(
        array $data,
        ?Programming $editing = null,
        ?Collection $prefetchedRoutes = null,
        bool $includeSuggestions = true,
        ?array $bulkContext = null
    ): array {
        $group = $bulkContext
            ? $bulkContext['groups']->get((int) $data['staff_group_id'])
            : StaffGroup::with(['zone', 'shift', 'vehicle', 'days', 'driver', 'helpers'])->find($data['staff_group_id']);
        if (! $group) {
            $group = StaffGroup::with(['zone', 'shift', 'vehicle', 'days', 'driver', 'helpers'])->findOrFail($data['staff_group_id']);
        }
        $shiftId = (int) ($data['shift_id'] ?? $group->shift_id);
        $shift = (int) $group->shift_id === $shiftId && $group->shift
            ? $group->shift
            : Shift::findOrFail($shiftId);
        if (! $group->state) {
            $this->reject('El grupo seleccionado está inactivo.');
        }
        if ($editing && ($editing->started_at !== null || ! in_array($editing->status, [Programming::STATUS_PROGRAMMED, Programming::STATUS_RESCHEDULED], true))) {
            $this->reject('Solo se puede modificar una programación pendiente.');
        }
        if ($editing && $data['start_date'] !== $data['end_date']) {
            $this->reject('La modificación corresponde a un solo recorrido diario.');
        }
        if ($editing && ! in_array(CarbonImmutable::parse($data['start_date'])->dayOfWeekIso, array_map('intval', $data['days']), true)) {
            $this->reject('El día de trabajo seleccionado no corresponde a la nueva fecha. Seleccione el día correspondiente y valide nuevamente.');
        }
        $helpers = array_map('intval', $data['helpers'] ?? []);
        $ids = array_merge([(int) $data['driver_id']], $helpers);
        if (count(array_unique($ids)) !== count($ids)) {
            $this->reject('Una persona no puede ocupar dos plazas del mismo equipo.');
        }
        $vehicleId = (int) ($data['vehicle_id'] ?? $group->vehicle_id);
        $vehicle = $bulkContext
            ? $bulkContext['vehicles']->get($vehicleId)
            : ((int) $group->vehicle_id === $vehicleId && $group->vehicle
                ? $group->vehicle
                : null);
        $vehicle ??= Vehicle::findOrFail($vehicleId);
        if (count($ids) > (int) $vehicle->occupats_capacity) {
            $this->reject('El equipo supera la capacidad de ocupantes del vehículo.');
        }
        $people = $bulkContext
            ? $bulkContext['people']
                ->filter(fn (Employee $person) => in_array((int) $person->getKey(), $ids, true))
                ->keyBy('id')
            : Employee::with(['contracts', 'vacations'])->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($ids as $id) {
            $person = $people->get($id);
            if (! $person || $person->status !== 'Activo') {
                $this->reject('El personal seleccionado debe existir y estar activo.');
            }
            // Same role convention as StaffGroupsController.
            if (($id === (int) $data['driver_id']) !== ((int) $person->employee_type_id === 1)) {
                $this->reject('El conductor y los ayudantes deben tener el cargo correspondiente.');
            }
        }
        ['dates' => $dates, 'omittedHolidays' => $omittedHolidays, 'omittedDuplicates' => $omittedDuplicates,
            'includedHolidays' => $includedHolidays, 'holidayRecords' => $holidayRecords] = $this->calendar($data, $group, $editing, $bulkContext);
        // Editing checks reservations on the destination even before a holiday is enabled.
        $reservationDates = $editing ? [$data['start_date']] : $dates;
        $occupiedByDate = $this->overlappingRoutesForDates($reservationDates, $shift, $editing, [], $prefetchedRoutes);
        $occupied = $occupiedByDate->flatten(1)->unique('id')->values();
        $authorizedById = static function (Programming $route): ?int {
            $snapshot = is_array($route->snapshot) ? $route->snapshot : [];
            $id = data_get($snapshot, 'holiday_work.authorized_by');

            return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
        };
        $authorizedByIds = $occupied->map($authorizedById)->filter()->unique()->values();
        $authorNames = $bulkContext['authorNames'] ?? ($authorizedByIds->isEmpty()
            ? collect()
            : User::whereIn('id', $authorizedByIds)->pluck('name', 'id'));
        $routeContext = function (Programming $route) use ($authorNames, $authorizedById): array {
            $snapshot = is_array($route->snapshot) ? $route->snapshot : [];
            $holidayWork = data_get($snapshot, 'holiday_work');
            $groupName = data_get($snapshot, 'group');
            $shiftName = data_get($snapshot, 'shift');

            if (! is_string($groupName) || trim($groupName) === '') {
                $groupName = $route->staffGroup?->name ?? 'Grupo #'.$route->staff_group_id;
            }
            if (! is_string($shiftName) || trim($shiftName) === '') {
                $shiftName = $route->shift?->name ?? 'Turno #'.$route->shift_id;
            }

            return [
                'id' => $route->id,
                'group' => $groupName,
                'shift' => $shiftName,
                'holiday_authorized' => ! empty($holidayWork),
                'authorized_by' => $authorNames[$authorizedById($route) ?? 0] ?? null,
            ];
        };
        $issues = [];
        if ($editing && $omittedDuplicates) {
            $issues[] = ['person' => $group->name, 'reason' => 'Ya existe un recorrido de este grupo en la fecha seleccionada',
                'dates' => $omittedDuplicates, 'routes' => $occupied->where('staff_group_id', $group->id)->map($routeContext)->values()->all()];
        }
        foreach ($people as $person) {
            foreach (['contract' => 'Sin contrato vigente', 'vacation' => 'Vacaciones aprobadas', 'conflict' => 'Asignación en la misma fecha y turno'] as $kind => $reason) {
                $affected = array_values(array_filter($kind === 'conflict' ? $reservationDates : $dates, function ($date) use ($person, $kind, $occupiedByDate) {
                    return match ($kind) {
                        'contract' => ! $this->hasContract($person, $date),
                        'vacation' => $this->onVacation($person, $date),
                        default => $occupiedByDate->get($date, collect())->contains(fn ($row) => $row->employees->contains('id', $person->id)),
                    };
                }));
                if ($affected) {
                    $issue = ['employee_id' => $person->id, 'person' => $this->name($person), 'reason' => $reason, 'dates' => $affected];
                    if ($kind === 'conflict') {
                        $issue['routes'] = $occupied->filter(fn ($row) => $row->employees->contains('id', $person->id))->map($routeContext)->values()->all();
                    }
                    $issues[] = $issue;
                }
            }
        }
        $vehicleDates = collect($reservationDates)->filter(fn ($date) => $occupiedByDate->get($date, collect())
            ->contains(fn ($row) => (int) $row->vehicle_id === (int) $vehicle->id))->values()->all();
        if ($vehicleDates) {
            $issues[] = ['person' => $vehicle->name, 'reason' => 'Vehículo asignado en la misma fecha y turno', 'dates' => $vehicleDates,
                'routes' => $occupied->where('vehicle_id', $vehicle->id)->map($routeContext)->values()->all()];
        }
        $suggestions = [];
        if ($includeSuggestions && $issues && $dates) {
            $candidates = Employee::with(['contracts', 'vacations'])->where('status', 'Activo')->whereNotIn('id', $ids)->get();
            foreach (collect($issues)->pluck('employee_id')->filter()->unique() as $id) {
                $role = (int) $people[$id]->employee_type_id === 1;
                $suggestions[$id] = $candidates->filter(function ($candidate) use ($role, $dates, $occupiedByDate) {
                    if (((int) $candidate->employee_type_id === 1) !== $role) {
                        return false;
                    }
                    foreach ($dates as $date) {
                        if (! $this->hasContract($candidate, $date) || $this->onVacation($candidate, $date) || $occupiedByDate->get($date, collect())->contains(fn ($row) => $row->employees->contains('id', $candidate->id))) {
                            return false;
                        }
                    }

                    return true;
                })->take(3)->map(fn ($person) => ['id' => $person->id, 'name' => $this->name($person)])->values()->all();
            }
        }

        return compact('group', 'vehicle', 'people', 'dates', 'issues', 'suggestions', 'omittedHolidays', 'omittedDuplicates', 'includedHolidays', 'holidayRecords');
    }

    public function availablePeople(array $data, ?Programming $editing = null): array
    {
        $group = StaffGroup::with(['days', 'shift'])->findOrFail($data['staff_group_id']);
        if (! $group->state) {
            $this->reject('El grupo seleccionado está inactivo.');
        }
        if ($editing && ($editing->started_at !== null || ! in_array($editing->status, [Programming::STATUS_PROGRAMMED, Programming::STATUS_RESCHEDULED], true) || $data['start_date'] !== $data['end_date']
            || ! in_array(CarbonImmutable::parse($data['start_date'])->dayOfWeekIso, array_map('intval', $data['days']), true))) {
            $this->reject('Seleccione una fecha y día válidos para modificar el recorrido pendiente.');
        }
        $shift = Shift::findOrFail((int) ($data['shift_id'] ?? $group->shift_id));
        $dates = $this->calendar($data, $group, $editing)['dates'];
        $occupiedByDate = $this->overlappingRoutesForDates($dates, $shift, $editing);
        $people = Employee::with(['contracts', 'vacations'])->where('status', 'Activo')
            ->orderBy('last_name')->orderBy('first_name')->get()
            ->filter(function ($person) use ($dates, $occupiedByDate) {
                if (! $dates) {
                    return false;
                }
                foreach ($dates as $date) {
                    if (! $this->hasContract($person, $date) || $this->onVacation($person, $date)
                        || $occupiedByDate->get($date, collect())->contains(fn ($row) => $row->employees->contains('id', $person->id))) {
                        return false;
                    }
                }

                return true;
            });
        $option = fn ($person) => ['id' => $person->id, 'name' => $person->dni.' — '.$this->name($person)];
        $vehicles = Vehicle::query()->orderBy('name')->get(['id', 'name', 'code', 'plate', 'occupats_capacity'])
            ->filter(fn (Vehicle $vehicle) => $dates && collect($dates)->every(fn ($date) => ! $occupiedByDate->get($date, collect())
                ->contains(fn (Programming $route) => (int) $route->vehicle_id === (int) $vehicle->id)))
            ->map(fn (Vehicle $vehicle) => [
                'id' => $vehicle->id,
                'name' => $vehicle->name,
                'code' => $vehicle->code,
                'plate' => $vehicle->plate,
                'capacity' => (int) $vehicle->occupats_capacity,
            ])->values()->all();

        return [
            'drivers' => $people->filter(fn ($person) => (int) $person->employee_type_id === 1)->map($option)->values()->all(),
            'helpers' => $people->filter(fn ($person) => (int) $person->employee_type_id !== 1)->map($option)->values()->all(),
            'vehicles' => $vehicles,
            'dates' => $dates,
        ];
    }

    public function overlappingRoutes(CarbonImmutable $date, Shift $shift, ?Programming $editing = null, array $excludedIds = []): Collection
    {
        return $this->overlappingRoutesForDates([$date], $shift, $editing, $excludedIds)
            ->get($date->toDateString(), collect());
    }

    /**
     * Load the existing routes once for a bulk period. The returned collection
     * is reused while checking each selected staff group.
     */
    public function routesForBulkPeriod(
        string $startDate,
        string $endDate,
        array $vehicleIds = [],
        array $employeeIds = []
    ): Collection {
        $vehicleIds = array_values(array_unique(array_map('intval', $vehicleIds)));
        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));

        if (! $vehicleIds && ! $employeeIds) {
            return collect();
        }

        return Programming::query()
            ->with(['shift:id,name,start_time,end_time', 'staffGroup:id,name', 'employees:id'])
            ->where('status', '!=', Programming::STATUS_CANCELLED)
            ->whereDate('date', '>=', CarbonImmutable::parse($startDate)->subDay()->toDateString())
            ->whereDate('date', '<=', CarbonImmutable::parse($endDate)->addDay()->toDateString())
            ->where(function ($query) use ($vehicleIds, $employeeIds) {
                if ($vehicleIds) {
                    $query->whereIn('vehicle_id', $vehicleIds);
                }
                if ($employeeIds) {
                    $method = $vehicleIds ? 'orWhereHas' : 'whereHas';
                    $query->{$method}('employees', fn ($employees) => $employees->whereIn('employees.id', $employeeIds));
                }
            })
            ->get();
    }

    public function overlappingRoutesForDates(
        array $dates,
        Shift $shift,
        ?Programming $editing = null,
        array $excludedIds = [],
        ?Collection $prefetchedRoutes = null
    ): Collection {
        $targetDates = collect($dates)
            ->map(fn ($date) => CarbonImmutable::parse($date))
            ->sortBy(fn (CarbonImmutable $date) => $date->toDateString())
            ->values();
        if ($targetDates->isEmpty()) {
            return collect();
        }

        if ($prefetchedRoutes !== null) {
            $cacheKey = spl_object_id($prefetchedRoutes);
            $routesByDate = $this->bulkRouteIndexes[$cacheKey]
                ??= $prefetchedRoutes->groupBy(fn (Programming $route) => $route->date->toDateString());

            return $targetDates->mapWithKeys(function (CarbonImmutable $targetDate) use ($routesByDate, $shift, $excludedIds, $editing) {
                [$targetStart, $targetEnd] = $this->interval($targetDate, $shift);
                $candidateDates = [
                    $targetDate->subDay()->toDateString(),
                    $targetDate->toDateString(),
                    $targetDate->addDay()->toDateString(),
                ];
                $candidates = collect($candidateDates)
                    ->flatMap(fn (string $date) => $routesByDate->get($date, collect()))
                    ->unique('id')
                    ->reject(fn (Programming $route) => in_array((int) $route->id, $excludedIds, true)
                        || ($editing && (int) $route->id === (int) $editing->id));

                $matches = $candidates->filter(function (Programming $route) use ($targetStart, $targetEnd): bool {
                    if (! $route->shift) {
                        return false;
                    }

                    [$routeStart, $routeEnd] = $this->interval(
                        CarbonImmutable::parse($route->date->toDateString()),
                        $route->shift
                    );

                    return $routeStart < $targetEnd && $targetStart < $routeEnd;
                })->values();

                return [$targetDate->toDateString() => $matches];
            });
        }

        $firstDate = $targetDates->first();
        $lastDate = $targetDates->last();
        $routes = Programming::query()
            ->with(['shift:id,name,start_time,end_time', 'staffGroup:id,name', 'employees:id'])
            ->where('status', '!=', Programming::STATUS_CANCELLED)
            ->whereDate('date', '>=', $firstDate->subDay()->toDateString())
            ->whereDate('date', '<=', $lastDate->addDay()->toDateString())
            ->when($excludedIds, fn ($query) => $query->whereNotIn('id', $excludedIds))
            ->when($editing, fn ($query) => $query->whereKeyNot($editing->id))
            ->get();

        return $targetDates->mapWithKeys(function (CarbonImmutable $targetDate) use ($routes, $shift) {
            [$targetStart, $targetEnd] = $this->interval($targetDate, $shift);
            $matches = $routes->filter(function (Programming $route) use ($targetStart, $targetEnd): bool {
                if (! $route->shift) {
                    return false;
                }
                [$routeStart, $routeEnd] = $this->interval(CarbonImmutable::parse($route->date->toDateString()), $route->shift);

                return $routeStart < $targetEnd && $targetStart < $routeEnd;
            })->values();

            return [$targetDate->toDateString() => $matches];
        });
    }

    public function interval(CarbonImmutable $date, Shift $shift): array
    {
        $start = CarbonImmutable::parse($date->toDateString().' '.$shift->start_time);
        $end = CarbonImmutable::parse($date->toDateString().' '.$shift->end_time);
        if ($end <= $start) {
            $end = $end->addDay();
        }

        return [$start, $end];
    }

    private function calendar(array $data, StaffGroup $group, ?Programming $editing, ?array $bulkContext = null): array
    {
        $holidayRecords = $bulkContext['holidayRecords'] ?? Holiday::where('state', true)->whereDate('date', '>=', $data['start_date'])->whereDate('date', '<=', $data['end_date'])->get();
        $holidays = $holidayRecords->pluck('date')->map(fn ($date) => $date->toDateString())->unique()->values()->all();
        $workHolidays = $data['work_holidays'] ?? [];
        foreach ($workHolidays as $date) {
            if (! in_array($date, $holidays, true) || ! in_array(CarbonImmutable::parse($date)->dayOfWeekIso, array_map('intval', $data['days']), true)) {
                $this->reject('Los feriados seleccionados cambiaron o no corresponden al período y días elegidos. Actualice la selección y valide nuevamente.');
            }
        }
        $duplicateKey = (int) $group->id.':'.(int) ($data['shift_id'] ?? $group->shift_id);
        $duplicates = $bulkContext
            ? ($bulkContext['duplicatesByGroupShift']->get($duplicateKey, []))
            : Programming::where('staff_group_id', $group->id)->where('status', '!=', 'Anulado')
                ->when($editing, fn ($query) => $query->whereKeyNot($editing->id))
                ->whereDate('date', '>=', $data['start_date'])->where('shift_id', (int) ($data['shift_id'] ?? $group->shift_id))
                ->whereDate('date', '<=', $data['end_date'])->pluck('date')
                ->map(fn ($date) => substr((string) $date, 0, 10))->all();
        $dates = [];
        $omittedHolidays = [];
        $omittedDuplicates = [];
        $includedHolidays = [];
        foreach (CarbonPeriod::create($data['start_date'], $data['end_date']) as $day) {
            if (! in_array($day->dayOfWeekIso, array_map('intval', $data['days']), true)) {
                continue;
            }
            $date = $day->toDateString();
            if (in_array($date, $duplicates, true)) {
                $omittedDuplicates[] = $date;
            } elseif (in_array($date, $holidays, true) && ! in_array($date, $workHolidays, true)) {
                $omittedHolidays[] = $date;
            } else {
                $dates[] = $date;
                if (in_array($date, $workHolidays, true)) {
                    $includedHolidays[] = $date;
                }
            }
        }

        return compact('dates', 'omittedHolidays', 'omittedDuplicates', 'includedHolidays', 'holidayRecords');
    }

    private function hasContract(Employee $person, string $date): bool
    {
        return $person->contracts->contains(fn ($contract) => $contract->is_active && ! $contract->cancelled_at
            && $contract->start_date->toDateString() <= $date
            && (! $contract->end_date || $contract->end_date->toDateString() >= $date));
    }

    private function onVacation(Employee $person, string $date): bool
    {
        return $person->vacations->contains(fn ($vacation) => $vacation->status === 'Aprobada' && $vacation->start_date && $vacation->end_date
            && $vacation->start_date->toDateString() <= $date && $vacation->end_date->toDateString() >= $date);
    }

    public function name(Employee $person): string
    {
        return trim($person->first_name.' '.$person->last_name);
    }

    public function groupFingerprint(StaffGroup $group): string
    {
        $group->loadMissing(['zone', 'shift', 'vehicle', 'days', 'driver', 'helpers']);

        return hash('sha256', json_encode($group->toArray(), JSON_THROW_ON_ERROR));
    }

    public function save(array $data, int $userId, ?Programming $editing = null, ?string $groupFingerprint = null, bool $includeSuggestions = true): array
    {
        try {
            return DB::transaction(function () use ($data, $userId, $editing, $groupFingerprint, $includeSuggestions) {
                // Serialize shared resources; unique reservation keys are a second concurrency guard.
                StaffGroup::whereKey($data['staff_group_id'])->lockForUpdate()->firstOrFail();
                if ($editing) {
                    $editing = Programming::whereKey($editing->id)->with('employees')->lockForUpdate()->firstOrFail();
                }
                $group = StaffGroup::findOrFail($data['staff_group_id']);
                Vehicle::whereKey((int) ($data['vehicle_id'] ?? $group->vehicle_id))->lockForUpdate()->firstOrFail();
                Employee::whereIn('id', array_merge([$data['driver_id']], $data['helpers'] ?? []))->orderBy('id')->lockForUpdate()->get();
                $result = $this->inspect($data, $editing, null, $includeSuggestions);
                if ($groupFingerprint && ! hash_equals($groupFingerprint, $this->groupFingerprint($result['group']))) {
                    $this->reject('La configuración del grupo cambió. Seleccione el grupo y valide nuevamente.');
                }
                if ($result['issues']) {
                    $this->reject('La disponibilidad cambió o existen inconsistencias. Valide nuevamente.');
                }
                if (! $result['dates']) {
                    $this->reject('No hay fechas nuevas para generar. Las fechas elegidas ya están programadas o fueron omitidas.');
                }
                $snapshot = [
                    'group' => $result['group']->name, 'zone' => $result['group']->zone->name,
                    'shift' => Shift::findOrFail((int) ($data['shift_id'] ?? $result['group']->shift_id))->name, 'hours' => substr(Shift::findOrFail((int) ($data['shift_id'] ?? $result['group']->shift_id))->start_time, 0, 5).' - '.substr(Shift::findOrFail((int) ($data['shift_id'] ?? $result['group']->shift_id))->end_time, 0, 5),
                    'vehicle' => $result['vehicle']->name, 'plate' => $result['vehicle']->plate,
                    'driver' => $this->name($result['people'][$data['driver_id']]),
                    'helpers' => collect($data['helpers'] ?? [])->map(fn ($id) => $this->name($result['people'][$id]))->values()->all(),
                ];
                $previousHelperIds = $editing?->employees->where('pivot.role', 'helper')->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all() ?? [];
                $nextHelperIds = array_map('intval', $data['helpers'] ?? []);
                sort($nextHelperIds);
                $hasProgrammingChanges = $editing && (
                    (int) $editing->staff_group_id !== (int) $group->id
                    || $editing->date->toDateString() !== $data['start_date']
                    || (int) $editing->shift_id !== (int) ($data['shift_id'] ?? $group->shift_id)
                    || (int) $editing->vehicle_id !== (int) $result['vehicle']->id
                    || (int) $editing->driver_id !== (int) $data['driver_id']
                    || $previousHelperIds !== $nextHelperIds
                );
                foreach ($result['dates'] as $date) {
                    $dailySnapshot = $snapshot;
                    if (in_array($date, $result['includedHolidays'], true)) {
                        $dailySnapshot['holiday_work'] = [
                            'date' => $date,
                            'names' => $result['holidayRecords']->filter(fn ($holiday) => $holiday->date->toDateString() === $date)->pluck('name')->values()->all(),
                            'authorized_by' => $userId, 'authorized_at' => now()->toIso8601String(),
                        ];
                    }
                    $row = $editing ?? new Programming;
                    $before = $editing ? $row->toArray() : null;
                    $row->fill([
                        'staff_group_id' => $group->id, 'zone_id' => $group->zone_id, 'shift_id' => (int) ($data['shift_id'] ?? $group->shift_id),
                        'vehicle_id' => $result['vehicle']->id, 'driver_id' => $data['driver_id'], 'date' => $date,
                        'notes' => $data['notes'] ?? null, 'snapshot' => $dailySnapshot,
                        'group_date_key' => $group->id.':'.$date.':'.(int) ($data['shift_id'] ?? $group->shift_id), 'vehicle_date_key' => $date.':'.(int) ($data['shift_id'] ?? $group->shift_id).':'.$result['vehicle']->id,
                    ]);
                    if ($hasProgrammingChanges) {
                        $row->status = Programming::STATUS_RESCHEDULED;
                    }
                    if (! $row->exists) {
                        $row->created_by = $userId;
                    }
                    $row->save();
                    $row->employees()->detach();
                    $assignments = [];
                    foreach (array_merge([$data['driver_id']], $data['helpers'] ?? []) as $id) {
                        $assignments[$id] = ['date' => $date, 'shift_id' => (int) ($data['shift_id'] ?? $group->shift_id), 'role' => (int) $id === (int) $data['driver_id'] ? 'driver' : 'helper'];
                    }
                    $row->employees()->attach($assignments);
                    $row->changes()->create(['user_id' => $userId, 'action' => $editing ? 'Modificación' : 'Creación', 'before' => $before, 'after' => $row->toArray()]);
                }

                return ['created' => count($result['dates']), 'created_ids' => Programming::where('created_by', $userId)->whereIn('group_date_key', collect($result['dates'])->map(fn ($date) => $group->id.':'.$date.':'.(int) ($data['shift_id'] ?? $group->shift_id)))->pluck('id')->all(), 'omitted_holidays' => $result['omittedHolidays'], 'omitted_duplicates' => $result['omittedDuplicates'], 'included_holidays' => $result['includedHolidays']];
            }, 3);
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                $this->reject('Otro usuario reservó estas fechas o recursos. Valide nuevamente.');
            }
            throw $exception;
        }
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['programming' => $message]);
    }
}
