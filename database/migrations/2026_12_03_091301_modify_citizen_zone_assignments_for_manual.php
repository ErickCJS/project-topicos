<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Motor no compatible.');
        }

        // SQLite pierde el indice parcial al reconstruir la tabla.
        if ($driver === 'sqlite') {
            DB::statement(
                'DROP INDEX IF EXISTS citizen_zone_assignments_active_citizen_unique'
            );
        }

        Schema::table('citizen_zone_assignments', function (Blueprint $table) {
            $table->decimal('latitude', 10, 7)->nullable()->change();
            $table->decimal('longitude', 10, 7)->nullable()->change();
            $table->decimal('accuracy', 10, 2)->nullable()->change();
        });

        Schema::table('citizen_zone_assignments', function (Blueprint $table) {
            $table->string('assignment_method', 10)->default('gps');
        });

        // Restaurar la restriccion de una sola asignacion activa.
        if ($driver === 'sqlite') {
            DB::statement(
                'CREATE UNIQUE INDEX citizen_zone_assignments_active_citizen_unique
                 ON citizen_zone_assignments (citizen_id)
                 WHERE ended_at IS NULL'
            );
        }
    }

    public function down(): void
    {
        $hasManualAssignments = DB::table('citizen_zone_assignments')
            ->where('assignment_method', 'manual')
            ->orWhereNull('latitude')
            ->orWhereNull('longitude')
            ->orWhereNull('accuracy')
            ->exists();

        if ($hasManualAssignments) {
            throw new RuntimeException(
                'No se puede revertir: existen asignaciones manuales.'
            );
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::statement(
                'DROP INDEX IF EXISTS citizen_zone_assignments_active_citizen_unique'
            );
        }

        Schema::table('citizen_zone_assignments', function (Blueprint $table) {
            $table->dropColumn('assignment_method');
        });

        Schema::table('citizen_zone_assignments', function (Blueprint $table) {
            $table->decimal('latitude', 10, 7)->nullable(false)->change();
            $table->decimal('longitude', 10, 7)->nullable(false)->change();
            $table->decimal('accuracy', 10, 2)->nullable(false)->change();
        });

        if ($driver === 'sqlite') {
            DB::statement(
                'CREATE UNIQUE INDEX citizen_zone_assignments_active_citizen_unique
                 ON citizen_zone_assignments (citizen_id)
                 WHERE ended_at IS NULL'
            );
        }
    }
};