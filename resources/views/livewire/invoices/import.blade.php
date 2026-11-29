@php
    $money = fn (float|int $value): string => '₡'.number_format($value, 2);
@endphp

<section class="w-full">
    <div>
        <flux:heading size="xl" level="1">{{ __('Importar facturas') }}</flux:heading>
        <flux:subheading>{{ __('Sube los XML de tus facturas, indica el viaje de cada una y revisa antes de crear. No se emiten ni se modifican facturas.') }}</flux:subheading>
    </div>

    @if ($done)
        <flux:callout icon="check-circle" color="lime" class="mt-6">
            {{ __('Listo: :charges cobros en :trips viajes nuevos y :existing que ya existían, por :total con IVA.', ['charges' => $done['charges'], 'trips' => $done['trips'], 'existing' => $done['existing_trips'], 'total' => $money($done['total'])]) }}
            <flux:link :href="route('trips.index')" wire:navigate>{{ __('Ver viajes') }}</flux:link>
        </flux:callout>
    @endif

    <div class="mt-6 grid gap-4 sm:grid-cols-2">
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-white/10 dark:bg-zinc-900">
            <flux:input type="file" wire:model="invoiceFiles" multiple accept=".xml" :label="__('Facturas (XML)')" />
            <flux:text size="sm" class="mt-2 text-zinc-500">
                {{ __('Máximo 15 a la vez; si son más, súbelas en varias tandas: se van sumando.') }}
                <span class="font-medium text-zinc-900 dark:text-white">{{ __('Facturas leídas: :count', ['count' => count($invoices)]) }}</span>
            </flux:text>
            <flux:text size="sm" class="mt-1 text-zinc-500" wire:loading wire:target="invoiceFiles">{{ __('Leyendo facturas…') }}</flux:text>
            <flux:error name="invoiceFiles" />
            <flux:error name="invoiceFiles.*" />
        </div>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-white/10 dark:bg-zinc-900">
            <flux:input type="file" wire:model="planFile" accept=".json" :label="__('Plan de asignación (opcional, .json)')" />
            <flux:text size="sm" class="mt-2 text-zinc-500">
                {{ $assignments ? __('Plan cargado: :count viajes. Rellenó las filas de abajo.', ['count' => count($assignments['trips'])]) : __('Rellena camión, conductor y ruta de cada factura.') }}
            </flux:text>
            <flux:error name="planFile" />
        </div>
    </div>

    @if ($fileErrors)
        <flux:callout icon="exclamation-triangle" color="red" class="mt-4">
            <ul class="space-y-1">
                @foreach ($fileErrors as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </flux:callout>
    @endif

    @if ($alreadyImported)
        <flux:callout icon="information-circle" color="amber" class="mt-4">
            {{ __('Ya estaban cargadas y no se repiten: :numbers.', ['numbers' => implode(', ', $alreadyImported)]) }}
        </flux:callout>
    @endif

    @if ($warnings)
        <flux:callout icon="exclamation-triangle" color="amber" class="mt-4">
            <ul class="space-y-1">
                @foreach ($warnings as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </flux:callout>
    @endif

    @if ($rows)
        <datalist id="route-names">
            @foreach ($this->routeNames as $name)
                <option value="{{ $name }}"></option>
            @endforeach
        </datalist>

        <div class="mt-6 space-y-3">
            @foreach ($rows as $index => $row)
                <div wire:key="row-{{ $row['uid'] }}" class="rounded-xl border border-zinc-200 bg-white p-4 shadow-[0_1px_2px_rgb(36_28_23/0.05)] dark:border-white/10 dark:bg-zinc-900">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                        <p class="font-medium text-zinc-900 dark:text-white">
                            {{ __('Factura :number', ['number' => ltrim(substr($row['invoice_number'], -8), '0')]) }}
                            <span class="ms-2 font-display text-xl font-semibold tabular-nums">{{ $money((float) $row['line_total']) }}</span>
                            <span class="ms-1 text-sm text-zinc-500">{{ __('con IVA (IVA :tax)', ['tax' => $money((float) $row['line_tax'])]) }}</span>
                        </p>
                        <p class="text-sm text-zinc-500">{{ __('Emitida el :date', ['date' => \Illuminate\Support\Carbon::parse($row['issued'])->format('d/m/Y')]) }}</p>
                    </div>
                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ $row['description'] }}</p>

                    <div class="mt-3 grid items-start gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <flux:input wire:model.live.blur="rows.{{ $index }}.customer_name" :label="$row['customer_known'] ? __('Cliente') : __('Cliente (nuevo)')" :readonly="$row['customer_known']" />
                        <flux:field>
                            <flux:label>{{ __('Fecha del servicio') }}</flux:label>
                            <flux:input type="date" wire:model.live="rows.{{ $index }}.date" />
                            @if (! $row['date'])
                                <flux:text size="sm" class="font-medium text-brick">{{ __('La factura no la dice: elígela.') }}</flux:text>
                            @endif
                        </flux:field>
                        <flux:select wire:model.live="rows.{{ $index }}.truck_id" :label="__('Camión')">
                            <flux:select.option value="">{{ __('Seleccione') }}</flux:select.option>
                            @foreach ($this->truckOptions as $id => $label)
                                <flux:select.option :value="$id">{{ $label }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:select wire:model.live="rows.{{ $index }}.driver_id" :label="__('Conductor')">
                            <flux:select.option value="">{{ __('Seleccione') }}</flux:select.option>
                            @foreach ($this->driverOptions as $id => $label)
                                <flux:select.option :value="$id">{{ $label }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model.live.blur="rows.{{ $index }}.route_name" list="route-names" :label="__('Ruta principal')" :placeholder="__('Elige o escribe una nueva')" />
                        <flux:input wire:model.live.blur="rows.{{ $index }}.km" type="number" step="0.01" :label="__('Km (con el regreso)')" />
                        <flux:input wire:model.live.blur="rows.{{ $index }}.amount" type="number" step="0.01" :label="__('Monto con IVA (₡)')" />
                        <div class="flex gap-2 sm:mt-6">
                            <flux:button type="button" size="sm" variant="outline" wire:click="split('{{ $row['uid'] }}')">{{ __('Dividir') }}</flux:button>
                            <flux:button type="button" size="sm" variant="ghost" icon="x-mark" wire:click="removeRow('{{ $row['uid'] }}')">{{ __('Quitar') }}</flux:button>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        @php $preview = $this->preview; @endphp

        <div class="mt-6 rounded-xl border border-l-4 border-zinc-200 border-l-accent bg-white p-5 dark:border-white/10 dark:border-l-accent dark:bg-zinc-900">
            <flux:heading size="lg">{{ __('Antes de crear') }}</flux:heading>
            <ul class="mt-2 space-y-1 text-zinc-700 dark:text-zinc-200">
                <li>{{ __(':charges cobros en :trips viajes nuevos y :existing que ya existen.', ['charges' => $preview['charges'], 'trips' => $preview['trips'], 'existing' => $preview['existing_trips']]) }}</li>
                <li>{{ __('Total :total con IVA; ingreso sin IVA :net.', ['total' => $money($preview['total']), 'net' => $money($preview['total'] - $preview['tax'])]) }}</li>
                <li>{{ __('Clientes nuevos: :list', ['list' => $preview['new_customers'] ? implode(', ', $preview['new_customers']) : __('ninguno')]) }}</li>
                <li>{{ __('Rutas nuevas: :list', ['list' => $preview['new_routes'] ? implode(', ', $preview['new_routes']) : __('ninguna')]) }}</li>
            </ul>

            @if ($preview['errors'])
                <flux:callout icon="exclamation-triangle" color="red" class="mt-4">
                    <p class="font-medium">{{ __('Falta completar:') }}</p>
                    <ul class="mt-1 space-y-1">
                        @foreach ($preview['errors'] as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                </flux:callout>
            @endif

            <div class="mt-4 flex flex-wrap justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="clear">{{ __('Empezar de nuevo') }}</flux:button>
                <flux:button type="button" variant="primary" wire:click="confirm" :disabled="$preview['errors'] !== []" wire:loading.attr="disabled" wire:target="confirm">{{ __('Crear viajes y cobros') }}</flux:button>
            </div>
        </div>
    @endif
</section>
