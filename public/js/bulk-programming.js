/* Bulk scheduling modal with dynamic turn filters and stale-request protection. */
document.addEventListener('DOMContentLoaded', () => {
    const modalElement = document.querySelector('#bulkProgrammingModal');
    const openButton = document.querySelector('#bulkProgramming');
    if (!modalElement || !openButton) return;

    const moduleElement = document.querySelector('.programming-module');
    const endpoints = {
        context: moduleElement?.dataset.bulkContextUrl,
        check: moduleElement?.dataset.bulkCheckUrl,
        generate: moduleElement?.dataset.bulkGenerateUrl,
    };
    const modal = bootstrap.Modal.getOrCreateInstance(modalElement);
    const query = (selector) => document.querySelector(selector);
    let csrf = document.querySelector('meta[name="csrf-token"]')?.content
        || document.querySelector('[name="_token"]')?.value;

    function readCsrfToken(html) {
        const parsed = new DOMParser().parseFromString(html, 'text/html');
        return parsed.querySelector('meta[name="csrf-token"]')?.content
            || parsed.querySelector('[name="_token"]')?.value
            || null;
    }

    async function refreshCsrfToken() {
        const response = await fetch(window.location.href, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!response.ok || new URL(response.url).pathname.includes('/login')) {
            throw new Error('La sesión ya no está activa. Inicie sesión nuevamente y vuelva a abrir la programación masiva.');
        }
        const html = await response.text();
        const freshToken = readCsrfToken(html);
        if (!freshToken) {
            throw new Error('No se pudo renovar el token de seguridad. Recargue la página e inicie sesión nuevamente.');
        }
        csrf = freshToken;
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) meta.content = freshToken;
        return freshToken;
    }
    const elements = {
        start: query('#bulkStart'),
        end: query('#bulkEnd'),
        load: query('#bulkLoad'),
        filters: query('#bulkShiftFilters'),
        holidays: query('#bulkHolidays'),
        groups: query('#bulkGroups'),
        hint: query('#bulkConflictHint'),
        report: query('#bulkReport'),
        reportItems: query('#bulkReportItems'),
        validate: query('#bulkValidate'),
        generate: query('#bulkGenerate'),
    };

    let source = null;
    let validationToken = null;
    let reports = [];
    let selectedShiftIds = [];
    let busy = false;
    let busyOperation = null;
    let contextVersion = 0;
    const requests = new Map();

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[character]);
    const isArray = Array.isArray;
    const isPositiveId = (value) => Number.isInteger(Number(value)) && Number(value) > 0;
    const isNullableId = (value) => value === null || value === undefined || isPositiveId(value);
    const isNullableText = (value) => value === null || value === undefined || typeof value === 'string';

    function abortRequests() {
        for (const controller of requests.values()) controller.abort();
        requests.clear();
    }

    function invalidateValidation() {
        validationToken = null;
        reports = [];
        elements.generate.disabled = true;
        elements.report.classList.add('d-none');
        elements.reportItems.replaceChildren();
    }

    function syncButtons() {
        elements.load.disabled = busy;
        elements.start.disabled = busy;
        elements.end.disabled = busy;
        elements.validate.disabled = busy || !source || !source.shifts.length;
        elements.generate.disabled = busy || !validationToken;
        elements.filters.querySelectorAll('input').forEach((input) => { input.disabled = busy; });
        elements.groups.querySelectorAll('input, select, button').forEach((control) => { control.disabled = busy; });
    }

    function setBusy(value, operation = null) {
        busy = value;
        busyOperation = value ? operation : null;
        syncButtons();

        const button = busyOperation === 'context' ? elements.load
            : busyOperation === 'check' ? elements.validate
                : busyOperation === 'generate' ? elements.generate : null;
        if (button) {
            if (!button.dataset.idleHtml) button.dataset.idleHtml = button.innerHTML;
            button.innerHTML = busyOperation === 'check'
                ? '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Comprobando disponibilidad…'
                : busyOperation === 'context'
                    ? '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Consultando grupos…'
                    : '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Registrando programación…';
        } else {
            [elements.load, elements.validate, elements.generate].forEach((item) => {
                if (item.dataset.idleHtml) item.innerHTML = item.dataset.idleHtml;
            });
        }

        if (busyOperation === 'check') {
            elements.hint.textContent = 'Analizando disponibilidad, contratos, vacaciones y cruces de turnos. Esta operación puede tardar unos momentos…';
        } else if (busyOperation === 'generate') {
            elements.hint.textContent = 'Registrando las programaciones validadas. No cierre esta ventana…';
        }
    }

    function operationMessage(error, operation) {
        const label = { context: 'consultar', check: 'validar', generate: 'generar' }[operation] || 'completar';
        if (error?.name === 'AbortError' || error?.stale) return null;
        return error?.message || `No se pudo ${label} la programación. Revise la conexión e inténtelo nuevamente.`;
    }

    function showError(error, operation) {
        const message = operationMessage(error, operation);
        if (!message) return;

        setBusy(false);
        console.error('Error de programación masiva', {
            operation,
            url: error?.url ?? null,
            status: error?.status ?? null,
            contentType: error?.contentType ?? null,
            serverMessage: error?.serverMessage ?? null,
            validationErrors: error?.validationErrors ?? null,
            requestId: error?.requestId ?? null,
            message,
            stack: error?.stack ?? null,
        });
        Swal.fire({
            icon: 'error',
            title: `No se pudo ${operation === 'context' ? 'consultar' : operation === 'check' ? 'validar' : 'generar'}`,
            text: message,
            confirmButtonText: 'Entendido',
        });
    }

    async function call(operation, payload, version = contextVersion) {
        requests.get(operation)?.abort();
        const controller = new AbortController();
        requests.set(operation, controller);
        const url = endpoints[operation];
        const timeoutId = window.setTimeout(() => controller.abort('timeout'), 45000);
        try {
            if (!url) {
                const error = new Error(`Laravel no entregó la URL para ${operation}.`);
                Object.assign(error, { operation, url: null, status: null, contentType: null });
                throw error;
            }

            let response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                cache: 'no-store',
                body: JSON.stringify(payload),
                signal: controller.signal,
            });

            // Una sesión que caduca mientras el modal permanece abierto puede
            // renovar su CSRF una vez sin repetir operaciones de escritura.
            if (response.status === 419 && operation !== 'generate') {
                await refreshCsrfToken();
                if (version !== contextVersion || controller.signal.aborted) return null;
                response = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                    cache: 'no-store',
                    body: JSON.stringify(payload),
                    signal: controller.signal,
                });
            }

            const contentType = response.headers.get('content-type') || '';
            const body = await response.text();
            const isJson = /(?:application\/json|\+json)(?:\s*;|$)/i.test(contentType);
            let data = null;
            if (isJson) {
                try { data = body ? JSON.parse(body) : {}; } catch { data = null; }
            }
            if (version !== contextVersion || controller.signal.aborted) return null;

            const requestId = response.headers.get('X-Request-ID') || data?.request_id || null;
            const validationErrors = data?.errors && typeof data.errors === 'object' ? data.errors : null;
            const validationMessage = validationErrors ? Object.values(validationErrors).flat().find(Boolean) : null;
            const errorDetails = {
                operation, url, status: response.status, contentType,
                serverMessage: data?.message || null,
                validationErrors,
                requestId,
            };

            if (!response.ok) {
                let message = validationMessage || data?.message || `La solicitud fue rechazada (HTTP ${response.status}).`;
                if (response.status === 401) message = 'La sesión terminó. Inicie sesión nuevamente.';
                else if (response.status === 403) message = data?.message || 'No tiene permiso para realizar esta operación.';
                else if (response.status === 419) message = 'La sesión del formulario venció. Recargue la página e inténtelo nuevamente.';
                else if (response.status === 422) message = validationMessage || data?.message || 'Laravel rechazó los datos enviados.';
                else if (response.status >= 500 && !isJson) message = `El servidor devolvió una respuesta no JSON al procesar la solicitud (HTTP ${response.status}).`;
                else if (response.status >= 500) message = data?.message || `Error interno del servidor (HTTP ${response.status}).`;
                if (requestId && response.status >= 500) message += ` Código de seguimiento: ${requestId}.`;
                const error = new Error(message);
                Object.assign(error, errorDetails);
                throw error;
            }

            if (!isJson || !data || typeof data !== 'object' || Array.isArray(data)) {
                const error = new Error(`Se esperaba JSON, pero el servidor respondió con ${contentType || 'un tipo de contenido desconocido'} (HTTP ${response.status}).`);
                Object.assign(error, errorDetails);
                throw error;
            }
            return data;
        } catch (error) {
            if (version !== contextVersion) return null;
            if (controller.signal.reason === 'timeout') {
                const message = operation === 'generate'
                    ? 'La confirmación superó 90 segundos y no se recibió respuesta. Antes de reintentar, consulte la tabla de programaciones para comprobar si el lote llegó a registrarse.'
                    : 'La consulta superó 45 segundos. No se registró ninguna programación. Revise storage/logs/laravel.log para identificar la última etapa registrada.';
                const timedOut = new Error(message);
                Object.assign(timedOut, { operation, url, status: 408 });
                throw timedOut;
            }
            if (error?.name === 'AbortError') return null;
            if (error instanceof TypeError) {
                error.message = 'No se pudo conectar con el servidor. Compruebe la conexión e inténtelo nuevamente.';
            }
            error.operation ??= operation;
            error.url ??= url ?? null;
            error.status ??= null;
            error.contentType ??= null;
            throw error;
        } finally {
            window.clearTimeout(timeoutId);
            if (requests.get(operation) === controller) requests.delete(operation);
        }
    }

    function validateContext(data) {
        if (!data || !isArray(data.shifts) || !isArray(data.groups) || !isArray(data.people)
            || !isArray(data.vehicles) || !isArray(data.holidays)) {
            throw new Error('La respuesta del servidor está incompleta: faltan turnos, grupos, personal, vehículos o feriados.');
        }
        if (data.shifts.some((shift) => !isPositiveId(shift.id) || typeof shift.name !== 'string'
            || typeof shift.start_time !== 'string' || typeof shift.end_time !== 'string'
            || !(shift.state === null || shift.state === undefined || typeof shift.state === 'boolean'))) {
            throw new Error('El servidor devolvió un turno sin identificador, nombre u horario válido.');
        }
        if (data.groups.some((group) => !isPositiveId(group.id) || !isArray(group.days)
            || typeof group.name !== 'string' || !isArray(group.helpers) || !isArray(group.configuration_issues)
            || !group.days.every((day) => Number.isInteger(Number(day)) && Number(day) >= 1 && Number(day) <= 7)
            || !group.helpers.every((id) => isPositiveId(id))
            || !group.configuration_issues.every((issue) => typeof issue === 'string')
            || !isNullableText(group.zone) || !isNullableText(group.shift)
            || !isNullableId(group.shift_id) || !isNullableId(group.vehicle_id) || !isNullableId(group.driver_id)
            || !isNullableText(group.shift_start_time) || !isNullableText(group.shift_end_time)
            || !(group.capacity === null || group.capacity === undefined
                || (Number.isInteger(Number(group.capacity)) && Number(group.capacity) > 0)))) {
            throw new Error('El servidor devolvió un grupo con datos incompletos. Consulte el grupo antes de continuar.');
        }
        if (data.people.some((person) => !isPositiveId(person.id) || typeof person.name !== 'string'
            || typeof person.is_driver !== 'boolean')
            || data.vehicles.some((vehicle) => !isPositiveId(vehicle.id)
                || !Number.isInteger(Number(vehicle.occupats_capacity)) || Number(vehicle.occupats_capacity) < 1)
            || data.holidays.some((holiday) => typeof holiday.date !== 'string' || typeof holiday.name !== 'string')) {
            throw new Error('El servidor devolvió personal, vehículos o feriados con datos incompletos. Actualice la página e inténtelo nuevamente.');
        }
        return {
            ...data,
            shifts: data.shifts,
            groups: data.groups.map((group) => ({ ...group, helpers: [...group.helpers] })),
            people: data.people,
            vehicles: data.vehicles,
            holidays: data.holidays,
            excluded: [],
        };
    }

    function rebuildShiftFilters() {
        if (!source) return;
        if (!source.shifts.length) {
            elements.filters.innerHTML = '<span class="small text-muted" role="status">No hay turnos disponibles para seleccionar.</span>';
            selectedShiftIds = [];
            return;
        }
        elements.filters.innerHTML = source.shifts.map((shift) => {
            const id = `bulk-shift-${Number(shift.id)}`;
            const status = shift.state === null ? '' : ` · ${shift.state ? 'Activo' : 'Inactivo'}`;
            return `<div class="form-check">
                <input class="form-check-input" type="checkbox" value="${Number(shift.id)}" id="${id}" checked>
                <label class="form-check-label" for="${id}">${escapeHtml(shift.name)} · ${escapeHtml(shift.start_time.slice(0, 5))}–${escapeHtml(shift.end_time.slice(0, 5))}${status}</label>
            </div>`;
        }).join('');
        selectedShiftIds = source.shifts.map((shift) => Number(shift.id));
    }

    function choices(rows, selected, type) {
        if (!isArray(rows)) return '';
        return rows.filter((item) => type === 'vehicle' || (type === 'driver' ? item.is_driver : !item.is_driver))
            .map((item) => `<option value="${Number(item.id)}" ${Number(item.id) === Number(selected) ? 'selected' : ''}>${escapeHtml(type === 'vehicle'
                ? `${item.code || ''} · ${item.name || ''} · ${item.plate || ''}`
                : `${item.dni || ''} — ${item.name || ''}`)}</option>`).join('');
    }

    function stateFor(group) {
        return reports.find((report) => Number(report.group_id) === Number(group.id)) || { errors: [], warnings: [] };
    }

    function pendingIssues(group) {
        const issues = [...(group.configuration_issues || []).map((reason) => ({ reason, dates: [] }))];
        if (!source || !isArray(source.people) || !isArray(source.vehicles)) {
            return [...issues, { reason: 'No se cargó el contexto de personal y vehículos.', dates: [] }];
        }
        const vehicle = source.vehicles.find((item) => Number(item.id) === Number(group.vehicle_id));
        if (!vehicle) issues.push({ reason: 'Falta asignar un vehículo válido.', dates: [] });
        const capacity = Number(vehicle?.occupats_capacity ?? group.capacity);
        if (!Number.isFinite(capacity) || capacity < 1) issues.push({ reason: 'El vehículo no tiene una capacidad válida.', dates: [] });
        const driver = source.people.find((person) => Number(person.id) === Number(group.driver_id));
        if (!driver || !driver.is_driver) issues.push({ reason: 'Falta asignar un conductor disponible con el cargo correspondiente.', dates: [] });
        const helpers = (group.helpers || []).filter((id) => id !== null && id !== '').map(Number);
        if (Number.isFinite(capacity) && helpers.length + 1 > capacity) {
            issues.push({ reason: `El conductor y los ${helpers.length} ayudante(s) superan la capacidad máxima de ${capacity} ocupante(s).`, dates: [] });
        }
        helpers.forEach((id) => {
            const person = source.people.find((item) => Number(item.id) === id);
            if (!person || person.is_driver) issues.push({ reason: `El ayudante ${person?.name || id} no está disponible o no tiene el cargo correspondiente.`, dates: [] });
        });
        const peopleIds = [Number(group.driver_id), ...helpers];
        const duplicate = peopleIds.find((id, index) => peopleIds.indexOf(id) !== index);
        if (duplicate) {
            issues.push({ reason: `La persona ${source.people.find((person) => Number(person.id) === duplicate)?.name || duplicate} está repetida dentro del grupo.`, dates: [] });
        }
        return issues;
    }

    function matches(group) {
        return group.shift_id !== null && selectedShiftIds.includes(Number(group.shift_id));
    }

    function render() {
        if (!source) return;
        const visibleGroups = source.groups.filter((group) => matches(group)
            || (group.configuration_issues || []).length > 0);
        const errors = reports.reduce((total, report) => total + (report.errors || []).length, 0);
        const warnings = reports.reduce((total, report) => total + (report.warnings || []).length, 0);
        elements.hint.textContent = reports.length
            ? `${errors} conflicto(s) bloqueante(s) y ${warnings} advertencia(s). Cada grupo afectado explica qué debe corregir.`
            : `${source.groups.filter(matches).length} grupo(s) para los turnos seleccionados. Puede ajustar asignaciones antes de validar.`;

        elements.holidays.innerHTML = source.holidays.length
            ? source.holidays.map((holiday) => `<div class="form-check">
                <input class="form-check-input bulk-holiday" type="checkbox" value="${escapeHtml(holiday.date)}" id="holiday-${escapeHtml(holiday.date)}" ${source.excluded.includes(holiday.date) ? 'checked' : ''}>
                <label class="form-check-label" for="holiday-${escapeHtml(holiday.date)}">${escapeHtml(holiday.date)} · ${escapeHtml(holiday.name)} <small class="text-muted">(no programar)</small></label>
            </div>`).join('')
            : '<span class="text-muted small">No hay feriados registrados en este rango.</span>';

        if (!selectedShiftIds.length) {
            const incompleteGroups = source.groups.filter((group) => group.configuration_issues.length);
            const details = incompleteGroups.map((group) => `<li><strong>${escapeHtml(group.name)}</strong>: ${escapeHtml(group.configuration_issues.join(' '))}</li>`).join('');
            elements.groups.innerHTML = `<div class="col-12 text-muted small" role="status">${source.shifts.length ? 'Seleccione al menos un turno para ver sus grupos.' : 'No hay turnos disponibles para programar.'}${details ? `<ul class="mt-2">${details}</ul>` : ''}</div>`;
            syncButtons();
            return;
        }

        elements.groups.innerHTML = visibleGroups.map((group) => {
            const serverReport = stateFor(group);
            const currentIssues = pendingIssues(group);
            const groupErrors = [...currentIssues, ...(serverReport.errors || [])];
            const helperIds = (group.helpers || []).map((id) => id === null ? null : Number(id));
            const maxHelperSlots = Math.max(0, Number(group.capacity || 0) - 1);
            const slotCount = Math.max(maxHelperSlots, helperIds.length);
            const selectedHelpers = helperIds.filter((id) => id !== null);
            const routeInfo = (issue) => (issue.routes || []).map((route) => `<br><small><strong>Se cruza con:</strong> ${escapeHtml(route.group)} · ${escapeHtml(route.shift)}</small>`).join('');
            const errorItems = groupErrors.map((issue) => `<li>${escapeHtml(issue.reason)}${issue.person ? ` — ${escapeHtml(issue.person)}` : ''}${issue.dates?.length ? `<br><small>Fechas: ${escapeHtml(issue.dates.join(', '))}</small>` : ''}${routeInfo(issue)}</li>`).join('');
            const warningItems = (serverReport.warnings || []).map((issue) => `<li>${escapeHtml(issue.reason)}<br><small>Fechas: ${escapeHtml((issue.dates || []).join(', '))}</small></li>`).join('');
            const helperOptions = (slot) => choices(source.people.filter((person) => !person.is_driver
                && (!selectedHelpers.includes(Number(person.id)) || Number(person.id) === Number(helperIds[slot]))), helperIds[slot], 'helper');
            const clearButton = (type, value, slot = null) => value
                ? `<button type="button" class="btn btn-link btn-sm text-secondary px-2 bulk-clear" data-clear="${type}" ${slot !== null ? `data-slot="${slot}"` : ''} title="Quitar asignación" aria-label="Quitar asignación"><i class="bi bi-x-lg"></i></button>`
                : '';
            const cardClass = groupErrors.length ? 'is-invalid' : reports.length ? 'is-ready' : 'is-pending';

            return `<div class="col-lg-4 col-md-6"><article class="bulk-group-card ${cardClass}" data-group="${Number(group.id)}">
                <div class="bulk-group-head"><strong class="small">${escapeHtml(group.name)}</strong><span class="badge ${groupErrors.length ? 'text-bg-danger' : reports.length ? 'text-bg-success' : 'text-bg-primary'}">${groupErrors.length ? 'Requiere corrección' : reports.length ? 'Disponible' : 'Pendiente de validar'} · ${escapeHtml(group.shift || 'Turno sin asignar')}</span></div>
                <div class="bulk-group-body"><div class="bulk-meta"><div><strong>Zona:</strong> ${escapeHtml(group.zone || 'Sin zona')}</div><div><strong>Días:</strong> ${escapeHtml((group.days || []).join(', ') || 'Sin días')}</div></div>
                ${errorItems ? `<div class="bulk-error mt-2"><strong><i class="bi bi-exclamation-triangle me-1"></i>Corrija esto:</strong><ul class="mb-0 ps-3">${errorItems}</ul></div>` : ''}
                ${warningItems ? `<div class="bulk-warning mt-2"><strong>Revisar:</strong><ul class="mb-0 ps-3">${warningItems}</ul></div>` : ''}
                <label class="form-label mt-2">Vehículo</label><div class="input-group input-group-sm"><select class="form-select bulk-vehicle"><option value="">Sin asignar</option>${choices(source.vehicles, group.vehicle_id, 'vehicle')}</select>${clearButton('vehicle', group.vehicle_id)}</div>
                <label class="form-label mt-2">Conductor</label><div class="input-group input-group-sm"><select class="form-select bulk-driver"><option value="">Sin asignar</option>${choices(source.people, group.driver_id, 'driver')}</select>${clearButton('driver', group.driver_id)}</div>
                <label class="form-label mt-2">Ayudantes (opcionales; máximo ${Math.max(0, maxHelperSlots)})</label>
                ${Array.from({ length: slotCount }, (_, slot) => `<div class="input-group input-group-sm mb-1"><select class="form-select bulk-helper" data-slot="${slot}"><option value="">Sin asignar</option>${helperOptions(slot)}</select>${clearButton('helper', helperIds[slot], slot)}</div>`).join('')}
                </div></article></div>`;
        }).join('') || '<div class="col-12 text-muted small" role="status">No hay grupos para los turnos seleccionados.</div>';
        syncButtons();
    }

    function buildData() {
        if (!source) throw new Error('Consulte los grupos antes de continuar.');
        if (!selectedShiftIds.length) throw new Error('Seleccione al menos un turno para programar.');
        const selectedGroups = source.groups.filter(matches);
        if (!selectedGroups.length) throw new Error('No hay grupos para los turnos seleccionados.');

        for (const group of selectedGroups) {
            if (!Number.isInteger(Number(group.shift_id)) || !selectedShiftIds.includes(Number(group.shift_id))) {
                throw new Error(`Grupo “${group.name}”: su turno no pertenece a los turnos seleccionados. Vuelva a consultar los grupos.`);
            }
            const issues = pendingIssues(group);
            if (issues.length) throw new Error(`Grupo “${group.name}”: ${issues[0].reason}`);
        }

        return {
            start_date: elements.start.value,
            end_date: elements.end.value,
            selected_shift_ids: [...selectedShiftIds].sort((a, b) => a - b),
            excluded_holidays: source.excluded,
            groups: selectedGroups.map((group) => ({
                staff_group_id: Number(group.id),
                vehicle_id: Number(group.vehicle_id),
                driver_id: Number(group.driver_id),
                helpers: (group.helpers || []).filter((id) => id !== null && id !== '').map(Number),
            })),
        };
    }

    function renderResult() {
        if (!source || !isArray(reports)) return;
        elements.report.classList.remove('d-none');
        elements.reportItems.innerHTML = reports.map((report) => {
            const group = source.groups.find((item) => Number(item.id) === Number(report.group_id));
            const renderList = (items, kind, title) => items?.length
                ? `<div class="${kind} mb-2"><strong>${title}</strong><ul class="mb-0 ps-3">${items.map((issue) => `<li>${escapeHtml(issue.reason)}${issue.person ? ` — ${escapeHtml(issue.person)}` : ''}: ${escapeHtml((issue.dates || []).join(', '))}${(issue.routes || []).map((route) => `<br><small>Se cruza con: ${escapeHtml(route.group)} · ${escapeHtml(route.shift)}</small>`).join('')}</li>`).join('')}</ul></div>`
                : '';
            return `<div class="bulk-report-card"><div class="bulk-report-head"><strong>${escapeHtml(group?.name || 'Grupo')}</strong> · ${escapeHtml(group?.zone || '')} · ${escapeHtml(group?.shift || '')}</div><div class="bulk-report-body">${renderList(report.errors, 'bulk-error', 'Corregir antes de generar')}${renderList(report.warnings, 'bulk-warning', 'Advertencias')}${!report.errors?.length ? '<div class="bulk-success">No se encontraron conflictos bloqueantes.</div>' : ''}</div></div>`;
        }).join('');
    }

    async function loadContext() {
        if (busy) return;
        if (!elements.start.value || !elements.end.value) {
            showError(new Error('Seleccione la fecha de inicio y la fecha de fin.'), 'context');
            return;
        }
        abortRequests();
        contextVersion += 1;
        const version = contextVersion;
        source = null;
        selectedShiftIds = [];
        invalidateValidation();
        setBusy(true, 'context');
        elements.groups.replaceChildren();
        elements.filters.innerHTML = '';
        elements.holidays.textContent = 'Consultando datos…';
        try {
            const response = await call('context', { start_date: elements.start.value, end_date: elements.end.value }, version);
            if (!response || version !== contextVersion) return;
            source = validateContext(response);
            rebuildShiftFilters();
            elements.validate.disabled = !source.shifts.length;
            render();
            if (!source.shifts.length) elements.hint.textContent = 'No hay turnos disponibles. No se puede validar ni generar la programación.';
        } catch (error) {
            showError(error, 'context');
        } finally {
            if (version === contextVersion) setBusy(false);
        }
    }

    openButton.addEventListener('click', () => modal.show());
    elements.load.addEventListener('click', loadContext);

    elements.filters.addEventListener('change', () => {
        if (!source || busy) return;
        selectedShiftIds = [...elements.filters.querySelectorAll('input:checked')].map((input) => Number(input.value));
        invalidateValidation();
        render();
    });

    elements.groups.addEventListener('change', (event) => {
        if (!source || busy) return;
        const card = event.target.closest('[data-group]');
        if (!card) return;
        const group = source.groups.find((item) => Number(item.id) === Number(card.dataset.group));
        if (!group) return;
        if (event.target.classList.contains('bulk-vehicle')) {
            group.vehicle_id = Number(event.target.value) || null;
            const vehicle = source.vehicles.find((item) => Number(item.id) === Number(group.vehicle_id));
            group.capacity = vehicle ? Number(vehicle.occupats_capacity) : null;
        } else if (event.target.classList.contains('bulk-driver')) {
            group.driver_id = Number(event.target.value) || null;
        } else if (event.target.classList.contains('bulk-helper')) {
            group.helpers[Number(event.target.dataset.slot)] = Number(event.target.value) || null;
        } else {
            return;
        }
        invalidateValidation();
        render();
    });

    elements.groups.addEventListener('click', (event) => {
        if (!source || busy) return;
        const button = event.target.closest('.bulk-clear');
        if (!button) return;
        const card = button.closest('[data-group]');
        const group = source.groups.find((item) => Number(item.id) === Number(card?.dataset.group));
        if (!group) return;
        if (button.dataset.clear === 'vehicle') group.vehicle_id = null;
        if (button.dataset.clear === 'driver') group.driver_id = null;
        if (button.dataset.clear === 'helper') group.helpers[Number(button.dataset.slot)] = null;
        invalidateValidation();
        render();
    });

    elements.holidays.addEventListener('change', (event) => {
        if (!source || busy || !event.target.classList.contains('bulk-holiday')) return;
        source.excluded = [...elements.holidays.querySelectorAll('.bulk-holiday:checked')].map((input) => input.value);
        invalidateValidation();
    });

    elements.validate.addEventListener('click', async () => {
        if (busy) return;
        let payload;
        try { payload = buildData(); } catch (error) { showError(error, 'check'); return; }
        const version = contextVersion;
        setBusy(true, 'check');
        invalidateValidation();
        try {
            const response = await call('check', payload, version);
            if (!response || version !== contextVersion) return;
            if (!isArray(response.reports)) throw new Error('El servidor devolvió un resultado de validación incompleto.');
            reports = response.reports;
            validationToken = response.valid && response.validation_token ? response.validation_token : null;
            render();
            renderResult();
            syncButtons();
            Swal.fire({
                icon: response.valid ? 'success' : 'warning',
                title: response.valid ? 'Disponibilidad validada' : response.message ? 'No hay fechas para generar' : 'Hay conflictos por corregir',
                text: response.valid ? 'Ya puede generar la programación.' : response.message || 'Corrija los mensajes dentro de las tarjetas y vuelva a validar.',
            });
        } catch (error) {
            showError(error, 'check');
        } finally {
            if (version === contextVersion) setBusy(false);
        }
    });

    elements.generate.addEventListener('click', async () => {
        if (busy || !validationToken) return;
        let payload;
        try { payload = buildData(); } catch (error) { showError(error, 'generate'); return; }
        const version = contextVersion;
        setBusy(true, 'generate');
        try {
            const response = await call('generate', { ...payload, validation_token: validationToken }, version);
            if (!response || version !== contextVersion) return;
            if (!isArray(response.ids) || response.ids.length === 0 || Number(response.created_count) === 0) {
                throw new Error('El servidor no creó programaciones. No se puede confirmar un resultado vacío. Vuelva a validar.');
            }
            validationToken = null;
            query('#filterStart').value = payload.start_date;
            query('#filterEnd').value = payload.end_date;
            query('#filterZone').value = '';
            query('#filterShift').value = '';
            const table = window.jQuery?.('#programmingTable')?.DataTable?.();
            table?.search('');
            table?.ajax?.reload(null, false);
            Swal.fire({
                icon: 'success',
                title: 'Programación masiva creada correctamente',
                text: `Se crearon ${response.created_count} programación(es) para el rango seleccionado.`,
            });
            modal.hide();
        } catch (error) {
            showError(error, 'generate');
        } finally {
            if (version === contextVersion) setBusy(false);
        }
    });

    modalElement.addEventListener('hidden.bs.modal', () => {
        abortRequests();
        contextVersion += 1;
        source = null;
        selectedShiftIds = [];
        invalidateValidation();
        busy = false;
        elements.start.value = '';
        elements.end.value = '';
        elements.holidays.textContent = 'Seleccione un rango de fechas.';
        elements.groups.replaceChildren();
        elements.filters.innerHTML = '';
        elements.report.classList.add('d-none');
        elements.reportItems.replaceChildren();
        elements.validate.disabled = true;
        elements.generate.disabled = true;
        elements.load.disabled = false;
        elements.start.disabled = false;
        elements.end.disabled = false;
        elements.hint.textContent = 'Cada tarjeta indicará directamente los conflictos que debe corregir.';
    });
});
