<section class="w-full">
    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ __('Viajes') }}</flux:heading>
            <flux:subheading>{{ __('Un viaje es un recorrido de un camión en el día, con uno o varios cobros.') }}</flux:subheading>
        </div>

        @can('create', \App\Models\Trip::class)
            <flux:button variant="primary" icon="plus" wire:click="create">
                {{ __('Nuevo viaje') }}
            </flux:button>
        @endcan
    </div>

    <div class="mt-6 max-w-sm">
        <flux:input
            wire:model.live.debounce.300ms="search"
            :placeholder="__('Buscar por placa, conductor, ruta o cliente...')"
            icon="magnifying-glass"
        />
    </div>

    <div class="mt-6">
        <flux:table :paginate="$this->trips">
            <flux:table.columns>
                <flux:table.column>{{ __('Camión') }}</flux:table.column>
                <flux:table.column>{{ __('Conductor') }}</flux:table.column>
                <flux:table.column>{{ __('Ruta principal') }}</flux:table.column>
                <flux:table.column>{{ __('Clientes') }}</flux:table.column>
                <flux:table.column>{{ __('Fecha') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Distancia') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Cobrado (con IVA)') }}</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->trips as $trip)
                    <flux:table.row :key="$trip->id">
                        <flux:table.cell variant="strong">{{ $trip->truck->plate }}</flux:table.cell>
                        <flux:table.cell>{{ $trip->driver->name }}</flux:table.cell>
                        <flux:table.cell>{{ $trip->route->name }}</flux:table.cell>
                        <flux:table.cell class="max-w-64 whitespace-normal">
                            {{ $trip->charges->map(fn ($charge) => $charge->customer?->name)->filter()->unique()->join(', ') ?: __('Sin cliente') }}
                        </flux:table.cell>
                        <flux:table.cell>{{ $trip->actual_end?->format('d/m/Y') ?? '—' }}</flux:table.cell>
                        <flux:table.cell align="end">
                            {{ $trip->distance !== null ? number_format((float) $trip->distance, 1).' km' : '—' }}
                            @if ($trip->distance !== null)
                                <flux:badge size="sm" color="amber">{{ __('est.') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            ₡{{ number_format($trip->charges->isEmpty() ? (float) $trip->price : (float) $trip->charges->sum('amount'), 2) }}
                            @if ($trip->charges->count() > 1)
                                <div class="text-xs text-zinc-500">{{ __(':count cobros', ['count' => $trip->charges->count()]) }}</div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <div class="flex justify-end gap-2">
                                @can('update', $trip)
                                    <flux:button size="sm" variant="ghost" icon="pencil" wire:click="edit({{ $trip->id }})" aria-label="{{ __('Editar') }}" />
                                @endcan
                                @can('delete', $trip)
                                    <flux:button size="sm" variant="ghost" icon="trash" x-on:click="$dispatch('confirm-action', { message: @js(__('¿Eliminar este viaje?')), run: () => $wire.delete({{ $trip->id }}) })" aria-label="{{ __('Eliminar') }}" />
                                @endcan
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="8" class="text-center text-zinc-500">
                            {{ __('No hay viajes registrados todavía.') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>

    <flux:modal name="trip-form" class="w-full md:w-[46rem] md:max-w-[46rem]" @close="resetForm">
        <form wire:submit="save" class="space-y-6">
            <flux:heading size="lg">
                {{ $editingId ? __('Editar viaje') : __('Nuevo viaje') }}
            </flux:heading>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <flux:input wire:model.live="actual_end" :label="__('Fecha de realización')" type="date" class="sm:col-span-2" required />
                <flux:select wire:model.live="truck_id" :label="__('Camión')" required>
                    <flux:select.option value="">{{ __('Seleccione un camión') }}</flux:select.option>
                    @foreach ($this->truckOptions as $id => $plate)
                        <flux:select.option :value="$id">{{ $plate }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="driver_id" :label="__('Conductor')" required>
                    <flux:select.option value="">{{ __('Seleccione un conductor') }}</flux:select.option>
                    @foreach ($this->driverOptions as $id => $name)
                        <flux:select.option :value="$id">{{ $name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model.live="route_id" :label="__('Ruta principal')" required>
                    <flux:select.option value="">{{ __('Seleccione una ruta') }}</flux:select.option>
                    @foreach ($this->routeOptions as $id => $name)
                        <flux:select.option :value="$id">{{ $name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:field>
                    <flux:input wire:model.blur="distance" :label="__('Km del recorrido (con el regreso)')" type="number" step="0.01" required />
                    <flux:text size="sm" class="text-zinc-500">
                        {{ __('Estimados. Corrígelos si el recorrido se desvía bastante de la ruta.') }}
                    </flux:text>
                </flux:field>
            </div>

            <fieldset class="space-y-3">
                <legend class="font-medium text-zinc-900 dark:text-white">{{ __('Cobros') }}</legend>

                @if (count($this->customerOptions) === 0)
                    <flux:callout icon="information-circle" color="amber">
                        {{ __('Primero crea tus clientes en la pantalla Clientes: cada cobro necesita uno.') }}
                    </flux:callout>
                @endif

                @foreach ($charges as $index => $row)
                    <div wire:key="charge-{{ $row['key'] }}" class="grid grid-cols-1 items-start gap-3 rounded-lg border border-zinc-200 p-3 sm:grid-cols-[1.4fr_9rem_1fr_auto] dark:border-white/10">
                        <flux:select wire:model.live="charges.{{ $index }}.customer_id" :label="__('Cliente')">
                            <flux:select.option value="">{{ __('Seleccione un cliente') }}</flux:select.option>
                            @foreach ($this->customerOptions as $id => $name)
                                <flux:select.option :value="$id">{{ $name }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:field>
                            <flux:label>{{ __('Monto con IVA (₡)') }}</flux:label>
                            <flux:input wire:model.live.blur="charges.{{ $index }}.amount" type="number" step="0.01" />
                            <flux:error name="charges.{{ $index }}.amount" />
                            @if ($row['suggested'] && $row['suggested_from'])
                                <flux:text size="sm" class="text-amber-600 dark:text-amber-400">
                                    {{ __('El último (:date). Revísalo.', ['date' => $row['suggested_from']]) }}
                                </flux:text>
                            @endif
                        </flux:field>

                        <flux:input wire:model="charges.{{ $index }}.description" :label="__('Detalle (opcional)')" :placeholder="__('Ej.: cartón, escuelas')" />

                        <flux:button type="button" variant="ghost" icon="x-mark" class="sm:mt-8" wire:click="removeCharge({{ $index }})" :disabled="count($charges) <= 1" aria-label="{{ __('Quitar cobro') }}" />
                    </div>
                @endforeach

                <flux:error name="charges" />

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <flux:button type="button" size="sm" variant="outline" icon="plus" wire:click="addCharge">{{ __('Agregar cobro') }}</flux:button>
                    <div class="text-end">
                        <p class="text-zinc-600 dark:text-zinc-300">
                            {{ __('Total con IVA') }}
                            <span class="ms-2 font-display text-2xl font-semibold tabular-nums text-zinc-900 dark:text-white">₡{{ number_format($this->chargesTotal, 0) }}</span>
                        </p>
                        <p class="text-sm text-zinc-500">
                            {{ __('Ingreso sin IVA: ₡:net · IVA: ₡:vat', ['net' => number_format($this->chargesTotal - $this->chargesVat, 0), 'vat' => number_format($this->chargesVat, 0)]) }}
                        </p>
                    </div>
                </div>
            </fieldset>

            @if ($this->isPossibleDuplicate)
                <flux:callout icon="exclamation-triangle" color="red">
                    {{ __('Ya hay un viaje de esta ruta para este camión en esta fecha. Si es el mismo recorrido, edítalo y agrega ahí el cobro.') }}
                </flux:callout>
            @endif

            @if ($this->sameDayTrips->isNotEmpty())
                <div class="rounded-lg border border-zinc-200 p-3 dark:border-white/10">
                    <flux:text size="sm" class="font-medium">{{ __('Ya anotados para este camión en esta fecha') }}</flux:text>
                    <ul class="mt-1 space-y-0.5">
                        @foreach ($this->sameDayTrips as $recorded)
                            <li wire:key="same-day-{{ $recorded->id }}" class="flex justify-between gap-3 text-sm text-zinc-600 dark:text-zinc-300">
                                <span>{{ $recorded->route->name }} — {{ $recorded->charges->map(fn ($charge) => $charge->customer?->name)->filter()->unique()->join(', ') ?: __('Sin cliente') }}</span>
                                <span class="tabular-nums">₡{{ number_format($recorded->charges->isEmpty() ? (float) $recorded->price : (float) $recorded->charges->sum('amount'), 0) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="flex flex-wrap justify-end gap-3">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancelar') }}</flux:button>
                </flux:modal.close>
                @unless ($editingId)
                    <flux:button type="button" variant="filled" wire:click="saveAndAddAnother">{{ __('Guardar y agregar otro') }}</flux:button>
                @endunless
                <flux:button type="submit" variant="primary">{{ __('Guardar') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
