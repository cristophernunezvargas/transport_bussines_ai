<?php

namespace App\Services\Invoices;

use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;

/**
 * Reads a Costa Rican electronic invoice (`FacturaElectronica`) into the
 * fields the import needs. It only reads: this app never issues or edits
 * invoices, and the XML is not stored.
 *
 * The date the service was done is not a field of the invoice. The company
 * often writes it in the free-text note ("realizado el día sábado 21 de
 * noviembre"); when it doesn't, `service_date` is null and the person must
 * choose it — the issue date is never assumed to be the service date.
 *
 * @phpstan-type InvoiceLine array{line: int, detail: string, total: float, tax: float}
 * @phpstan-type ParsedInvoice array{
 *     key: string, number: string, issued: string, issuer_name: string,
 *     customer_name: string, customer_tax_id: string, credit_days: int,
 *     note: string, service_date: string|null, lines: list<InvoiceLine>,
 * }
 */
class InvoiceXmlReader
{
    private const MAX_BYTES = 512 * 1024;

    private const MONTHS = [
        'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7,
        'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12,
    ];

    /**
     * @return ParsedInvoice
     *
     * @throws InvoiceImportException
     */
    public function read(string $xml): array
    {
        $root = $this->load($xml);

        match ($root->localName) {
            'FacturaElectronica' => null,
            'NotaCreditoElectronica' => throw new InvoiceImportException('Es una nota de crédito: revísala y ajústala a mano.'),
            default => throw new InvoiceImportException('No es una factura electrónica.'),
        };

        $key = $this->text($root, 'Clave');

        if (preg_match('/^\d{50}$/', $key) !== 1) {
            throw new InvoiceImportException('La factura no tiene una clave válida.');
        }

        if (($this->text($root, 'ResumenFactura', 'CodigoTipoMoneda', 'CodigoMoneda') ?: 'CRC') !== 'CRC') {
            throw new InvoiceImportException('La factura no está en colones.');
        }

        $this->assertIssuedByTheCompany($root);

        $issued = substr($this->text($root, 'FechaEmision'), 0, 10);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $issued) !== 1) {
            throw new InvoiceImportException('La factura no tiene fecha de emisión.');
        }

        $note = $this->note($root);

        return [
            'key' => $key,
            'number' => $this->text($root, 'NumeroConsecutivo'),
            'issued' => $issued,
            'issuer_name' => $this->text($root, 'Emisor', 'NombreComercial') ?: $this->text($root, 'Emisor', 'Nombre'),
            'customer_name' => $this->text($root, 'Receptor', 'Nombre'),
            'customer_tax_id' => $this->text($root, 'Receptor', 'Identificacion', 'Numero'),
            'credit_days' => (int) $this->text($root, 'PlazoCredito'),
            'note' => $note,
            'service_date' => $this->serviceDate($note, $issued),
            'lines' => $this->lines($root),
        ];
    }

    /**
     * The date written in the note, if any. The note has no year: it is the
     * issue year, or the year before when that would put the service after
     * the invoice (a December service billed in January).
     */
    public function serviceDate(string $note, string $issued): ?string
    {
        $months = implode('|', array_keys(self::MONTHS));

        if (preg_match('/realizad[oa]\s+el\s+(?:d[ií]a\s+)?(?:\p{L}+\s+)?(\d{1,2})\s+(?:de\s+)?('.$months.')/iu', $note, $match) !== 1) {
            return null;
        }

        $day = (int) $match[1];
        $month = self::MONTHS[mb_strtolower($match[2])];
        $year = (int) substr($issued, 0, 4);

        if (sprintf('%04d-%02d-%02d', $year, $month, $day) > $issued) {
            $year--;
        }

        return checkdate($month, $day, $year) ? Carbon::create($year, $month, $day)?->toDateString() : null;
    }

    private function load(string $xml): DOMElement
    {
        // Invoices never declare a DTD; refusing one rules out entity tricks.
        if (strlen($xml) > self::MAX_BYTES || stripos($xml, '<!DOCTYPE') !== false) {
            throw new InvoiceImportException('El archivo no se puede leer como factura.');
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $xml !== '' && $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded || $document->documentElement === null) {
            throw new InvoiceImportException('El archivo no es un XML válido.');
        }

        return $document->documentElement;
    }

    /**
     * With `INVOICE_ISSUER_TAX_ID` configured, invoices the company received
     * (from suppliers) can't be imported as its income by mistake.
     */
    private function assertIssuedByTheCompany(DOMElement $root): void
    {
        $expected = (string) config('integrations.invoices.issuer_tax_id');
        $issuer = $this->text($root, 'Emisor', 'Identificacion', 'Numero');

        if ($expected !== '' && $issuer !== $expected) {
            throw new InvoiceImportException('Esta factura no la emitió la empresa (emisor: '.$this->text($root, 'Emisor', 'Nombre').').');
        }
    }

    /**
     * @return list<InvoiceLine>
     */
    private function lines(DOMElement $root): array
    {
        $details = $this->child($root, 'DetalleServicio');
        $lines = [];

        foreach ($details === null ? [] : $this->children($details, 'LineaDetalle') as $line) {
            $total = round((float) $this->text($line, 'MontoTotalLinea'), 2);

            if ($total <= 0) {
                continue;
            }

            $lines[] = [
                'line' => (int) $this->text($line, 'NumeroLinea'),
                'detail' => $this->text($line, 'Detalle'),
                'total' => $total,
                'tax' => round((float) $this->text($line, 'ImpuestoNeto'), 2),
            ];
        }

        if ($lines === []) {
            throw new InvoiceImportException('La factura no tiene líneas con monto.');
        }

        return $lines;
    }

    private function note(DOMElement $root): string
    {
        $others = $this->child($root, 'Otros');

        if ($others === null) {
            return '';
        }

        $texts = array_map(fn (DOMElement $text) => trim($text->textContent), $this->children($others, 'OtroTexto'));

        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', $texts)));
    }

    /**
     * @return list<DOMElement>
     */
    private function children(DOMElement $parent, string $name): array
    {
        $found = [];

        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $name) {
                $found[] = $node;
            }
        }

        return $found;
    }

    private function child(DOMElement $parent, string $name): ?DOMElement
    {
        return $this->children($parent, $name)[0] ?? null;
    }

    private function text(DOMElement $element, string ...$path): string
    {
        foreach ($path as $name) {
            $element = $this->child($element, $name);

            if ($element === null) {
                return '';
            }
        }

        return trim($element->textContent);
    }
}
