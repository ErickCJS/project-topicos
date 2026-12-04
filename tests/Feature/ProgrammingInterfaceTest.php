<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class ProgrammingInterfaceTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Las pruebas de Programaciones requieren SQLite en memoria.');
        }
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('programming.index'))->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_open_the_interface_with_empty_catalogs(): void
    {
        $this->actingAs(User::factory()->make(['id' => 1]));

        $this->get(route('programming.index'))
            ->assertOk()
            ->assertSee('Lista de Programaciones')
            ->assertSee('programmingFormModal')
            ->assertSee('id="bulkShiftFilters"', false)
            ->assertDontSee('bulkShiftMorning')
            ->assertDontSee('bulkShiftAfternoon')
            ->assertDontSee('bulkShiftNight')
            ->assertSee('js/bulk-programming.js')
            ->assertSee('Programación masiva')
            ->assertDontSee('bulkModificationModal')
            ->assertDontSee('bulk-programming-modifications.js')
            ->assertSee('Validar disponibilidad')
            ->assertSee('Feriados del período')
            ->assertSee('programHolidayOptions')
            ->assertSee('data-bulk-context-url="'.route('programming.bulk.context').'"', false)
            ->assertSee('data-bulk-check-url="'.route('programming.bulk.check').'"', false)
            ->assertSee('data-bulk-generate-url="'.route('programming.bulk.generate').'"', false)
            ->assertSee('bulk-programming.js?v='.filemtime(public_path('js/bulk-programming.js')))
            ->assertSee('programming.js?v='.filemtime(public_path('js/programming.js')))
            ->assertSee('js/programming.js')
            ->assertSee('css/programming.css');
    }

    public function test_authenticated_users_can_open_the_welcome_page_without_dashboard_permission(): void
    {
        $this->actingAs(User::factory()->make(['id' => 1, 'is_admin' => false]));

        $this->get(route('admin.home'))
            ->assertOk()
            ->assertSee('Una gestión más eficiente')
            ->assertSee('Módulos disponibles')
            ->assertSee('css/welcome.css')
            ->assertSee('css/dark-mode.css')
            ->assertSee('No tienes módulos asignados')
            ->assertDontSee('dashboardReschedulingModal');
    }

    public function test_welcome_page_only_displays_modules_allowed_for_the_user(): void
    {
        $this->actingAs(User::factory()->regular()->make(['id' => 1]));

        Gate::define('permission', fn (User $user, string $permission) => $permission === 'personal.view');

        $this->get(route('admin.home'))
            ->assertOk()
            ->assertSee('Gestión de personal')
            ->assertSee(route('personal.employees.index'), false)
            ->assertDontSee('Control de vehículos')
            ->assertDontSee(route('vehicles.index'), false)
            ->assertDontSee('Programación')
            ->assertDontSee(route('programming.index'), false)
            ->assertDontSee('No tienes módulos asignados');
    }


    public function test_welcome_page_can_show_one_authorized_submodule_without_other_sibling_access(): void
    {
        $this->actingAs(User::factory()->regular()->make(['id' => 1]));

        Gate::define('permission', fn (User $user, string $permission) => $permission === 'vehiculos-colores.view');

        $this->get(route('admin.home'))
            ->assertOk()
            ->assertSee('Colores')
            ->assertSee(route('vehiclescolor.index'), false)
            ->assertDontSee(route('vehicles.index'), false)
            ->assertDontSee('Marcas')
            ->assertDontSee(route('brands.index'), false);
    }

    public function test_dashboard_exposes_rescheduling_controls_and_related_navigation(): void
    {
        $this->actingAs(User::factory()->make(['id' => 1]));

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('dashboardReschedulingModal')
            ->assertSee('dashboardRescheduleDate')
            ->assertSee('dashboardRescheduleShift')
            ->assertSee('dashboardRescheduleVehicle')
            ->assertSee('dashboardRescheduleDriver')
            ->assertSee('dashboardRescheduleHelpers')
            ->assertSee('dashboardRescheduleReason')
            ->assertSee('dashboardRescheduleValidate')
            ->assertSee('rescheduling/check')
            ->assertSee('rescheduling');
    }
}
