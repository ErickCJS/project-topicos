<?php

namespace Database\Seeders;

use App\Models\admin\Contract;
use App\Models\admin\Employee;
use App\Models\admin\Shift;
use App\Models\admin\StaffGroup;
use App\Models\admin\Vehicle;
use App\Models\admin\Zone;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class RsuDriverGroupsSeeder extends Seeder
{
    private const GROUP_COUNT = 20;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Este seeder solo se puede ejecutar en un entorno local o de pruebas.');
        }

        $password = getenv('RSU_DRIVER_TEST_PASSWORD') ?: null;
        if (! is_string($password) || $password === '') {
            throw new RuntimeException('Defina RSU_DRIVER_TEST_PASSWORD solo para esta ejecución del seeder.');
        }

        if (Schema::hasColumn('users', 'employee_id')) {
            throw new RuntimeException('El esquema actual añadió users.employee_id; revise el vínculo antes de usar este seeder.');
        }

        $names = collect(range(1, self::GROUP_COUNT))
            ->map(fn (int $number) => sprintf('RSU-%02d', $number));
        $existing = StaffGroup::query()->whereIn('name', $names)->count();

        if ($existing === self::GROUP_COUNT) {
            $this->command?->info('Los 20 grupos RSU ya existen; no se realizaron cambios.');

            return;
        }

        if ($existing > 0) {
            throw new RuntimeException('Hay grupos RSU parciales. Se detuvo el seeder para evitar una creación incompleta.');
        }

        DB::transaction(function () use ($password): void {
            $driverTypeId = DB::table('employee_types')->where('name', 'Conductor')->value('id');
            $dawnShift = Shift::query()->where('name', 'Madruga')
                ->whereTime('start_time', '=', '02:00:00')->whereTime('end_time', '=', '04:50:00')->first();
            $nightShift = Shift::query()->where('name', 'Noche')
                ->whereTime('start_time', '=', '20:00:00')->whereTime('end_time', '=', '01:45:00')->first();
            $typeId = DB::table('vehicletypes')->where('name', 'Compactadora de Basura')->value('id');
            $brand = DB::table('brands')->where('name', 'Volvo')->first(['id']);
            $modelId = $brand
                ? DB::table('brandmodels')->where('brand_id', $brand->id)->where('name', 'FMX')->value('id')
                : null;
            $colorId = DB::table('color')->where('name', 'Verde')->value('id');

            if (! $driverTypeId || ! $dawnShift || ! $nightShift || ! $typeId || ! $brand || ! $modelId || ! $colorId) {
                throw new RuntimeException('Falta un tipo, turno o catálogo existente requerido; no se creó ningún registro.');
            }

            $zones = Zone::query()
                ->leftJoin('staff_groups', 'staff_groups.zone_id', '=', 'zones.id')
                ->select('zones.id', DB::raw('COUNT(staff_groups.id) as group_count'))
                ->groupBy('zones.id')
                ->orderBy('group_count')
                ->orderBy('zones.id')
                ->get();

            if ($zones->count() < 18) {
                throw new RuntimeException('Se requieren al menos 18 zonas existentes para la distribución solicitada.');
            }

            $zoneCounts = $zones->mapWithKeys(fn ($zone) => [(int) $zone->id => (int) $zone->group_count])->all();
            $zoneIds = $zones->pluck('id')->map(fn ($id) => (int) $id)->all();
            $driverIds = [];
            $vehicleIds = [];
            $created = [];

            foreach (range(1, self::GROUP_COUNT) as $number) {
                // Las primeras 18 asignaciones usan una zona distinta cada una.
                if ($number <= 18) {
                    $zoneId = $zoneIds[$number - 1];
                } else {
                    $zoneId = collect($zoneCounts)->sort()->keys()->first();
                }

                $zoneCounts[$zoneId]++;
                $shift = $number <= 10 ? $dawnShift : $nightShift;
                $name = sprintf('RSU-%02d', $number);
                $dni = $this->uniqueDni();

                $employee = Employee::query()->create([
                    'employee_type_id' => $driverTypeId,
                    'dni' => $dni,
                    'first_name' => 'Conductor',
                    'last_name' => 'Prueba '.$name,
                    'birthdate' => '1990-01-01',
                    'license' => 'Q'.$dni,
                    'phone' => null,
                    'address' => 'Registro ficticio de pruebas RSU.',
                    'email' => $dni.'@gmail.com',
                    'password' => Hash::make($password),
                    'status' => 'Activo',
                    'profile_photo_path' => null,
                ]);

                Contract::query()->create([
                    'employee_id' => $employee->id,
                    'type' => 'Permanente',
                    'start_date' => today()->toDateString(),
                    'end_date' => null,
                    'salary' => 1800,
                    'is_active' => true,
                ]);

                $code = 'RSU-VEH-'.sprintf('%02d', $number);
                $plate = 'RSU'.sprintf('%03d', $number);
                if (Vehicle::query()->where('code', $code)->orWhere('plate', $plate)->exists()) {
                    throw new RuntimeException("El código o la placa del vehículo de {$name} ya existe.");
                }

                $vehicle = Vehicle::query()->create([
                    'code' => $code,
                    'name' => 'Compactadora ficticia '.$name,
                    'plate' => $plate,
                    'year' => now()->year,
                    'load_capacity' => 8000,
                    'occupats_capacity' => 1,
                    'fuel_capacity' => 280,
                    'compact_capacity' => 18,
                    'type_id' => $typeId,
                    'brand_id' => $brand->id,
                    'model_id' => $modelId,
                    'color_id' => $colorId,
                    'description' => 'Vehículo ficticio para pruebas del sistema RSU.',
                ]);

                $group = StaffGroup::query()->create([
                    'name' => $name,
                    'shift_id' => $shift->id,
                    'zone_id' => $zoneId,
                    'vehicle_id' => $vehicle->id,
                    'driver_id' => $employee->id,
                    'state' => true,
                ]);
                $group->days()->createMany(array_map(fn (int $day) => ['day' => $day], range(1, 7)));
                $group->helpers()->sync([]);

                $driverIds[] = $employee->id;
                $vehicleIds[] = $vehicle->id;
                $created[] = $group->id;
            }

            if (count(array_unique($driverIds)) !== self::GROUP_COUNT
                || count(array_unique($vehicleIds)) !== self::GROUP_COUNT
                || count($created) !== self::GROUP_COUNT) {
                throw new RuntimeException('La verificación de unicidad falló; se revirtió la transacción.');
            }

            $this->command?->info('Grupos creados: '.count($created).'; conductores: '.count($driverIds).'; vehículos: '.count($vehicleIds).'.');
        }, 3);
    }

    private function uniqueDni(): string
    {
        for ($attempt = 0; $attempt < 200; $attempt++) {
            $dni = (string) random_int(10_000_000, 99_999_999);
            $email = $dni.'@gmail.com';

            $employeeCollision = Employee::query()->where('dni', $dni)->orWhere('email', $email)->exists();
            $userCollision = DB::table('users')->where('dni', $dni)->orWhere('email', $email)->exists();

            if (! $employeeCollision && ! $userCollision) {
                return $dni;
            }
        }

        throw new RuntimeException('No se pudo reservar un DNI y correo únicos después de varios intentos.');
    }
}
