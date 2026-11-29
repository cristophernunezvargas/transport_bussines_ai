# ADR 0005 — A trip is one run; its money is a list of charges

**Status:** Accepted (owner, 2026-11-28).

## Context

One truck run often carries several jobs: it delivers to schools, then loads
cardboard, then delivers to delegations; or carries coffee plus coils or
pallets. The jobs vary every time, may belong to one customer or several, and
each one is billed separately. The old model allowed one price and one customer
per trip, so the only options were to lose the customer detail or to record two
trips — counting the run's km twice (which also advances the odometer estimate
and the maintenance alerts too fast, ADR 0002).

Owner's answers: no run lasts more than a day; every job is billed on its own;
the km of a combined run can be estimated; analysis by cargo type is not
needed.

## Decision

1. A **trip** is one run of a truck within a day, from leaving the base until it
   is back: truck, driver, date, main route and estimated km **including the
   return**. Km are counted once. Two departures in a day are two trips.
2. Each billed job is a **charge** (`trip_charges`): `customer_id` (required by
   the form), `amount`, optional free-text `description`. A customer may appear
   several times on one trip. There is no cargo-type catalogue.
3. `trips.price` remains, computed by the system as the sum of the charges, so
   fleet revenue, the dashboard, PDFs and per-truck figures are unchanged.
4. For profitability by customer, a trip's allocated cost is split among its
   customers **in proportion to what each pays**. Km are not split.
5. Every distance is an estimate, including one adjusted by hand.
6. Rate agreements are no longer chosen on the trip form (one agreement could
   name only one customer). `trips.rate_agreement_id` stays for old rows.

## Consequences

- Customers who share a run show the same margin on it: the data can compare
  which customers sit on more or less profitable runs, not what each stop cost.
- Charges created by the backfill for old trips may have no customer
  (`customer_id` is nullable only for them); they show as "Sin cliente
  asignado". Editing such a trip does not force a customer onto the old line.
- Customers with charges cannot be deleted.
- A run already recorded as two trips cannot be detected; the owner merges the
  charges into one and deletes the other.

## Migration and rollback

`2026_11_28_203911_create_trip_charges_table` creates the table and gives every
priced trip one charge (customer from its rate agreement, else its invoice). It
does not modify `trips`. Back up the database before deploying it.

Production prohibits destructive migration commands, so roll back by reverting
the code: the old code ignores the extra table and every trip still has its
total price. If trips are edited with the old code and this change is applied
again, their charges must be reviewed.

## Alternatives considered

| Option | Why not |
|---|---|
| One trip per job | Counts the run's km once per job; distorts cost per km, route figures and maintenance alerts |
| Return load carries no cost | With such varied combinations there is not always a clear outbound and return leg |
| Split cost by load weight | Needs kilos or units captured on every trip; billing already follows the load |
| Km per job | More capture work than the precision is worth today |
