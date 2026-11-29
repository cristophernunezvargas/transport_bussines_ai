<section class="w-full">
    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ __('Viajes') }}</flux:heading>
            <flux:subheading>{{ __('Viajes por camión, conductor y ruta.') }}</flux:subheading>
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
            :placeholder="__('Buscar por placa, conductor o ruta...')"
            icon="magnifying-glass"
        />
    </div>

    <div class="mt-6">
        <flux:table :paginate="$this->trips">
            <flux:table.columns>
                <flux:table.column>{{ __('Camión') }}</flux:table.column>
                <flux:table.column>{{ __('Conductor') }}</flux:table.column>
                <flux:table.column>{{ __('Ruta') }}</flux:table.column>
                <flux:table.column>{{ __('Fecha') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Distancia') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Precio') }}</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->trips as $trip)
                    <flux:table.row :key="$trip->id">
                        <flux:table.cell variant="strong">{{ $trip->truck->plate }}</flux:table.cell>
                        <flux:table.cell>{{ $trip->driver->name }}</flux:table.cell>
                        <flux:table.cell>{{ $trip->route->name }}</flux:table.cell>
                        <flux:table.cell>{{ $trip->actual_end?->format('d/m/Y') ?? '—' }}</flux:table.cell>
                        <flux:table.cell align="end">
                            {{ $trip->distance !== null ? number_format((float) $trip->distance, 1).' km' : '—' }}
                            @if ($trip->distance_estimated)
                                <flux:badge size="sm" color="amber">{{ __('est.') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">₡{{ number_format((float) $trip->price, 2) }}</flux:table.cell>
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
                        <flux:table.cell colspan="7" class="text-center text-zinc-500">
                            {{ __('No hay viajes registrados todavía.') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>

    <flux:modal name="trip-form" class="md:w-[40rem]" @close="resetForm">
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

                <flux:select wire:model.live="route_id" :label="__('Ruta')" required>
                    <flux:select.option value="">{{ __('Seleccione una ruta') }}</flux:select.option>
                    @foreach ($this->routeOptions as $id => $name)
                        <flux:select.option :value="$id">{{ $name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model.live="rate_agreement_id" :label="__('Acuerdo de tarifa (opcional)')">
                    <flux:select.option value="">{{ __('Sin acuerdo — precio manual') }}</flux:select.option>
                    @foreach ($this->rateAgreementOptions as $id => $label)
                        <flux:select.option :value="$id">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:field>
                    <flux:input wire:model.blur="distance" :label="__('Distancia (km)')" type="number" step="0.01" required />
                    @if ($distance_estimated)
                        <flux:text size="sm" class="text-amber-600 dark:text-amber-400">
                            {{ __('Estimada desde la ruta. Edítala si conoces la distancia real.') }}
                        </flux:text>
                    @endif
                </flux:field>

                <flux:field>
                    <flux:input wire:model.live.blur="price" :label="__('Precio (₡)')" type="number" step="0.01" required />
                    @if ($price_suggested && $price_suggested_from)
                        <flux:text size="sm" class="text-amber-600 dark:text-amber-400">
                            {{ __('Último precio de esta ruta (:date). Revísalo.', ['date' => $price_suggested_from]) }}
                        </flux:text>
                    @endif
                    @if ($price !== null && (float) $price === 0.0)
                        <flux:text size="sm" class="font-medium text-brick">
                            {{ __('El precio es ₡0: este viaje no sumará ingresos.') }}
                        </flux:text>
                    @endif
                </flux:field>
            </div>

            @if ($this->isPossibleDuplicate)
                <flux:callout icon="exclamation-triangle" color="red">
                    {{ __('Ya hay un viaje de esta ruta para este camión en esta fecha. Guárdalo solo si de verdad se hizo dos veces.') }}
                </flux:callout>
            @endif

            @if ($this->sameDayTrips->isNotEmpty())
                <div class="rounded-lg border border-zinc-200 p-3 dark:border-white/10">
                    <flux:text size="sm" class="font-medium">{{ __('Ya anotados para este camión en esta fecha') }}</flux:text>
                    <ul class="mt-1 space-y-0.5">
                        @foreach ($this->sameDayTrips as $recorded)
                            <li wire:key="same-day-{{ $recorded->id }}" class="flex justify-between gap-3 text-sm text-zinc-600 dark:text-zinc-300">
                                <span>{{ $recorded->route->name }}</span>
                                <span class="tabular-nums">₡{{ number_format((float) $recorded->price, 0) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($rate_agreement_id === '')
                <flux:callout icon="information-circle" color="blue">
                    {{ __('Sin un acuerdo de tarifa, este viaje no podrá atribuirse a un cliente hasta que se facture.') }}
                </flux:callout>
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
