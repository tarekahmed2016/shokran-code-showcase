# Shokran POS · Inventory ledger

A PHP and Laravel code sample from Shokran POS. The example follows the first stock movement for a product in a warehouse. What happens if two requests try to create the same balance? What happens if a later adjustment would take that balance below zero?

## Follow a stock movement

1. [InventoryLedger.php](app/Services/Inventory/InventoryLedger.php) — Start with `opening()` or `adjust()`. The shared `record()` method validates the movement and writes the movement and balance in one transaction.
2. [Quantity.php](app/Catalog/Quantity.php) — The ledger uses BCMath and four decimal places. For example, issuing five units against four produces `-1.0000`. The adjustment path rejects that result before writing a movement.
3. [CatalogInventoryTest.php](tests/Feature/Catalog/CatalogInventoryTest.php) — Two feature tests check how the ledger handles a competing insert and an opening balance posted after an adjustment.

## When two requests create the first balance

The application requires a unique key on `(product_id, warehouse_id)`. Inside the transaction, `acquireBalance()` tries to lock the matching row. If the row is missing, it attempts to create one. A duplicate-key exception sends the method back to look for the row created by the competing request. The loop is bounded to two attempts.

The first test simulates the conflict by inserting a row and raising the duplicate-key exception. It checks the recovery path without running two database sessions. A separate test with concurrent connections would be needed to verify database-specific lock behavior.

| Scenario | Expected result |
| --- | --- |
| Competing insert during an opening of 4 units | One balance row. Both the balance and movement total equal 4.0000. |
| Issue 5 units from that balance | A quantity validation error. The balance stays at 4.0000. |
| Open stock after a prior adjustment in warehouse A | The opening fails in A. The same product can still be opened in warehouse B. |

## Run the arithmetic checks

With PHP 8.3 or later and the BCMath extension enabled, run this command from the repository root.

```sh
php tests/quantity-check.php
```

The standalone script exercises seven arithmetic cases and two invalid factors without a database or Composer dependencies. It was added for this sample.

## Scope

The ledger, quantity helper and feature tests are excerpts from the Laravel 13 application. Unrelated methods and unused imports were removed. The feature tests depend on the private application's models, test harness, database schema, and batch and serial services. Only the arithmetic checks run independently.
