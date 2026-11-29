<?php

namespace App\Services\Invoices;

use App\Models\Driver;
use App\Models\Route;
use App\Models\Truck;
use Illuminate\Support\Str;

/**
 * An optional JSON "plan" that pre-fills the import screen, so a batch whose
 * assignments are already known doesn't have to be picked one by one. It only
 * fills the form: nothing is saved until the person confirms.
 *
 * {
 *   "customer_names": {"3101000000": "Nombre corto"},
 *   "trips": [
 *     {"date": "2026-11-21", "truck": "CL000000", "driver": "Nombre", "route": "Ruta", "km": 59.3,
 *      "invoices": ["8450", {"number": "8449", "amount": 105000}]}
 *   ]
 * }
 *
 * `truck` is a plate or internal number; an invoice is named by the end of its
 * consecutive number. Listing one invoice in several trips splits it (equal
 * parts when no `amount` is given).
 *
 * @phpstan-type FormRow array<string, mixed>
 */
class AssignmentFile
{
    /**
     * @return array{customer_names: array<string, string>, trips: list<array<string, mixed>>}
     *
     * @throws InvoiceImportException
     */
    public function parse(string $json): array
    {
        $data = json_decode($json, true);

        if (! is_array($data) || ! isset($data['trips']) || ! is_array($data['trips'])) {
            throw new InvoiceImportException('El archivo de plan no es un JSON con una lista "trips".');
        }

        return [
            'customer_names' => array_map('strval', array_filter((array) ($data['customer_names'] ?? []), 'is_scalar')),
            'trips' => array_values(array_filter($data['trips'], 'is_array')),
        ];
    }

    /**
     * Fill unassigned rows (one per invoice line) from the plan.
     *
     * @param  list<FormRow>  $rows
     * @param  array{customer_names: array<string, string>, trips: list<array<string, mixed>>}  $plan
     * @param  list<string>  $uploadedNumbers  Every invoice uploaded so far, so only truly absent ones are reported.
     * @return array{rows: list<FormRow>, warnings: list<string>}
     */
    public function apply(array $rows, array $plan, array $uploadedNumbers = []): array
    {
        $trucks = Truck::query()->get();
        $drivers = Driver::query()->get();
        $routes = Route::query()->get()->keyBy(fn (Route $route) => $this->key($route->name));
        $warnings = [];
        /** @var array<string, list<array<string, mixed>>> $assignments keyed by short invoice number */
        $assignments = [];

        foreach ($plan['trips'] as $trip) {
            $truckName = (string) ($trip['truck'] ?? '');
            $truck = $trucks->first(fn (Truck $truck) => $this->plate($truck->plate) === $this->plate($truckName))
                ?? $trucks->first(fn (Truck $truck) => $this->key((string) $truck->internal_no) === $this->key($truckName));
            $driverName = (string) ($trip['driver'] ?? '');
            $driver = $drivers->first(fn (Driver $driver) => $this->key($driver->name) === $this->key($driverName));

            if ($truck === null && $truckName !== '') {
                $warnings[] = "No encontré el camión «{$truckName}». Créalo en Camiones y vuelve a subir el plan, o elígelo aquí.";
            }

            if ($driver === null && $driverName !== '') {
                $warnings[] = "No encontré al conductor «{$driverName}». Créalo en Conductores y vuelve a subir el plan, o elígelo aquí.";
            }

            $routeName = trim((string) ($trip['route'] ?? ''));
            $route = $routes->get($this->key($routeName));

            foreach ((array) ($trip['invoices'] ?? []) as $reference) {
                $number = (string) (is_array($reference) ? ($reference['number'] ?? '') : $reference);

                $assignments[$number][] = [
                    'amount' => is_array($reference) ? ($reference['amount'] ?? null) : null,
                    'date' => (string) ($trip['date'] ?? '') ?: null,
                    'truck_id' => $truck !== null ? (string) $truck->id : '',
                    'driver_id' => $driver !== null ? (string) $driver->id : '',
                    'route_name' => $route->name ?? $routeName,
                    'km' => $trip['km'] ?? ($route !== null ? (float) $route->standard_km : null),
                ];
            }
        }

        $result = [];
        $used = [];

        foreach ($rows as $row) {
            $number = null;

            foreach (array_keys($assignments) as $candidate) {
                if ($candidate !== '' && str_ends_with((string) $row['invoice_number'], (string) $candidate)) {
                    $number = $candidate;

                    break;
                }
            }

            if ($number === null) {
                $result[] = $row;

                continue;
            }

            $used[$number] = true;
            $parts = $assignments[$number];
            $left = (float) $row['line_total'];

            foreach ($parts as $position => $part) {
                $amount = $part['amount'] ?? ($position === count($parts) - 1 ? $left : round((float) $row['line_total'] / count($parts), 2));
                $left = round($left - (float) $amount, 2);
                unset($part['amount']);

                $result[] = [...$row, ...$part, 'uid' => Str::random(10), 'amount' => round((float) $amount, 2), 'date' => $part['date'] ?? $row['date']];
            }
        }

        foreach (array_keys($assignments) as $number) {
            $uploaded = array_filter($uploadedNumbers, fn (string $full) => str_ends_with($full, (string) $number));

            if (! isset($used[$number]) && $uploaded === []) {
                $warnings[] = "El plan menciona la factura {$number}, que no está entre las subidas.";
            }
        }

        return ['rows' => $result, 'warnings' => array_values(array_unique($warnings))];
    }

    private function key(string $value): string
    {
        return Str::lower(Str::ascii(trim((string) preg_replace('/\s+/', ' ', $value))));
    }

    private function plate(string $value): string
    {
        return Str::upper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
    }
}
