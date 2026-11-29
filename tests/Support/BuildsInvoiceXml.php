<?php

namespace Tests\Support;

/**
 * Made-up electronic invoices in the real Costa Rican shape (no real data).
 */
trait BuildsInvoiceXml
{
    /**
     * @param  array{number?: string, issued?: string, customer?: string, tax_id?: string, total?: float, tax?: float, note?: string, root?: string, currency?: string, issuer?: string}  $with
     */
    protected function invoiceXml(array $with = []): string
    {
        $number = str_pad($with['number'] ?? '8001', 20, '0', STR_PAD_LEFT);
        $key = str_pad('506'.$number, 50, '9');
        $total = $with['total'] ?? 113000.0;
        $tax = $with['tax'] ?? round($total - round($total / 1.13, 2), 2);
        $net = round($total - $tax, 2);
        $root = $with['root'] ?? 'FacturaElectronica';
        $note = htmlspecialchars($with['note'] ?? 'Transporte de prueba, realizado el día sábado 21 de noviembre', ENT_XML1);
        $customer = htmlspecialchars($with['customer'] ?? 'Cooperativa de Prueba RL', ENT_XML1);
        $taxId = $with['tax_id'] ?? '3004000001';
        $issued = $with['issued'] ?? '2026-11-26';
        $currency = $with['currency'] ?? 'CRC';
        $issuer = $with['issuer'] ?? '100000001';

        return <<<XML
        <?xml version="1.0" encoding="utf-8"?>
        <{$root} xmlns="https://cdn.comprobanteselectronicos.go.cr/xml-schemas/v4.4/facturaElectronica">
          <Clave>{$key}</Clave>
          <NumeroConsecutivo>{$number}</NumeroConsecutivo>
          <FechaEmision>{$issued}T10:00:00-06:00</FechaEmision>
          <Emisor><Nombre>Transportista de Prueba</Nombre><Identificacion><Tipo>01</Tipo><Numero>{$issuer}</Numero></Identificacion></Emisor>
          <Receptor><Nombre>{$customer}</Nombre><Identificacion><Tipo>02</Tipo><Numero>{$taxId}</Numero></Identificacion></Receptor>
          <PlazoCredito>8</PlazoCredito>
          <DetalleServicio>
            <LineaDetalle><NumeroLinea>1</NumeroLinea><Detalle>Servicio de Transporte</Detalle><SubTotal>{$net}</SubTotal><ImpuestoNeto>{$tax}</ImpuestoNeto><MontoTotalLinea>{$total}</MontoTotalLinea></LineaDetalle>
          </DetalleServicio>
          <ResumenFactura><CodigoTipoMoneda><CodigoMoneda>{$currency}</CodigoMoneda></CodigoTipoMoneda><TotalComprobante>{$total}</TotalComprobante></ResumenFactura>
          <Otros><OtroTexto codigo="Observaciones">{$note}</OtroTexto></Otros>
        </{$root}>
        XML;
    }
}
