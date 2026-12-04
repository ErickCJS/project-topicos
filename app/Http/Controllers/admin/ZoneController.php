<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Models\admin\Department;
use App\Models\admin\District;
use App\Models\admin\Province;
use App\Models\admin\Zone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\Facades\DataTables;
use Throwable;

class ZoneController extends Controller
{
    public function index(Request $request)
    {
        if ($request->ajax() || $request->wantsJson()) {
            $query = Zone::query()
                ->select([
                    'zones.id',
                    'zones.name',
                    'zones.district_id',
                    'zones.created_at',
                    'zones.updated_at',
                    DB::raw('CASE WHEN zones.perimeter IS NULL THEN 0 ELSE 1 END AS has_perimeter'),
                ])
                ->with([
                    'district:id,province_id,name',
                    'district.province:id,department_id,name',
                    'district.province.department:id,name',
                ]);

            return DataTables::eloquent($query)
                ->addColumn('department', fn (Zone $zone) => $zone->district?->province?->department?->name ?? 'Sin departamento')
                ->addColumn('province', fn (Zone $zone) => $zone->district?->province?->name ?? 'Sin provincia')
                ->addColumn('district', fn (Zone $zone) => $zone->district?->name ?? 'Sin distrito')
                // Return only a boolean-derived label; the polygon itself stays in the DB.
                ->addColumn('perimeter_status', fn (Zone $zone) => $zone->has_perimeter ? 'Definido' : 'Sin perímetro')
                ->removeColumn('has_perimeter')
                ->editColumn('created_at', fn (Zone $zone) => $zone->created_at?->format('d/m/Y H:i:s'))
                ->editColumn('updated_at', fn (Zone $zone) => $zone->updated_at?->format('d/m/Y H:i:s'))
                ->addColumn('actions', function (Zone $zone) {
                    return '<div class="zone-actions">'
                        .'<button type="button" class="btn btn-outline-primary btn-sm zone-action-btn btnVer" data-url="'.e(route('zones.show', $zone)).'" title="Ver" aria-label="Ver zona"><i class="bi bi-eye" aria-hidden="true"></i></button>'
                        .'<button type="button" class="btn btn-outline-warning btn-sm zone-action-btn btnEditar" data-url="'.e(route('zones.edit', $zone)).'" title="Editar" aria-label="Editar zona"><i class="bi bi-pencil-square" aria-hidden="true"></i></button>'
                        .'<button type="button" class="btn btn-outline-danger btn-sm zone-action-btn btnEliminar" data-url="'.e(route('zones.destroy', $zone)).'" title="Eliminar" aria-label="Eliminar zona"><i class="bi bi-trash" aria-hidden="true"></i></button>'
                        .'</div>';
                })
                ->rawColumns(['actions'])
                ->toJson();
        }

        return view('admin.zones.index');
    }

    public function create()
    {
        return view('admin.zones.create', $this->formData());
    }

    public function store(Request $request)
    {
        Zone::create($this->validatedData($request));

        return response()->json([
            'message' => 'Zona registrada correctamente.',
            'mensaje' => 'Zona registrada correctamente.',
        ], 201);
    }

    public function show(Zone $zone)
    {
        $zone->load('district.province.department');

        return view('admin.zones.show', compact('zone'));
    }

    public function edit(Zone $zone)
    {
        $zone->load('district.province.department');

        return view('admin.zones.edit', $this->formData($zone) + compact('zone'));
    }

    public function update(Request $request, Zone $zone)
    {
        try {
            $data = $this->validatedData($request, $zone);

            $zone->update($data);

            return response()->json([
                'message' => 'Zona actualizada correctamente.',
                'mensaje' => 'Zona actualizada correctamente.',
            ]);
        } catch (Throwable $e) {
            Log::channel('stderr')->error('ERROR AL ACTUALIZAR ZONA', [
                'zone_id' => $zone->id,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            throw $e;
        }
    }

    public function destroy(Zone $zone)
    {
        DB::transaction(fn () => $zone->delete());

        return response()->json([
            'message' => 'Zona eliminada correctamente.',
            'mensaje' => 'Zona eliminada correctamente.',
        ]);
    }

    public function perimeters()
    {
        $zones = Zone::query()
            ->whereNotNull('perimeter')
            ->orderBy('name')
            ->get(['id', 'name', 'district_id', 'perimeter']);

        return response()->json($zones);
    }
    public function provinces(Department $department)
    {
        return response()->json($department->provinces()
            ->orderBy('name')
            ->get(['id', 'code', 'name']));
    }

    public function districts(Province $province)
    {
        return response()->json($province->districts()
            ->orderBy('name')
            ->get(['id', 'code', 'name']));
    }

    private function formData(?Zone $zone = null): array
    {
        $defaultDepartment = Department::query()->where('code', '14')->first();
        $defaultProvince = $defaultDepartment?->provinces()->where('code', '1401')->first();
        $defaultDistrict = $defaultProvince?->districts()->where('code', '140105')->first();

        return [
            'departments' => Department::query()->orderBy('name')->get(['id', 'code', 'name']),
            'defaultDepartment' => $defaultDepartment,
            'defaultProvince' => $defaultProvince,
            'defaultDistrict' => $defaultDistrict,
            'zone' => $zone,
        ];
    }

    private function validatedData(Request $request, ?Zone $zone = null): array
    {
        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'max:120',
                Rule::unique('zones', 'name')
                    ->where(fn ($query) => $query->where('district_id', $request->input('district_id')))
                    ->ignore($zone?->id),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'province_id' => ['required', 'integer', 'exists:provinces,id'],
            'district_id' => ['required', 'integer', 'exists:districts,id'],
            'perimeter' => ['required'],
        ], [
            'name.required' => 'El nombre de la zona es obligatorio.',
            'name.string' => 'El nombre de la zona debe ser texto.',
            'name.max' => 'El nombre de la zona no debe superar los 120 caracteres.',
            'name.unique' => 'Ya existe una zona con ese nombre en el distrito seleccionado.',
            'description.string' => 'La descripción debe ser texto.',
            'description.max' => 'La descripción no debe superar los 2000 caracteres.',
            'department_id.required' => 'Seleccione un departamento.',
            'department_id.exists' => 'El departamento seleccionado no existe.',
            'province_id.required' => 'Seleccione una provincia.',
            'province_id.exists' => 'La provincia seleccionada no existe.',
            'district_id.required' => 'Seleccione un distrito.',
            'district_id.exists' => 'El distrito seleccionado no existe.',
            'perimeter.required' => 'Dibuje el perímetro de la zona.',
        ]);

        $district = District::query()->with('province')->find($data['district_id']);
        if (! $district || (int) $district->province_id !== (int) $data['province_id']) {
            $this->validationError('province_id', 'El distrito no pertenece a la provincia seleccionada.');
        }
        if (! $district->province || (int) $district->province->department_id !== (int) $data['department_id']) {
            $this->validationError('department_id', 'La provincia no pertenece al departamento seleccionado.');
        }

        $data['perimeter'] = $this->validatedPerimeter($data['perimeter']);

        $this->validateZoneOverlap($data['perimeter'], $zone);

        return $data;
    }

    /** @return array{type:string,coordinates:array<int,array<int,array{0:float,1:float}>>} */
    private function validatedPerimeter(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (is_array($value) && ($value['type'] ?? null) === 'Feature') {
            $value = $value['geometry'] ?? null;
        }
        if (! is_array($value) || ($value['type'] ?? null) !== 'Polygon' || ! isset($value['coordinates'])) {
            $this->validationError('perimeter', 'El perímetro debe ser un GeoJSON Polygon válido.');
        }

        $rings = $value['coordinates'];
        if (! is_array($rings) || count($rings) !== 1 || ! is_array($rings[0])) {
            $this->validationError('perimeter', 'El perímetro debe contener un único anillo poligonal.');
        }

        $ring = $rings[0];
        if (count($ring) < 4) {
            $this->validationError('perimeter', 'El polígono debe tener al menos tres vértices distintos.');
        }

        $coordinates = [];
        foreach ($ring as $coordinate) {
            if (! is_array($coordinate) || count($coordinate) < 2 || ! is_numeric($coordinate[0]) || ! is_numeric($coordinate[1])) {
                $this->validationError('perimeter', 'Cada coordenada debe tener el formato [longitud, latitud].');
            }

            $longitude = (float) $coordinate[0];
            $latitude = (float) $coordinate[1];
            if (! is_finite($longitude) || ! is_finite($latitude) || $longitude < -180 || $longitude > 180 || $latitude < -90 || $latitude > 90) {
                $this->validationError('perimeter', 'Las coordenadas deben estar dentro de los rangos geográficos válidos.');
            }
            $coordinates[] = [$longitude, $latitude];
        }

        $first = $coordinates[0];
        $last = $coordinates[count($coordinates) - 1];
        if (abs($first[0] - $last[0]) > 0.000000001 || abs($first[1] - $last[1]) > 0.000000001) {
            $this->validationError('perimeter', 'El anillo del polígono debe estar cerrado.');
        }

        $distinct = [];
        foreach (array_slice($coordinates, 0, -1) as $coordinate) {
            $distinct[$coordinate[0].':'.$coordinate[1]] = true;
        }
        if (count($distinct) < 3) {
            $this->validationError('perimeter', 'El polígono debe tener al menos tres vértices distintos.');
        }

        $area = 0.0;
        foreach ($coordinates as $index => $coordinate) {
            $next = $coordinates[($index + 1) % count($coordinates)];
            $area += ($coordinate[0] * $next[1]) - ($next[0] * $coordinate[1]);
        }
        if (abs($area) < 0.000000000001) {
            $this->validationError('perimeter', 'El polígono debe encerrar un área mayor que cero.');
        }

        return ['type' => 'Polygon', 'coordinates' => [$coordinates]];
    }

    /**
     * TiDB Cloud no ofrece ST_GeomFromGeoJSON en la instancia utilizada por el proyecto.
     * La validación geométrica se realiza en PHP para no depender de funciones espaciales SQL.
     */
    private function validateZoneOverlap(array $perimeter, ?Zone $zone = null): void
    {
        $ring = $perimeter['coordinates'][0] ?? [];

        if ($this->hasSelfIntersection($ring)) {
            $this->validationError(
                'perimeter',
                'El perímetro no es válido porque sus líneas se cruzan entre sí.'
            );
        }

        $zones = Zone::query()
            ->select(['id', 'name', 'perimeter'])
            ->whereNotNull('perimeter')
            ->when($zone !== null, fn ($query) => $query->whereKeyNot($zone->getKey()))
            ->get();

        foreach ($zones as $existingZone) {
            $existingPerimeter = $existingZone->perimeter;

            if (is_string($existingPerimeter)) {
                $existingPerimeter = json_decode($existingPerimeter, true);
            }

            $existingRing = is_array($existingPerimeter)
                ? ($existingPerimeter['coordinates'][0] ?? [])
                : [];

            if (count($existingRing) < 4) {
                continue;
            }

            if ($this->polygonsOverlap($ring, $existingRing)) {
                $this->validationError(
                    'perimeter',
                    'No se puede guardar esta zona porque se superpone con "'
                    . $existingZone->name
                    . '". Modifique el perímetro para evitar la superposición.'
                );
            }
        }
    }

    /**
     * Detecta cruces o contactos entre lados no consecutivos del mismo polígono.
     */
    private function hasSelfIntersection(array $ring): bool
    {
        $segmentCount = count($ring) - 1;

        for ($i = 0; $i < $segmentCount; $i++) {
            for ($j = $i + 1; $j < $segmentCount; $j++) {
                if ($j === $i + 1 || ($i === 0 && $j === $segmentCount - 1)) {
                    continue;
                }

                if ($this->segmentsIntersect($ring[$i], $ring[$i + 1], $ring[$j], $ring[$j + 1])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Devuelve true cuando dos polígonos comparten área interior.
     * El simple contacto de bordes no se considera superposición.
     */
    private function polygonsOverlap(array $a, array $b): bool
    {
        $aSegments = count($a) - 1;
        $bSegments = count($b) - 1;

        for ($i = 0; $i < $aSegments; $i++) {
            for ($j = 0; $j < $bSegments; $j++) {
                if ($this->segmentsProperlyIntersect($a[$i], $a[$i + 1], $b[$j], $b[$j + 1])) {
                    return true;
                }
            }
        }

        foreach (array_slice($a, 0, -1) as $point) {
            if ($this->pointInPolygon($point, $b) === 1) {
                return true;
            }
        }

        foreach (array_slice($b, 0, -1) as $point) {
            if ($this->pointInPolygon($point, $a) === 1) {
                return true;
            }
        }

        // También detecta polígonos idénticos o uno contenido completamente en otro.
        $insideA = $this->findInteriorPoint($a);
        if ($insideA !== null && $this->pointInPolygon($insideA, $b) === 1) {
            return true;
        }

        $insideB = $this->findInteriorPoint($b);
        return $insideB !== null && $this->pointInPolygon($insideB, $a) === 1;
    }

    /**
     * Intersección estricta: ignora el mero contacto entre límites.
     */
    private function segmentsProperlyIntersect(array $a, array $b, array $c, array $d): bool
    {
        $o1 = $this->crossProduct($a, $b, $c);
        $o2 = $this->crossProduct($a, $b, $d);
        $o3 = $this->crossProduct($c, $d, $a);
        $o4 = $this->crossProduct($c, $d, $b);
        $epsilon = 1.0E-12;

        return (($o1 > $epsilon && $o2 < -$epsilon) || ($o1 < -$epsilon && $o2 > $epsilon))
            && (($o3 > $epsilon && $o4 < -$epsilon) || ($o3 < -$epsilon && $o4 > $epsilon));
    }

    private function segmentsIntersect(array $a, array $b, array $c, array $d): bool
    {
        $epsilon = 1.0E-12;
        $o1 = $this->crossProduct($a, $b, $c);
        $o2 = $this->crossProduct($a, $b, $d);
        $o3 = $this->crossProduct($c, $d, $a);
        $o4 = $this->crossProduct($c, $d, $b);

        if ((($o1 > $epsilon && $o2 < -$epsilon) || ($o1 < -$epsilon && $o2 > $epsilon))
            && (($o3 > $epsilon && $o4 < -$epsilon) || ($o3 < -$epsilon && $o4 > $epsilon))) {
            return true;
        }

        return (abs($o1) <= $epsilon && $this->pointOnSegment($c, $a, $b))
            || (abs($o2) <= $epsilon && $this->pointOnSegment($d, $a, $b))
            || (abs($o3) <= $epsilon && $this->pointOnSegment($a, $c, $d))
            || (abs($o4) <= $epsilon && $this->pointOnSegment($b, $c, $d));
    }

    private function crossProduct(array $a, array $b, array $point): float
    {
        return (($b[0] - $a[0]) * ($point[1] - $a[1]))
            - (($b[1] - $a[1]) * ($point[0] - $a[0]));
    }

    private function pointOnSegment(array $point, array $a, array $b): bool
    {
        $epsilon = 1.0E-10;

        return abs($this->crossProduct($a, $b, $point)) <= $epsilon
            && $point[0] >= min($a[0], $b[0]) - $epsilon
            && $point[0] <= max($a[0], $b[0]) + $epsilon
            && $point[1] >= min($a[1], $b[1]) - $epsilon
            && $point[1] <= max($a[1], $b[1]) + $epsilon;
    }

    /**
     * 1 = interior, 0 = borde, -1 = exterior.
     */
    private function pointInPolygon(array $point, array $ring): int
    {
        $inside = false;
        $count = count($ring);

        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            $a = $ring[$j];
            $b = $ring[$i];

            if ($this->pointOnSegment($point, $a, $b)) {
                return 0;
            }

            if (($a[1] > $point[1]) !== ($b[1] > $point[1])) {
                $intersectionX = (($b[0] - $a[0]) * ($point[1] - $a[1]) / ($b[1] - $a[1])) + $a[0];

                if ($point[0] < $intersectionX) {
                    $inside = ! $inside;
                }
            }
        }

        return $inside ? 1 : -1;
    }

    /**
     * Obtiene un punto interior mediante una línea horizontal entre niveles de vértices.
     */
    private function findInteriorPoint(array $ring): ?array
    {
        $ys = array_values(array_unique(array_map(
            static fn (array $point) => (float) $point[1],
            array_slice($ring, 0, -1)
        )));
        sort($ys, SORT_NUMERIC);

        for ($level = 0; $level < count($ys) - 1; $level++) {
            if (($ys[$level + 1] - $ys[$level]) < 1.0E-12) {
                continue;
            }

            $y = ($ys[$level] + $ys[$level + 1]) / 2;
            $intersections = [];

            for ($i = 0, $count = count($ring) - 1; $i < $count; $i++) {
                $a = $ring[$i];
                $b = $ring[$i + 1];

                if (($a[1] > $y) !== ($b[1] > $y)) {
                    $intersections[] = $a[0] + (($y - $a[1]) * ($b[0] - $a[0]) / ($b[1] - $a[1]));
                }
            }

            sort($intersections, SORT_NUMERIC);

            for ($i = 0; $i + 1 < count($intersections); $i += 2) {
                $candidate = [($intersections[$i] + $intersections[$i + 1]) / 2, $y];

                if ($this->pointInPolygon($candidate, $ring) === 1) {
                    return $candidate;
                }
            }
        }

        return null;
    }
    private function validationError(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
