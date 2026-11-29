<?php

namespace App\Services\Invoices;

use App\Enums\TripStatus;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Route;
use App\Models\Trip;
use App\Models\TripCharge;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns assigned invoice lines into trip charges (docs/decisions/0006).
 *
 * Each row is one charge: a whole invoice line, or one part of a line split
 * among several trips. Rows with the same date, truck, driver and route are
 * one trip; if that trip already exists (with charges), the charges are added
 * to it. Missing customers (matched by tax id, else name) and routes
 * (matched by name) are created. `plan()` reports what `import()` would do
 * without writing anything; `import()` is all or nothing.
 *
 * @phpstan-type ImportRow array{
 *     invoice_key: string, invoice_number: string, line: int,
 *     line_total: float, line_tax: float, amount: float|int|string|null,
 *     customer_name: string, customer_tax_id: string, credit_days: int,
 *     description: string, date: string|null, truck_id: int|string|null,
 *     driver_id: int|string|null, route_name: string, km: float|int|string|null,
 * }
 * @phpstan-type ImportPlan array{
 *     errors: list<string>, trips: int, existing_trips: int, charges: int,
 *     new_customers: list<string>, new_routes: list<string>,
 *     total: float, tax: float,
 * }
 */
class InvoiceImporter
{
    /**
     * @param  list<ImportRow>  $rows
     * @return ImportPlan
     */
    public function plan(array $rows): array
    {
        $errors = $this->errors($rows);
        $customers = $this->customersByKey();
        $routes = $this->routesByKey();
        $newCustomers = [];
        $newRoutes = [];
        $trips = [];
        $total = 0.0;

        foreach ($rows as $row) {
            if ($this->findCustomer($customers, $row) === null) {
                $newCustomers[$this->digits($row['customer_tax_id']) ?: $this->nameKey($row['customer_name'])] = trim($row['customer_name']);
            }

            $routeKey = $this->nameKey($row['route_name']);

            if ($routeKey !== '' && ! isset($routes[$routeKey])) {
                $newRoutes[$routeKey] = trim($row['route_name']);
            }

            $trips[$this->tripKey($row)] = $row;
            $total += (float) $row['amount'];
        }

        $existing = 0;

        foreach ($trips as $row) {
            $route = $routes[$this->nameKey($row['route_name'])] ?? null;

            if ($route !== null && $this->existingTrip($row, $route) !== null) {
                $existing++;
            }
        }

        return [
            'errors' => $errors,
            'trips' => count($trips) - $existing,
            'existing_trips' => $existing,
            'charges' => count($rows),
            'new_customers' => array_values($newCustomers),
            'new_routes' => array_values($newRoutes),
            'total' => round($total, 2),
            'tax' => round(array_sum(array_column($this->withTaxes($rows), 'tax')), 2),
        ];
    }

    /**
     * @param  list<ImportRow>  $rows
     * @return ImportPlan what was done
     *
     * @throws InvoiceImportException when any row is not ready; nothing is written.
     */
    public function import(array $rows, User $author): array
    {
        return DB::transaction(function () use ($rows, $author): array {
            $plan = $this->plan($rows);

            if ($plan['errors'] !== []) {
                throw new InvoiceImportException($plan['errors'][0]);
            }

            $customers = $this->customersByKey();
            $routes = $this->routesByKey();
            $touched = [];

            foreach ($this->withTaxes($rows) as ['row' => $row, 'part' => $part, 'tax' => $tax]) {
                $customer = $this->findCustomer($customers, $row);

                if ($customer === null) {
                    $customer = Customer::create([
                        'name' => trim($row['customer_name']),
                        'tax_id' => $row['customer_tax_id'] ?: null,
                        'credit_days' => $row['credit_days'],
                    ]);
                    $customers[] = $customer;
                } elseif (! $customer->tax_id && $row['customer_tax_id'] !== '') {
                    $customer->update(['tax_id' => $row['customer_tax_id']]);
                }

                $routeKey = $this->nameKey($row['route_name']);
                $route = $routes[$routeKey] ??= Route::create([
                    'name' => trim($row['route_name']),
                    'origin' => 'Base',
                    'destination' => Str::limit(trim($row['route_name']), 117),
                    'standard_km' => (float) $row['km'],
                    'is_round_trip' => true,
                ]);

                $trip = $touched[$this->tripKey($row)] ?? $this->existingTrip($row, $route) ?? $this->createTrip($row, $route, $author);
                $touched[$this->tripKey($row)] = $trip;

                $trip->charges()->create([
                    'customer_id' => $customer->id,
                    'amount' => (float) $row['amount'],
                    'tax' => $tax,
                    'description' => Str::limit($row['description'], 147) ?: null,
                    'invoice_key' => $row['invoice_key'],
                    'invoice_number' => $row['invoice_number'],
                    'invoice_line' => $row['line'],
                    'invoice_part' => $part,
                ]);
            }

            foreach ($touched as $trip) {
                $trip->update([
                    'price' => round($trip->charges()->get()->sum(fn (TripCharge $charge) => $charge->netAmount()), 2),
                ]);
            }

            return $plan;
        });
    }

    /**
     * Which of these invoice lines were already imported.
     *
     * @param  list<string>  $keys
     * @return list<string> as "key:line"
     */
    public function importedLines(array $keys): array
    {
        return array_values(TripCharge::query()
            ->whereIn('invoice_key', $keys)
            ->get(['invoice_key', 'invoice_line'])
            ->map(fn (TripCharge $charge) => $charge->invoice_key.':'.$charge->invoice_line)
            ->unique()
            ->all());
    }

    /**
     * Everything that must be fixed before importing.
     *
     * @param  list<ImportRow>  $rows
     * @return list<string>
     */
    private function errors(array $rows): array
    {
        if ($rows === []) {
            return ['No hay cobros para crear.'];
        }

        $errors = [];
        $truckIds = Truck::query()->pluck('id')->all();
        $driverIds = Driver::query()->pluck('id')->all();
        $imported = $this->importedLines(array_values(array_unique(array_column($rows, 'invoice_key'))));
        $today = now()->toDateString();
        $lines = [];
        $tripKm = [];

        foreach ($rows as $row) {
            $label = 'Factura '.$this->shortNumber($row['invoice_number']);
            $missing = [];

            if (! $this->isDate($row['date'])) {
                $missing[] = 'la fecha';
            } elseif ($row['date'] > $today) {
                $errors[] = "{$label}: la fecha no puede ser futura.";
            }

            if (! in_array((int) $row['truck_id'], $truckIds, true)) {
                $missing[] = 'el camión';
            }

            if (! in_array((int) $row['driver_id'], $driverIds, true)) {
                $missing[] = 'el conductor';
            }

            if (trim($row['route_name']) === '') {
                $missing[] = 'la ruta';
            } elseif (mb_strlen(trim($row['route_name'])) > 120) {
                $errors[] = "{$label}: el nombre de la ruta es muy largo.";
            }

            if ((float) $row['km'] <= 0) {
                $missing[] = 'los km';
            }

            if ((float) $row['amount'] <= 0) {
                $missing[] = 'el monto';
            }

            if (trim($row['customer_name']) === '') {
                $missing[] = 'el nombre del cliente';
            }

            if ($missing !== []) {
                $errors[] = "{$label}: falta ".implode(', ', $missing).'.';
            }

            $lineKey = $row['invoice_key'].':'.$row['line'];

            if (in_array($lineKey, $imported, true)) {
                $errors[] = "{$label}: ya se había cargado.";
            }

            $lines[$lineKey] ??= ['label' => $label, 'total' => $row['line_total'], 'sum' => 0.0];
            $lines[$lineKey]['sum'] += (float) $row['amount'];

            $tripKey = $this->tripKey($row);
            $tripKm[$tripKey] ??= (float) $row['km'];

            if (abs($tripKm[$tripKey] - (float) $row['km']) > 0.005) {
                $errors[] = "{$label}: sus km no coinciden con los de otra factura del mismo viaje.";
            }
        }

        foreach ($lines as $line) {
            if (abs($line['sum'] - $line['total']) > 0.005) {
                $errors[] = "{$line['label']}: las partes suman ₡".number_format($line['sum'], 2).' y la factura es de ₡'.number_format($line['total'], 2).'.';
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Number the parts of each invoice line and split its VAT in proportion;
     * the last part takes the rounding remainder.
     *
     * @param  list<ImportRow>  $rows
     * @return list<array{row: ImportRow, part: int, tax: float}>
     */
    private function withTaxes(array $rows): array
    {
        $count = array_count_values(array_map(fn (array $row) => $row['invoice_key'].':'.$row['line'], $rows));
        $seen = [];
        $used = [];
        $result = [];

        foreach ($rows as $row) {
            $key = $row['invoice_key'].':'.$row['line'];
            $seen[$key] = ($seen[$key] ?? 0) + 1;

            $tax = $seen[$key] === $count[$key]
                ? round($row['line_tax'] - ($used[$key] ?? 0.0), 2)
                : round($row['line_total'] > 0 ? $row['line_tax'] * (float) $row['amount'] / $row['line_total'] : 0.0, 2);

            $used[$key] = ($used[$key] ?? 0.0) + $tax;
            $result[] = ['row' => $row, 'part' => $seen[$key], 'tax' => $tax];
        }

        return $result;
    }

    /**
     * @param  ImportRow  $row
     */
    private function createTrip(array $row, Route $route, User $author): Trip
    {
        $trip = new Trip([
            'truck_id' => (int) $row['truck_id'],
            'driver_id' => (int) $row['driver_id'],
            'route_id' => $route->id,
            'actual_end' => $row['date'],
            'distance' => (float) $row['km'],
            'distance_estimated' => true,
            'price' => 0,
            'status' => TripStatus::Completed,
        ]);
        $trip->created_by = $author->id;
        $trip->save();

        return $trip;
    }

    /**
     * @param  ImportRow  $row
     */
    private function existingTrip(array $row, Route $route): ?Trip
    {
        if (! $this->isDate($row['date'])) {
            return null;
        }

        return Trip::query()
            ->where('truck_id', (int) $row['truck_id'])
            ->where('driver_id', (int) $row['driver_id'])
            ->where('route_id', $route->id)
            ->where('status', TripStatus::Completed)
            ->whereDate('actual_end', (string) $row['date'])
            // A trip without charge rows has a price of its own that adding
            // one would overwrite, so it is never reused.
            ->has('charges')
            ->orderBy('id')
            ->first();
    }

    /**
     * @param  ImportRow  $row
     */
    private function tripKey(array $row): string
    {
        return implode('|', [$row['date'], (int) $row['truck_id'], (int) $row['driver_id'], $this->nameKey($row['route_name'])]);
    }

    /**
     * @return list<Customer>
     */
    private function customersByKey(): array
    {
        return array_values(Customer::query()->orderBy('id')->get()->all());
    }

    /**
     * By tax id first; a customer typed by hand without one is matched by name.
     *
     * @param  list<Customer>  $customers
     * @param  ImportRow  $row
     */
    private function findCustomer(array $customers, array $row): ?Customer
    {
        $taxId = $this->digits($row['customer_tax_id']);

        foreach ($customers as $customer) {
            if ($taxId !== '' && $this->digits((string) $customer->tax_id) === $taxId) {
                return $customer;
            }
        }

        foreach ($customers as $customer) {
            if (! $customer->tax_id && $this->nameKey($customer->name) === $this->nameKey($row['customer_name'])) {
                return $customer;
            }
        }

        return null;
    }

    /**
     * @return array<string, Route>
     */
    private function routesByKey(): array
    {
        $routes = [];

        foreach (Route::query()->orderBy('id')->get() as $route) {
            $routes[$this->nameKey($route->name)] ??= $route;
        }

        return $routes;
    }

    private function isDate(?string $date): bool
    {
        return $date !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $match) === 1
            && checkdate((int) $match[2], (int) $match[3], (int) $match[1]);
    }

    private function nameKey(string $name): string
    {
        return Str::lower(Str::ascii(trim((string) preg_replace('/\s+/', ' ', $name))));
    }

    private function digits(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }

    private function shortNumber(string $number): string
    {
        return ltrim(substr($number, -8), '0') ?: $number;
    }
}
