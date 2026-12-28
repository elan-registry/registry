<?php /* UserSpice AI Prompt — protected from HTTP access. Markdown content below. */ __halt_compiler(); ?>

# ElanRegistry — Database Context

Two authoritative sources together give the complete picture. Use both.

---

## DB Explainer: live schema authority

**DB Explainer** is an optional UserSpice plugin for development. It exports the live
database schema — table names, column names, types, lengths, and the relationships
you've annotated in its UI. Git does not track it and it is not deployed, so a
checkout can lack `usersc/plugins/db_explainer/`. Then use `DATABASE.md` and
`database/migrations/`.

When the plugin is installed, before starting any task that touches the database schema:

1. Open the DB Explainer admin page in your browser.
2. Select the ElanRegistry database and export as JSON.
3. Paste the JSON into the conversation before asking database-related questions.

The export is authoritative for column names and types. `docs/development/DATABASE.md`
does not automatically update when migrations run, so when the two disagree, the
DB Explainer export wins.

---

## DATABASE.md: relationships and business meaning

`docs/development/DATABASE.md` explains things the raw schema cannot:

- Which tables are related and why (business logic, not just FK constraints)
- Naming conventions and terminology (e.g., why `user_id` in `cars` maps to the owner)
- Audit trail design (how triggers and application code write `cars_hist`)
- What columns mean in domain terms (e.g., what the `series`, `variant`, and `type` values are)

Read the DB Explainer export (when installed) for structure; read `DATABASE.md` for meaning.

---

## ElanRegistry tables (beyond generic UserSpice)

The shipped `where_to_look` prompt lists the core UserSpice tables (`users`, `permissions`,
`permission_page_matches`, etc.). ElanRegistry adds:

| Table | Purpose |
|---|---|
| `cars` | Primary car registry records |
| `cars_hist` | Audit trail — written by DB triggers and by `CarRepository` |
| `elan_factory_info` | Factory build data (chassis suffix lookup) |
| `car_models` | Lotus Elan model definitions and year ranges |
| `car_transfer_requests` | Ownership transfer requests and history |
| `profiles` | ElanRegistry owner profile data (extends UserSpice `users`) |
| `plg_db_explainer_*` | DB Explainer plugin tables, only where the plugin is installed (schema metadata, not registry data) |

---

## Key constraints and conventions

**`cars_hist`: do not repeat the trigger's work.**
Every `INSERT`/`UPDATE`/`DELETE` on `cars` fires a trigger that logs the change.
Application code writes `cars_hist` only through `CarRepository::insertHistory()`
(an event row) and `CarRepository::transferHistory()` (a car merge moves the rows
to the surviving car).

**All writes use parameterized queries via `$db`.** Never concatenate user input into SQL.
The `Car` class handles all car mutations — use it rather than writing raw SQL for car records.

**MySQL 8.0+ is required.** The schema uses features (window functions, generated columns,
JSON functions) not available in MySQL 5.7.

**Integer columns return as strings in some PHP/MySQL configurations.** With
`declare(strict_types=1)`, always cast: `$id = (int)$row->id` or `$id = dbInt($row, 'id')`.

---

## Common query patterns

```php
// Load a car (prefer the Car class over raw SQL)
$car = new Car($carId);   // a missing car does not throw; check $car->exists()

// Raw query when you need something the Car class doesn't expose
$row = $db->query(
    'SELECT c.*, u.fname, u.lname FROM cars c JOIN users u ON u.id = c.user_id WHERE c.id = ?',
    [$carId]
)->first();

// Listing cars (use CarView for display)
$cars = $db->query('SELECT * FROM cars WHERE user_id = ? ORDER BY id DESC', [$userId])->results();

// Always cast IDs from DB results
$carId  = (int)$row->id;
$userId = dbInt($row, 'user_id');   // throws if value is missing or non-numeric
```

---

## Migrations and schema changes

Schema changes are Phinx migrations in `database/migrations/`. See
`database/migrations/README.md`. Do not write a fix script for a schema change.
If DB Explainer is installed, after a migration re-export from it and update any
affected annotations so the export stays accurate.

See `docs/development/DATABASE.md` for the full schema narrative and
`database/migrations/README.md` for migration conventions.
