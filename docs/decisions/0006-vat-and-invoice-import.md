# ADR 0006 — VAT is not income; charges can be loaded from electronic invoices

**Status:** Accepted (owner, 2026-11-28).

## Context

The owner types, and had typed, what each job is billed **with VAT** (13%), and
the system counted all of it as income, inflating profit and margin. The data
for each charge already exists in the company's electronic invoices, so keying
it again is double work. Invoices are still issued in a separate system.

## Decision

1. `trip_charges.amount` is what is billed, VAT included (what the person
   types); `trip_charges.tax` is the VAT inside it. **`trips.price` is the sum
   of `amount − tax`** — income everywhere (dashboard, PDFs, per-truck and
   per-route/customer profitability) is without VAT.
2. A charge typed by hand carries the flat 13%. An imported charge carries the
   VAT stated by the invoice, kept for as long as its amount isn't edited.
3. **"Importar facturas"** reads the company's `FacturaElectronica` XML files,
   pre-fills each charge, lets the person assign date, truck, driver, route and
   km (or load an optional JSON plan that pre-fills them), shows what will be
   created, and imports all or nothing. It never issues or edits invoices, does
   not store the XML, and does not write to the `invoices` tables.
4. The service date comes only from the invoice's free-text note ("realizado el
   día … de …"). Without it the person must choose; the issue date is never
   assumed (all of a week's invoices may be issued on a later day).
5. One invoice line is one charge, and may be split into parts across several
   trips (one invoice for several trucks, or for runs on several days). The
   parts must add up to the line; VAT is split in proportion.
6. `(invoice_key, invoice_line, invoice_part)` is unique and an already
   imported line is refused.
7. Credit notes and non-colón invoices are refused for manual review. With
   `INVOICE_ISSUER_TAX_ID` set, invoices issued by anyone else (e.g. suppliers)
   are refused so they can't become income.

## Consequences

- Reported income and profit fall by the VAT (about 11.5% of billed amounts).
- Trips whose old price did **not** include VAT would be understated; the owner
  confirmed all of them did.
- The older `invoice_trip` link allows one invoice per trip and is not used by
  the import.
- A transport billed once but made over several days is recorded as one trip per
  day, each with its part of the charge (ADR 0005: a trip never spans days).
- A truck hired from a third party is registered as a vehicle, and what is paid
  to its owner must be recorded as a truck expense, or its trips look like
  almost pure profit.

## Migration and rollback

`2026_11_28_213213_add_vat_and_invoice_reference_to_trip_charges_table` adds
`tax` and the invoice columns, takes 13% out of existing charges and rewrites
`trips.price` for trips that have charges. **It changes existing data: back up
first.** `amount` is never modified, so its `down()` restores the previous
prices exactly. Production prohibits destructive migration commands, so rolling
back there means a new migration that restores `trips.price = sum(amount)`;
reverting the code alone is not enough.
