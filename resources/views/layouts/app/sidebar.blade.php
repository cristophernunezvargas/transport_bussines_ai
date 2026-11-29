<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-zinc-100 antialiased dark:bg-zinc-950">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-white/10 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                <flux:sidebar.group :heading="__('Panel')" class="grid">
                    <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        {{ __('Resumen') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="chart-bar" :href="route('profitability.index')" :current="request()->routeIs('profitability.index')" wire:navigate>
                        {{ __('Rentabilidad') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                <flux:sidebar.group :heading="__('Flota')" class="grid">
                    <flux:sidebar.item icon="truck" :href="route('trucks.index')" :current="request()->routeIs('trucks.index')" wire:navigate>
                        {{ __('Camiones') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="user" :href="route('drivers.index')" :current="request()->routeIs('drivers.index')" wire:navigate>
                        {{ __('Conductores') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="map" :href="route('routes.index')" :current="request()->routeIs('routes.index')" wire:navigate>
                        {{ __('Rutas') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="building-office" :href="route('customers.index')" :current="request()->routeIs('customers.index')" wire:navigate>
                        {{ __('Clientes') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="flag" :href="route('trips.index')" :current="request()->routeIs('trips.index')" wire:navigate>
                        {{ __('Viajes') }}
                    </flux:sidebar.item>
                    @if (auth()->user()->role?->canManage())
                        <flux:sidebar.item icon="arrow-up-tray" :href="route('invoices.import')" :current="request()->routeIs('invoices.import')" wire:navigate>
                            {{ __('Importar facturas') }}
                        </flux:sidebar.item>
                    @endif
                </flux:sidebar.group>

                <flux:sidebar.group :heading="__('Mantenimiento')" class="grid">
                    <flux:sidebar.item icon="wrench-screwdriver" :href="route('maintenance-providers.index')" :current="request()->routeIs('maintenance-providers.index')" wire:navigate>
                        {{ __('Talleres') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="calendar-days" :href="route('maintenance-schedules.index')" :current="request()->routeIs('maintenance-schedules.index')" wire:navigate>
                        {{ __('Programas preventivos') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="clipboard-document-list" :href="route('maintenances.index')" :current="request()->routeIs('maintenances.index')" wire:navigate>
                        {{ __('Historial de servicios') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                <flux:sidebar.group :heading="__('Combustible y gastos')" class="grid">
                    <flux:sidebar.item icon="building-storefront" :href="route('fuel-stations.index')" :current="request()->routeIs('fuel-stations.index')" wire:navigate>
                        {{ __('Estaciones') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="fire" :href="route('fuel-records.index')" :current="request()->routeIs('fuel-records.index')" wire:navigate>
                        {{ __('Combustible') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="receipt-percent" :href="route('truck-expenses.index')" :current="request()->routeIs('truck-expenses.index')" wire:navigate>
                        {{ __('Gastos de camión') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="shield-check" :href="route('truck-fixed-costs.index')" :current="request()->routeIs('truck-fixed-costs.index')" wire:navigate>
                        {{ __('Costos fijos') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="building-office-2" :href="route('overhead-costs.index')" :current="request()->routeIs('overhead-costs.index')" wire:navigate>
                        {{ __('Costos generales') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="clock" :href="route('driver-worklogs.index')" :current="request()->routeIs('driver-worklogs.index')" wire:navigate>
                        {{ __('Horas de conductores') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                <flux:sidebar.group :heading="__('Administración')" class="grid">
                    <flux:sidebar.item icon="users" :href="route('users.index')" :current="request()->routeIs('users.index')" wire:navigate>
                        {{ __('Usuarios') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="tag" :href="route('cost-types.index')" :current="request()->routeIs('cost-types.index')" wire:navigate>
                        {{ __('Categorías de costos') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>
            </flux:sidebar.nav>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <a href="{{ route('dashboard') }}" wire:navigate class="font-display text-xl font-semibold tracking-wide text-zinc-900 dark:text-white">Transportes M.N.S.T</a>

            <flux:spacer />

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Configuración') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Cerrar sesión') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        <x-confirm-dialog />

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
