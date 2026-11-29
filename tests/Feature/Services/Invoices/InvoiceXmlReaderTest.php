<?php

namespace Tests\Feature\Services\Invoices;

use App\Services\Invoices\InvoiceImportException;
use App\Services\Invoices\InvoiceXmlReader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsInvoiceXml;
use Tests\TestCase;

class InvoiceXmlReaderTest extends TestCase
{
    use BuildsInvoiceXml;

    public function test_it_reads_the_customer_amounts_vat_and_note(): void
    {
        $invoice = (new InvoiceXmlReader)->read($this->invoiceXml(['number' => '8449', 'total' => 420000]));

        $this->assertSame('Cooperativa de Prueba RL', $invoice['customer_name']);
        $this->assertSame('3004000001', $invoice['customer_tax_id']);
        $this->assertSame(8, $invoice['credit_days']);
        $this->assertSame('2026-11-26', $invoice['issued']);
        $this->assertSame(50, strlen($invoice['key']));
        $this->assertSame([['line' => 1, 'detail' => 'Servicio de Transporte', 'total' => 420000.0, 'tax' => 48318.58]], $invoice['lines']);
        $this->assertStringStartsWith('Transporte de prueba', $invoice['note']);
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function notes(): array
    {
        return [
            'with weekday' => ['realizado el día sábado 21 de noviembre', '2026-11-26', '2026-11-21'],
            'without "de"' => ['Transporte, realizado el día sábado 21 noviembre', '2026-11-26', '2026-11-21'],
            'double space and capital month' => ['realizado el día lunes 23  de Noviembre', '2026-11-26', '2026-11-23'],
            'December billed in January' => ['realizado el día miércoles 30 de diciembre', '2027-01-04', '2026-12-30'],
            'no date' => ['Ruta Corralillo', '2026-11-26', null],
            'impossible date' => ['realizado el día 31 de noviembre', '2026-12-02', null],
        ];
    }

    #[DataProvider('notes')]
    public function test_the_service_date_comes_only_from_the_note(string $note, string $issued, ?string $expected): void
    {
        $this->assertSame($expected, (new InvoiceXmlReader)->serviceDate($note, $issued));
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function refused(): array
    {
        return [
            'credit note' => [['root' => 'NotaCreditoElectronica'], 'nota de crédito'],
            'Hacienda reply' => [['root' => 'MensajeHacienda'], 'No es una factura'],
            'dollars' => [['currency' => 'USD'], 'colones'],
        ];
    }

    /**
     * @param  array<string, string>  $with
     */
    #[DataProvider('refused')]
    public function test_it_refuses_documents_it_must_not_load(array $with, string $message): void
    {
        $this->expectException(InvoiceImportException::class);
        $this->expectExceptionMessage($message);

        (new InvoiceXmlReader)->read($this->invoiceXml($with));
    }

    public function test_it_refuses_a_document_type_declaration(): void
    {
        $this->expectException(InvoiceImportException::class);

        (new InvoiceXmlReader)->read('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><FacturaElectronica>&e;</FacturaElectronica>');
    }

    public function test_it_refuses_text_that_is_not_xml(): void
    {
        $this->expectException(InvoiceImportException::class);

        (new InvoiceXmlReader)->read('not an invoice');
    }

    public function test_with_the_company_id_configured_a_suppliers_invoice_is_refused(): void
    {
        config(['integrations.invoices.issuer_tax_id' => '100000001']);
        $reader = new InvoiceXmlReader;

        $this->assertNotEmpty($reader->read($this->invoiceXml()));

        $this->expectExceptionMessage('no la emitió la empresa');
        $reader->read($this->invoiceXml(['issuer' => '3101999999']));
    }
}
