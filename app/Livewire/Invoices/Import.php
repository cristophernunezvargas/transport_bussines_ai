<?php

namespace App\Livewire\Invoices;

use App\Models\Customer;
use App\Models\Driver;
use App\Models\Route;
use App\Models\Trip;
use App\Models\Truck;
use App\Services\Invoices\AssignmentFile;
use App\Services\Invoices\InvoiceImporter;
use App\Services\Invoices\InvoiceImportException;
use App\Services\Invoices\InvoiceXmlReader;
use Flux\Flux;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * "Importar facturas": upload the company's electronic invoices, say which
 * trip each one belongs to, review what will be created, and confirm
 * (docs/decisions/0006). It never issues or edits an invoice, and the XML
 * files are not stored. Only roles that can create trips may use it.
 *
 * @phpstan-import-type ParsedInvoice from InvoiceXmlReader
 * @phpstan-import-type ImportRow from InvoiceImporter
 * @phpstan-import-type ImportPlan from InvoiceImporter
 */
#[Title('Importar facturas')]
class Import extends Component
{
    use WithFileUploads;

    private const MAX_FILES = 150;

    /** @var array<int, TemporaryUploadedFile> */
    public array $invoiceFiles = [];

    public ?TemporaryUploadedFile $planFile = null;

    /**
     * Parsed invoices already read, keyed by their 50-digit key.
     *
     * @var array<string, ParsedInvoice>
     */
    public array $invoices = [];

    /**
     * One editable row per charge to create.
     *
     * @var list<array<string, mixed>>
     */
    public array $rows = [];

    /** @var array{customer_names: array<string, string>, trips: list<array<string, mixed>>}|null */
    public ?array $assignments = null;

    /** @var list<string> */
    public array $fileErrors = [];

    /** @var list<string> */
    public array $warnings = [];

    /** @var list<string> Invoices skipped because they were imported before. */
    public array $alreadyImported = [];

    /** @var ImportPlan|null The result of the last confirmed import. */
    public ?array $done = null;

    public function mount(): void
    {
        $this->authorize('create', Trip::class);
    }

    public function updatedInvoiceFiles(InvoiceXmlReader $reader, InvoiceImporter $importer): void
    {
        $this->authorize('create', Trip::class);
        $this->validate([
            'invoiceFiles' => ['array', 'max:'.self::MAX_FILES],
            'invoiceFiles.*' => ['file', 'max:512', 'extensions:xml'],
        ]);

        $this->done = null;
        $this->fileErrors = [];
        $new = [];

        foreach ($this->invoiceFiles as $file) {
            try {
                $invoice = $reader->read((string) $file->get());
            } catch (InvoiceImportException $exception) {
                $this->fileErrors[] = $file->getClientOriginalName().': '.$exception->getMessage();

                continue;
            }

            if (! isset($this->invoices[$invoice['key']])) {
                $this->invoices[$invoice['key']] = $invoice;
                $new[$invoice['key']] = $invoice;
            }
        }

        $this->invoiceFiles = [];
        $this->addRows($new, $importer);
    }

    public function updatedPlanFile(AssignmentFile $assignmentFile, InvoiceImporter $importer): void
    {
        $this->authorize('create', Trip::class);

        if ($this->planFile === null) {
            return;
        }

        $this->validate(['planFile' => ['file', 'max:512', 'extensions:json']]);

        try {
            $this->assignments = $assignmentFile->parse((string) $this->planFile->get());
        } catch (InvoiceImportException $exception) {
            $this->addError('planFile', $exception->getMessage());

            return;
        } finally {
            $this->planFile = null;
        }

        // A new plan re-fills every row.
        $this->rows = [];
        $this->warnings = [];
        $this->alreadyImported = [];
        $this->addRows($this->invoices, $importer);
    }

    /**
     * @param  string  $key  e.g. "3.route_name"
     */
    public function updatedRows(mixed $value, string $key): void
    {
        [$index, $field] = array_pad(explode('.', $key, 2), 2, '');
        $row = $this->rows[(int) $index] ?? null;

        if ($row === null) {
            return;
        }

        if ($field === 'route_name') {
            $route = $this->routeNamed((string) $value);

            if ($route !== null) {
                $this->setRows(fn (array $other) => $other['uid'] === $row['uid'], ['route_name' => $route->name, 'km' => (float) $route->standard_km]);
            }
        }

        // One name per customer: editing it on one row edits it on all.
        if ($field === 'customer_name') {
            $this->setRows(fn (array $other) => $other['customer_tax_id'] === $row['customer_tax_id'], ['customer_name' => (string) $value]);
        }
    }

    /**
     * Divide a row's amount in two, for an invoice that covers several trips.
     */
    public function split(string $uid): void
    {
        foreach ($this->rows as $index => $row) {
            if ($row['uid'] === $uid) {
                $half = round((float) $row['amount'] / 2, 2);
                $copy = [...$row, 'uid' => Str::random(10), 'amount' => round((float) $row['amount'] - $half, 2)];
                $rows = $this->rows;
                $rows[$index] = [...$row, 'amount' => $half];
                array_splice($rows, $index + 1, 0, [$copy]);
                $this->rows = $rows;

                return;
            }
        }
    }

    public function removeRow(string $uid): void
    {
        $this->rows = array_values(array_filter($this->rows, fn (array $row) => $row['uid'] !== $uid));
    }

    public function clear(): void
    {
        $this->reset();
        $this->resetErrorBag();
    }

    public function confirm(InvoiceImporter $importer): void
    {
        $this->authorize('create', Trip::class);

        try {
            $result = $importer->import($this->importRows(), auth()->user());
        } catch (InvoiceImportException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());

            return;
        }

        $this->reset();
        $this->done = $result;

        Flux::toast(variant: 'success', text: __('Facturas cargadas.'));
    }

    /**
     * What confirming would create, and what is still missing.
     *
     * @return ImportPlan
     */
    #[Computed]
    public function preview(): array
    {
        return app(InvoiceImporter::class)->plan($this->importRows());
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function truckOptions(): array
    {
        return Truck::query()->orderBy('plate')->get()
            ->mapWithKeys(fn (Truck $truck) => [$truck->id => trim($truck->plate.' · '.$truck->internal_no, ' ·')])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function driverOptions(): array
    {
        return Driver::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function routeNames(): array
    {
        return array_values(Route::query()->orderBy('name')->pluck('name')->all());
    }

    /**
     * @param  array<string, ParsedInvoice>  $invoices
     */
    private function addRows(array $invoices, InvoiceImporter $importer): void
    {
        if ($invoices === []) {
            return;
        }

        $imported = $importer->importedLines(array_keys($invoices));
        $customers = Customer::query()->get();
        $names = $this->assignments['customer_names'] ?? [];
        $rows = [];

        uasort($invoices, fn (array $a, array $b) => $a['number'] <=> $b['number']);

        foreach ($invoices as $invoice) {
            $taxId = (string) preg_replace('/\D/', '', $invoice['customer_tax_id']);
            $known = $customers->first(fn (Customer $customer) => $taxId !== '' && preg_replace('/\D/', '', (string) $customer->tax_id) === $taxId);

            foreach ($invoice['lines'] as $line) {
                if (in_array($invoice['key'].':'.$line['line'], $imported, true)) {
                    $this->alreadyImported[] = ltrim(substr($invoice['number'], -8), '0');

                    continue;
                }

                $rows[] = [
                    'uid' => Str::random(10),
                    'invoice_key' => $invoice['key'],
                    'invoice_number' => $invoice['number'],
                    'line' => $line['line'],
                    'line_total' => $line['total'],
                    'line_tax' => $line['tax'],
                    'amount' => $line['total'],
                    'customer_name' => $known->name ?? $names[$taxId] ?? $invoice['customer_name'],
                    'customer_tax_id' => $invoice['customer_tax_id'],
                    'customer_known' => $known !== null,
                    'credit_days' => $invoice['credit_days'],
                    'description' => $invoice['note'] !== '' ? $invoice['note'] : $line['detail'],
                    'issued' => $invoice['issued'],
                    'date' => $invoice['service_date'],
                    'truck_id' => '',
                    'driver_id' => '',
                    'route_name' => '',
                    'km' => null,
                ];
            }
        }

        if ($this->assignments !== null) {
            $filled = app(AssignmentFile::class)->apply($rows, $this->assignments, array_column($this->invoices, 'number'));
            $rows = $filled['rows'];
            $this->warnings = $filled['warnings'];
        }

        $this->rows = [...$this->rows, ...$rows];
        $this->alreadyImported = array_values(array_unique($this->alreadyImported));
    }

    /**
     * @param  callable(array<string, mixed>): bool  $matches
     * @param  array<string, mixed>  $values
     */
    private function setRows(callable $matches, array $values): void
    {
        $this->rows = array_map(
            fn (array $row) => $matches($row) ? [...$row, ...$values] : $row,
            $this->rows,
        );
    }

    private function routeNamed(string $name): ?Route
    {
        $key = Str::lower(Str::ascii(trim($name)));

        return $key === '' ? null : Route::query()->get()->first(fn (Route $route) => Str::lower(Str::ascii(trim($route->name))) === $key);
    }

    /**
     * The invoice figures (key, line totals, VAT) are taken from the parsed
     * invoices, not from the editable rows.
     *
     * @return list<ImportRow>
     */
    private function importRows(): array
    {
        $rows = [];

        foreach ($this->rows as $row) {
            $invoice = $this->invoices[$row['invoice_key']] ?? null;
            $line = collect($invoice['lines'] ?? [])->firstWhere('line', $row['line']);

            if ($invoice === null || $line === null) {
                continue;
            }

            $rows[] = [
                'invoice_key' => (string) $invoice['key'],
                'invoice_number' => (string) $invoice['number'],
                'line' => (int) $line['line'],
                'line_total' => (float) $line['total'],
                'line_tax' => (float) $line['tax'],
                'amount' => $row['amount'] === '' ? null : $row['amount'],
                'customer_name' => (string) $row['customer_name'],
                'customer_tax_id' => (string) $invoice['customer_tax_id'],
                'credit_days' => (int) $invoice['credit_days'],
                'description' => (string) $row['description'],
                'date' => $row['date'] ?: null,
                'truck_id' => $row['truck_id'],
                'driver_id' => $row['driver_id'],
                'route_name' => (string) $row['route_name'],
                'km' => $row['km'] === '' ? null : $row['km'],
            ];
        }

        return $rows;
    }
}
