<?php

declare(strict_types=1);

/**
 * Migration verification — proves database/migrations/ ≡ nabilet_core_spec/migrations.sql.
 *
 * Usage:
 *     php tools/verify-migrations.php
 *
 * WHY THIS EXISTS
 *   The Laravel migrations are GENERATED (tools/gen-migrations.py) from a MySQL
 *   instance loaded with the spec bundle. Generation is mechanical, so the failure
 *   mode is not "wrong by design" but "silently drifted" — a table skipped, a
 *   foreign key mapped to the wrong ON DELETE, a CHECK lost. Nothing in the
 *   migration set would notice.
 *
 *   So this tool does not merely run the migrations. It runs them, records what
 *   they declare, parses the spec SQL independently, and diffs the two.
 *
 * HOW
 *   1. Execute every migration through the Laravel stubs. Real code, real call
 *      chains — a missing Blueprint method or a Schema::table() on a table that
 *      does not exist yet is a hard failure here.
 *   2. Parse nabilet_core_spec/migrations.sql into the same shape (tables, columns,
 *      column defaults, indexes, foreign keys, CHECK constraints, triggers).
 *   3. Diff the Core schema strictly, then compare application-owned extensions against
 *      an exact, reasoned allowlist. Any unlisted/missing difference is a failure.
 *      This distinction is necessary because the repository intentionally carries
 *      application migrations beyond the standalone Core bundle; the allowlist is a
 *      ratchet and never suppresses an unreviewed column/table/index.
 *
 * WHY COLUMN DEFAULTS ARE COMPARED
 *   They were not, and that blind spot let a real defect through: gen-migrations.py
 *   read information_schema.COLUMN_DEFAULT (which reports `active`, unquoted) but only
 *   recognised the quoted `'active'` form, so it dropped every string default in the
 *   schema — 44 columns across 36 tables. Column NAMES still matched, so this tool was
 *   green while `users.status` (NOT NULL, default in the spec) had none, and every
 *   registration failed with MySQL 1364. Names are not enough: a default is part of the
 *   column's contract, and the schema is not equivalent without it.
 *
 * WHAT IT CANNOT PROVE
 *   - That the SQL executes on MySQL. This sandbox has no pdo_sqlite and cannot
 *     reach mysqld. The authoritative execution test is applying migrations.sql
 *     to MySQL 8.4 — already done, and the source of the input dumps.
 *   - Column TYPE equivalence (VARCHAR(255) vs string(255)). Only NAMES and DEFAULTS
 *     are compared; types were transcribed from information_schema and are checked
 *     there, not re-checked here.
 */

require __DIR__ . '/laravel-stub.php';

use Illuminate\Database\Schema\Schema;

class_alias(Schema::class, 'Illuminate\Support\Facades\Schema');

/**
 * Columns that application migrations add on top of the NABILET Core spec.
 * These are framework-layer extensions with no spec definition, so they are
 * permitted to exist in the migration set; they are excluded from the column and
 * default diffs below.
 *
 * Ratchet: may only shrink. If a column below becomes part of the core spec,
 * remove it here and the column/defaults checks will then require it.
 *
 * @var list<string>  "table.column"
 */
const APP_OWNED_COLUMNS = [
    'users.remember_token', // Laravel auth (add_remember_token)
];

/*
 * REMOVED RATCHETS — do not reintroduce these as constants.
 *
 * Three constants used to sit here: APP_ONLY_TABLES, APP_OWNED_INDEXES and
 * KNOWN_SPEC_INDEX_DIVERGENCES. None of them was read anywhere — every check
 * goes through $knownExtensions below — so adding an entry to them changed
 * nothing while looking authoritative, which is worse than having no list at
 * all. Their content is folded into $knownExtensions (the one list that IS
 * enforced) and into the comments there.
 *
 * The spec divergences they described are closed too: the buggy
 * `carts.uq_carts_token_session_status` and `offline_bundles.uq_offline_bundles_hash`
 * now appear in the spec bundle in their corrected form.
 */

/**
 * Strip the entries of `table.<thing>` that belong to $table from a qualified list.
 *
 * @param list<string> $qualified  "table.column" / "table.index"
 * @return list<string>            the bare names for $table
 */
function ownEntries(array $qualified, string $table): array
{
    $out = [];
    $prefix = $table . '.';

    foreach ($qualified as $entry) {
        if (str_starts_with($entry, $prefix)) {
            $out[] = substr($entry, strlen($prefix));
        }
    }

    return $out;
}

$root = dirname(__DIR__);
$specFile = $root . '/nabilet_core_spec/migrations.sql';
$migrationDir = $root . '/database/migrations';

$passed = 0;
$failed = 0;
$failures = [];

function check(string $label, callable $assertion): void
{
    global $passed, $failed, $failures;

    try {
        $assertion();
        $passed++;
        printf("  \u{2713} %s\n", $label);
    } catch (Throwable $e) {
        $failed++;
        $failures[] = $label . ' — ' . $e->getMessage();
        printf("  \u{2717} %s\n      %s\n", $label, $e->getMessage());
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

/** @param list<string> $a */
function diffReport(array $missing, array $extra, string $what): string
{
    $parts = [];

    if ($missing !== []) {
        $parts[] = 'missing from migrations: ' . implode(', ', $missing);
    }

    if ($extra !== []) {
        $parts[] = 'not in spec: ' . implode(', ', $extra);
    }

    return $what . ' — ' . implode('; ', $parts);
}

/**
 * One canonical spelling for a DEFAULT, from either side.
 *
 * The two sources say the same thing in different dialects:
 *
 *   spec SQL                    recorded from the migration
 *   --------------------------  -------------------------------------
 *   DEFAULT 'active'            'active'        (stub quotes strings)
 *   DEFAULT 0.00                0               (PHP casts the literal to float)
 *   DEFAULT CURRENT_TIMESTAMP   CURRENT_TIMESTAMP
 *   DEFAULT NULL                hasDefault = false
 *
 * Comparing the raw text would report every one of those as drift, so both sides are
 * folded into the value itself: `s:` for a string, `n:` for a number (compared as a
 * float, so 0.00 ≡ 0), `ts:` for a current-timestamp, and null for "no default".
 * A NULL default and an absent default are the same thing here, deliberately — the
 * schema cannot tell them apart and neither should the diff.
 */
function normalizeDefault(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }

    $raw = trim($raw);

    if ($raw === '') {
        return null;
    }

    if (preg_match("/^'(.*)'$/s", $raw, $m)) {
        return 's:' . str_replace("''", "'", $m[1]);
    }

    if (strcasecmp($raw, 'NULL') === 0) {
        return null;
    }

    if (preg_match('/^(?:CURRENT_TIMESTAMP(?:\(\d*\))?|NOW\(\))$/i', $raw)) {
        return 'ts:CURRENT_TIMESTAMP';
    }

    if (is_numeric($raw)) {
        return 'n:' . (string) (float) $raw;
    }

    return 'x:' . $raw;
}

// ─────────────────────────────────────────────────────────────────────────────
echo "\nNABILET Core — migration verification\n";
echo str_repeat('─', 74), "\n";
echo "\n  spec:        nabilet_core_spec/migrations.sql\n";
echo "  migrations:  database/migrations/\n";

// ── 1. Execute the migrations ────────────────────────────────────────────────
$files = glob($migrationDir . '/*.php') ?: [];
sort($files);

assertTrue($files !== [], 'No migration files found in ' . $migrationDir);

echo "\n[1] Executing migrations\n";

foreach ($files as $file) {
    $migration = require $file;

    if (! $migration instanceof Illuminate\Database\Migrations\Migration) {
        throw new RuntimeException('Not a Migration instance: ' . basename($file));
    }

    $migration->up();
    printf("  \u{2713} %s\n", basename($file, '.php'));
}

$recorder = Schema::recorder();
$tables = $recorder->tables;
$rawStatements = Schema::rawStatements()->statements;

// Indexes created with raw DDL are invisible to Blueprint, yet the spec declares
// them — and several migrations legitimately reach for raw DDL where Blueprint
// cannot express the syntax (an index prefix length, e.g. `source(512)`, or a
// driver-specific form). Without this, the index diff below reports drift that
// is not there: it flagged `heatmap_events.idx_heatmap_page_time` (a raw
// CREATE INDEX) and, once `redirects.uq_redirect_source` moved to a raw
// ALTER TABLE to keep its prefix length, that one too. Fold the raw index DDL
// back into the recorded tables so the diff sees the schema that is actually
// declared.
foreach ($rawStatements as $rawSql) {
    if (preg_match('/ALTER\s+TABLE\s+`?(\w+)`?\s+ADD\s+COLUMN\s+`?(\w+)`?\s+(\w+)(?:\((\d+)\))?/i', $rawSql, $rm)) {
        if (isset($tables[$rm[1]])) {
            $columnExists = false;
            foreach ($tables[$rm[1]]->columns as $column) {
                if ($column->name === $rm[2]) {
                    $columnExists = true;
                    break;
                }
            }

            if (!$columnExists) {
                $type = strtolower($rm[3]) === 'varchar' ? 'string' : strtolower($rm[3]);
                $length = isset($rm[4]) && $rm[4] !== '' ? (int) $rm[4] : null;
                $tables[$rm[1]]->columns[] = new Illuminate\Database\Schema\ColumnDefinition($type, $rm[2], $length);
            }
        }

        continue;
    }

    if (preg_match('/CREATE\s+(?:UNIQUE\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s+ON\s+`?(\w+)`?/i', $rawSql, $rm)) {
        if (isset($tables[$rm[2]])) {
            $tables[$rm[2]]->indexes[] = ['columns' => [], 'type' => 'index', 'name' => $rm[1]];
        }

        continue;
    }

    if (preg_match('/ALTER\s+TABLE\s+`?(\w+)`?\s+ADD\s+(?:UNIQUE\s+)?(?:KEY|INDEX)\s+`?(\w+)`?/i', $rawSql, $rm)) {
        if (isset($tables[$rm[1]])) {
            $tables[$rm[1]]->indexes[] = ['columns' => [], 'type' => 'index', 'name' => $rm[2]];
        }

        continue;
    }

    if (preg_match('/ALTER\s+TABLE\s+`?(\w+)`?\s+DROP\s+INDEX\s+`?(\w+)`?/i', $rawSql, $rm)) {
        if (isset($tables[$rm[1]])) {
            $tables[$rm[1]]->indexes = array_values(array_filter(
                $tables[$rm[1]]->indexes,
                static fn (array $index): bool => ($index['name'] ?? null) !== $rm[2],
            ));
        }

        continue;
    }

    // NOTE — why raw `ALTER … SET DEFAULT` is deliberately NOT folded in here.
    //
    // 2026_10_05_000100_restore_spec_column_defaults.php exists to repair installs
    // built before the generator fix, and it sets all 85 spec defaults through raw
    // DDL. Folding it in — the way raw index DDL is folded above — would make the
    // defaults diff below vacuous: delete `->default('active')` from the identity
    // migration and the check would still pass, because the repair would cover it.
    // Verified: it does exactly that. The two cases are not alike — an index created
    // by raw DDL has no other declaration anywhere, whereas a column default is
    // declared by the CREATE TABLE migration that owns the column. So the diff
    // compares the spec against the *generated* migrations, which is where the bug
    // was and where a regeneration could reintroduce it. The repair migration is a
    // one-off static transcription; what it produces is confirmed by applying it.
}

printf("\n  %d migrations, %d tables declared, %d raw SQL statements\n",
    count($files), count($tables), count($rawStatements));

// ── 2. Parse the spec ────────────────────────────────────────────────────────
echo "\n[2] Parsing the spec bundle\n";

$specSql = file_get_contents($specFile);
assertTrue($specSql !== false, 'Cannot read ' . $specFile);

$spec = [
    'tables' => [],   // name => ['columns' => [...], 'indexes' => [...]]
    'fks' => [],      // name => "table.column -> ref(col) ON DELETE X"
    'checks' => [],   // name => true
    'triggers' => [], // name => true
];

// Tables: from "CREATE TABLE [IF NOT EXISTS] x (" to the closing ") ENGINE..."
preg_match_all(
    '/CREATE TABLE (?:IF NOT EXISTS )?`?(\w+)`?\s*\((.*?)\)\s*ENGINE=/si',
    $specSql,
    $matches,
    PREG_SET_ORDER
);

foreach ($matches as $m) {
    $table = $m[1];
    $body = $m[2];
    $columns = [];
    $indexes = [];
    $defaults = [];

    foreach (explode("\n", $body) as $line) {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '--')) {
            continue;
        }

        if (preg_match('/^(?:UNIQUE\s+KEY|KEY|INDEX)\s+`?(\w+)`?\s*\(/i', $line, $im)) {
            $indexes[] = $im[1];

            continue;
        }

        // CONSTRAINT <name> FOREIGN KEY (col) REFERENCES tbl(col) ON DELETE X
        if (preg_match(
            '/^CONSTRAINT\s+`?(\w+)`?\s+FOREIGN KEY\s*\(`?(\w+)`?\)\s*REFERENCES\s+`?(\w+)`?\s*\(\s*`?(\w+)`?\s*\)(?:\s*ON DELETE\s+(CASCADE|RESTRICT|SET NULL|NO ACTION))?/i',
            $line,
            $fm
        )) {
            $spec['fks'][$fm[1]] = sprintf(
                '%s.%s -> %s(%s) ON DELETE %s',
                $table,
                $fm[2],
                $fm[3],
                $fm[4],
                strtoupper($fm[5] ?? 'NO ACTION')
            );

            continue;
        }

        // \s, not \b: without it this also matched the columns `checksum` and
        // `checkin_device_id`, silently dropping them from the spec side and
        // reporting the (correct) migration as drifted.
        if (preg_match('/^(PRIMARY\s+KEY|CONSTRAINT|CHECK\s)/i', $line)) {
            continue;
        }

        // A plain column definition: first token is the column name.
        if (preg_match('/^`?(\w+)`?\s+/', $line, $cm)) {
            $columns[] = $cm[1];

            // DEFAULT <literal>: a quoted string, a number, or a bare keyword such
            // as CURRENT_TIMESTAMP. Captured as written — `normalizeDefault()`
            // folds it against what the migration recorded. Bounded so that an
            // `ON UPDATE` clause or a trailing comment is not swept in.
            if (preg_match(
                "/\bDEFAULT\s+('(?:[^']*)'|[\w()]+|-?\d+(?:\.\d+)?)/i",
                $line,
                $dm
            )) {
                $defaults[$cm[1]] = $dm[1];
            }
        }
    }

    $spec['tables'][$table] = [
        'columns' => $columns,
        'indexes' => $indexes,
        'defaults' => $defaults,
    ];
}

// ALTER TABLE carries three things the CREATE blocks do not: columns added by the
// TZ-gap closure (010), keys added alongside them, and every CHECK constraint.
// A CHECK body may span lines and contain commas, so clauses are matched
// individually rather than by splitting on commas.
preg_match_all('/ALTER TABLE\s+`?(\w+)`?\s+(.*?);\s*(?:\n|$)/si', $specSql, $alters, PREG_SET_ORDER);

foreach ($alters as $alter) {
    $table = $alter[1];
    $body = $alter[2];

    foreach (['ADD COLUMN', 'ADD KEY', 'ADD INDEX', 'ADD UNIQUE KEY'] as $prefix) {
        if (preg_match_all('/' . $prefix . '\s+`?(\w+)`?/i', $body, $am)) {
            foreach ($am[1] as $name) {
                if ($prefix === 'ADD COLUMN') {
                    $spec['tables'][$table]['columns'][] = $name;
                } else {
                    $spec['tables'][$table]['indexes'][] = $name;
                }
            }
        }
    }

    // A DEFAULT on an ADD COLUMN is part of that column's contract too. None of the
    // current bundle has one, but the CREATE TABLE path checks for it and a column
    // added by ALTER would otherwise be the single place the diff looked away.
    if (preg_match_all(
        "/ADD\s+COLUMN\s+`?(\w+)`?\s+[^,;]*?\bDEFAULT\s+('(?:[^']*)'|[\w()]+|-?\d+(?:\.\d+)?)/i",
        $body,
        $dm,
        PREG_SET_ORDER
    )) {
        foreach ($dm as $d) {
            $spec['tables'][$table]['defaults'][$d[1]] = $d[2];
        }
    }

    // ADD CONSTRAINT <name> FOREIGN KEY (col) REFERENCES tbl(col) ON DELETE X
    if (preg_match_all(
        '/ADD\s+CONSTRAINT\s+`?(\w+)`?\s+FOREIGN KEY\s*\(`?(\w+)`?\)\s*REFERENCES\s+`?(\w+)`?\s*\(\s*`?(\w+)`?\s*\)(?:\s*ON DELETE\s+(CASCADE|RESTRICT|SET NULL|NO ACTION))?/i',
        $body,
        $fm,
        PREG_SET_ORDER
    )) {
        foreach ($fm as $f) {
            $spec['fks'][$f[1]] = sprintf(
                '%s.%s -> %s(%s) ON DELETE %s',
                $table,
                $f[2],
                $f[3],
                $f[4],
                strtoupper($f[5] ?? 'NO ACTION')
            );
        }
    }

    // DROP CONSTRAINT <name> — 010 widens ck_tickets_status, so the last
    // definition of a name is the one that survives.
    if (preg_match_all('/DROP\s+CONSTRAINT\s+`?(\w+)`?/i', $body, $dm)) {
        foreach ($dm[1] as $name) {
            unset($spec['fks'][$name], $spec['checks'][$name]);
        }
    }
}

// CHECK constraints: matched over the whole file because bodies span lines.
preg_match_all('/(?:ADD\s+)?CONSTRAINT\s+`?(\w+)`?\s+CHECK\s*\(/i', $specSql, $cm);
foreach ($cm[1] as $name) {
    $spec['checks'][$name] = true;
}

// Триггеры: CREATE ставит имя, DROP снимает. Бандл заменяет устаревший
// `trg_schema_version_immutable` (секция 009) тройкой стражей жизненного
// цикла (секция 024) — снимаются и ставятся в одном файле, поэтому важен
// ПОСЛЕДНИЙ оператор по каждому имени, как у CHECK-констрейнтов выше.
preg_match_all('/(CREATE|DROP)\s+TRIGGER\s+(?:IF\s+EXISTS\s+)?`?(\w+)`?/i', $specSql, $tm, PREG_SET_ORDER);
foreach ($tm as $t) {
    if (strcasecmp($t[1], 'CREATE') === 0) {
        $spec['triggers'][$t[2]] = true;
    } else {
        unset($spec['triggers'][$t[2]]);
    }
}

printf("  spec: %d tables, %d foreign keys, %d CHECK constraints, %d trigger(s)\n",
    count($spec['tables']), count($spec['fks']), count($spec['checks']), count($spec['triggers']));

// ── 3. Structural checks on what the migrations declared ─────────────────────
echo "\n[3] Structure\n";

check('every foreign key points at a table that exists', function () use ($tables, $recorder): void {
    $problems = [];

    foreach ($tables as $name => $blueprint) {
        foreach ($blueprint->foreignKeys as $fk) {
            if ($fk->table !== '' && ! isset($tables[$fk->table])) {
                $problems[] = sprintf('%s.%s -> %s (missing)', $name, $fk->column, $fk->table);
            }
        }
    }

    foreach ($recorder->addedForeignKeys as $table => $fks) {
        foreach ($fks as $fk) {
            if (! isset($tables[$fk->table])) {
                $problems[] = sprintf('%s.%s -> %s (missing, deferred)', $table, $fk->column, $fk->table);
            }
        }
    }

    assertTrue($problems === [], "Unresolved foreign keys:\n      " . implode("\n      ", $problems));
});

check('every foreign key column is itself declared on the table', function () use ($tables, $recorder): void {
    $problems = [];

    foreach ($tables as $name => $blueprint) {
        $columns = array_map(static fn ($c): string => $c->name, $blueprint->columns);
        $fks = $blueprint->foreignKeys;

        foreach ($recorder->addedForeignKeys[$name] ?? [] as $fk) {
            $fks[] = $fk;
        }

        foreach ($fks as $fk) {
            if (! in_array($fk->column, $columns, true)) {
                $problems[] = sprintf('%s.%s has a FK but no column declaration', $name, $fk->column);
            }
        }
    }

    assertTrue($problems === [], implode("\n      ", $problems));
});

check('every index column exists on its table', function () use ($tables): void {
    $problems = [];

    foreach ($tables as $name => $blueprint) {
        $columns = array_map(static fn ($c): string => $c->name, $blueprint->columns);
        $indexes = $blueprint->indexes;

        foreach ($blueprint->columns as $col) {
            foreach ($col->indexes as $idx) {
                $indexes[] = ['columns' => [$col->name]];
            }
        }

        foreach ($indexes as $index) {
            foreach ($index['columns'] as $column) {
                if (! in_array($column, $columns, true)) {
                    $problems[] = sprintf('%s: index on unknown column \"%s\"', $name, $column);
                }
            }
        }
    }

    assertTrue($problems === [], implode("\n      ", $problems));
});

check('no index name is used twice', function () use ($tables): void {
    $seen = [];
    $problems = [];

    foreach ($tables as $name => $blueprint) {
        $names = [];

        foreach ($blueprint->indexes as $index) {
            $names[] = $index['name'] ?? ('auto:' . $name . ':' . implode('_', $index['columns']));
        }

        foreach ($blueprint->columns as $col) {
            foreach ($col->indexes as $idx) {
                $names[] = $idx['name'] ?? ('auto:' . $name . ':' . $col->name);
            }
        }

        foreach ($names as $indexName) {
            if (str_starts_with((string) $indexName, 'auto:')) {
                continue;
            }

            if (isset($seen[$indexName])) {
                $problems[] = sprintf('"%s" used by both %s and %s', $indexName, $seen[$indexName], $name);
            }

            $seen[$indexName] = $name;
        }
    }

    assertTrue($problems === [], implode("\n      ", $problems));
});

// ── 4. The diff that matters: migrations vs spec ─────────────────────────────
echo "\n[4] Migrations vs spec\n";

/**
 * Exact, reviewed application extensions that intentionally sit outside the Core spec.
 * This is a ratchet, not a broad ignore list: every expected difference is named,
 * and any additional/missing difference still fails the gate.
 *
 * What is left here is FRAMEWORK PLUMBING only. The product-domain extensions
 * (event dates and content, Yandex.Metrika settings, storefront settings, the
 * reminder log, cart currency/total, hall details, seat price, hall schema
 * revision and the single-live-version indexes) now live in the spec bundle
 * itself, as `nabilet_core_spec/migrations/012_application_domain.sql`. The spec
 * is the source of truth, so they belong there and no longer need tolerating.
 *
 * Still app-only, deliberately:
 *   - `personal_access_tokens` (2026_09_24_083529) — Sanctum's own table;
 *   - `jobs` / `failed_jobs` (2026_10_07_000500) — the Laravel database queue
 *     that transactional mail and outbound webhooks are dispatched onto;
 *   - `web_sessions` (2026_10_12_000600) — Laravel's HTTP session store. The
 *     schema's `sessions` table is the domain event-sessions table, so the session
 *     driver uses this dedicated table instead;
 *   - `users.remember_token` (2026_09_22_001300) — Laravel auth.
 * These are owned by the framework, which may migrate them itself; promising a
 * stable Core contract for them would be a promise this project cannot keep.
 *
 * v1.5.0 добавляет второй вид ожидаемых расхождений — упрощение домена:
 *   - `halls`, `tickets`, `ticket_scans` физически удалены, вместо них VIEW над
 *     `venues` / `order_items` / `order_item_scans` (2026_11_18_0006/0008);
 *   - FK на эти таблицы сняты (MySQL не разрешает FK на VIEW);
 *   - площадка владеет схемой (`venues.hall_name`, `hall_schema_versions.venue_id`),
 *     событие владеет датой (`events.starts_at`, `venue_id`, `primary_session_id`…),
 *     заказ владеет билетом (`order_items.qr_token_hash`, `ticket_status`…),
 *     сканирования переехали в отдельную таблицу `order_item_scans`.
 * Core-спект остаётся контрактом ядра; приложение осознанно ушло дальше, поэтому
 * все эти отличия названы поимённо и проверяются self-ratcheting: исчезновение любого
 * из них всё равно ломает гейт, пока строка не удалена отсюда.
 */
$knownExtensions = [
    'tables' => [
        'personal_access_tokens', // Laravel Sanctum (create_personal_access_tokens_table)
        'failed_jobs',            // очередь Laravel (create_queue_tables)
        'jobs',                   // очередь Laravel: транзакционная почта и исходящие вебхуки
        'cache',                  // хранилище кеша/rate-limit'ера Laravel (2026_09_19_000000).
                                  // Дефолт проекта — `CACHE_STORE=file`, но `CACHE_STORE=database`
                                  // — поддерживаемый режим (мастер установки, ALLOW-флаг),
                                  // и без этих таблиц `throttle` на первом же раскладе падал
                                  // `1146 Base table or view not found` (найдено 2026-11-04)
        'cache_locks',            // сегмент блокировок кеша выше
        'web_sessions',           // HTTP-сессии Laravel (storefront/admin SPA); config/session.php
                                  // шёл в `sessions`, но это доменная таблица сеансов событий
        'social_accounts',        // соц-вход (модуль Auth): привязка user → (provider, provider_user_id).
                                  // Спека соц-вход не описывает вовсе; `users` при этом уже допускает
                                  // NULL в email/password — это и был заложенный запас под такой вход
        'order_item_scans',       // 1.5.0: сканирования билета хранятся в позиции заказа
        'kiosk_devices',          // 1.6.0: реестр информационных киосков (устройства)
        'kiosk_sales',            // 1.6.0: продажи киосков с идемпотентностью по (устройство, sale)
        'agent_actions',          // 1.7.0: двухфазные действия ИИ-агента и их аудит
        'media_folders',          // 1.7.5: виртуальные папки медиатеки (без каталогов на диске)
        'system_updates',         // self-update: журнал обновлений приложения (системная таблица, не арендаторская)
        'oauth_clients',          // 1.17.0: OAuth 2.1 клиенты MCP (CIMD/DCR/предрегистрация)
        'oauth_authorization_codes', // 1.17.0: одноразовые authorization code (PKCE S256)
        'oauth_access_tokens',    // 1.17.0: access/refresh токены MCP, только хэши
        'oauth_consents',         // 1.17.0: согласия владельца на scopes
        'oauth_audit',            // 1.17.0: журнал решений OAuth (без секретов)
        'oauth_settings',         // 1.17.2: переключатели CIMD/DCR из админки
        'agent_settings',         // 1.17.5: переключатели ИИ-агента (диагностический MCP)
        'mcp_request_logs',       // 1.17.5: журнал входящих MCP-запросов (без секретов)
        'oauth_authorization_requests', // 1.17.6: серверные OAuth-транзакции согласия
    ],
    // Core-таблицы, заменённые VIEW и физически удалённые миграциями 1.5.0.
    // Запись self-ratcheting: если таблица снова появится в миграциях, actual
    // missing не совпадёт с этим списком и гейт упадёт.
    'tables_missing' => [
        'halls',        // halls → VIEW над venues (2026_11_18_000800)
        'tickets',      // tickets → VIEW над order_items (2026_11_18_000600)
        'ticket_scans', // ticket_scans → VIEW над order_item_scans (2026_11_18_000600)
    ],
    'columns' => [
        'users' => ['remember_token'],
        // 1.5.0: событие владеет датой и площадкой (2026_11_18_000200).
        'events' => [
            'starts_at', 'ends_at', 'timezone', 'venue_id',
            'primary_session_id', 'schema_version_id', 'sales_start_at', 'sales_end_at',
        ],
        // 1.5.0: имя технической строки схемы хранится в площадке (000800).
        // 2026_11_26_000100: поля бывшего halls перенесены на реальную таблицу,
        // чтобы запись не шла в VIEW.
        'venues' => [
            'hall_name', 'capacity', 'width', 'height',
            'exterior_photo_url', 'interior_photo_url',
        ],
        'media_assets' => ['folder_id'], // 1.7.5: виртуальная папка файла
        'hall_schema_versions' => ['venue_id'],
        // 1.5.0: заказ = билет (000300), публичный идентификатор позиции (000400).
        'order_items' => [
            'public_id', 'event_id', 'session_id', 'seat_id', 'standing_zone_id',
            'holder_name', 'ticket_number', 'ticket_index', 'qr_version',
            'qr_token_hash', 'qr_payload', 'ticket_status', 'issued_at', 'used_at',
            'cancelled_at', 'refunded_at', 'expired_at', 'revoked_at', 'revoked_reason',
        ],
    ],
    // Значения по умолчанию для app-only колонок сюда НЕ пишутся: такие колонки
    // перечислены в APP_OWNED_COLUMNS и вычитаются из сравнения до diff-а.
    // Дублирование (было для carts.currency/carts.total_amount) ломало проверку
    // в обе стороны: колонка вычиталась, а ожидалась — и diff никогда не сходился.
    'defaults' => [],
    'indexes' => [
        'events' => ['extra' => ['idx_events_venue_starts']],
        'media_assets' => ['extra' => ['idx_media_assets_folder']],
        'hall_schema_versions' => ['extra' => ['idx_schema_venue_status']],
        'order_items' => ['extra' => [
            'idx_order_items_event_ticket_status',
            'uq_order_items_public_id',
            'uq_order_items_qr_hash',
            'uq_order_items_ticket_number',
        ]],
    ],
    // Внешние ключи app-only таблиц: спека описывает только свои таблицы, поэтому
    // FK внутри таблицы приложения сюда вносится поимённо. Список проверяется на
    // устаревание так же, как INVENTED_FIELDS: исключение, переставшее
    // срабатывать, — это либо забытая миграция, либо лишняя строка, и оба случая
    // должны быть видны, а не тихо разрешены навсегда.
    'foreign_keys' => [
        'fk_social_user', // social_accounts.user_id -> users(id) ON DELETE CASCADE
    ],
    // FK Core, снятые миграциями 1.5.0: целевые таблицы стали VIEW, на которые
    // MySQL не позволяет ссылаться внешним ключам. self-ratcheting: если FK
    // снова появится в миграциях, гейт упадёт.
    'foreign_keys_missing' => [
        'fk_schema_hall',        // hall_schema_versions.hall_id -> halls (снят 000800)
        'fk_sessions_hall',      // sessions.hall_id -> halls (снят 000800)
        'fk_ticket_scans_ticket', // ticket_scans.ticket_id -> tickets (снят 000600)
    ],
];

function assertExactDiff(array $actualMissing, array $actualExtra, array $expectedMissing, array $expectedExtra, string $what): void
{
    sort($actualMissing);
    sort($actualExtra);
    sort($expectedMissing);
    sort($expectedExtra);

    assertTrue(
        $actualMissing === $expectedMissing && $actualExtra === $expectedExtra,
        sprintf(
            '%s differs: observed missing [%s], extra [%s]; expected missing [%s], extra [%s]',
            $what,
            implode(', ', $actualMissing),
            implode(', ', $actualExtra),
            implode(', ', $expectedMissing),
            implode(', ', $expectedExtra),
        )
    );
}

check('Core tables match; only named application tables are additional', function () use ($tables, $spec, $knownExtensions): void {
    $have = array_keys($tables);
    $want = array_keys($spec['tables']);

    assertExactDiff(
        array_values(array_diff($want, $have)),
        array_values(array_diff($have, $want)),
        $knownExtensions['tables_missing'] ?? [],
        $knownExtensions['tables'],
        'table set',
    );
});

check('Core columns match; only named application columns are additional', function () use ($tables, $spec, $knownExtensions): void {
    $problems = [];

    foreach ($spec['tables'] as $name => $definition) {
        if (! isset($tables[$name])) {
            continue; // missing table is reported by the table-set check
        }

        $have = array_map(static fn ($c): string => $c->name, $tables[$name]->columns);
        $want = $definition['columns'];
        $missing = array_values(array_diff($want, $have));
        $extra = array_values(array_diff($have, $want));
        $expectedExtra = $knownExtensions['columns'][$name] ?? [];

        sort($missing);
        sort($extra);
        sort($expectedExtra);

        if ($missing !== [] || $extra !== $expectedExtra) {
            $problems[] = sprintf(
                '%s: missing [%s], extra [%s]; expected missing [], extra [%s]',
                $name,
                implode(', ', $missing),
                implode(', ', $extra),
                implode(', ', $expectedExtra),

            );
        }
    }

    assertTrue($problems === [], implode("\n      ", $problems));
});

/**
 * Column defaults are compared, not just column names.
 *
 * This is the check that was missing. Column names matched perfectly while 44 columns
 * had silently lost their DEFAULT, because the generator dropped string defaults on
 * the way from information_schema. A default is part of what a column *is*: `status
 * VARCHAR(32) NOT NULL DEFAULT 'active'` and `status VARCHAR(32) NOT NULL` accept
 * different INSERTs, and the second one rejects every registration.
 *
 * Both sides are folded through `normalizeDefault()` first, so `'active'`/`active`,
 * `0.00`/`0` and a NULL default versus no default are not reported as drift.
 */
check('Core column defaults match; app-only defaults are explicitly named', function () use ($tables, $spec, $knownExtensions): void {
    $problems = [];

    foreach ($spec['tables'] as $name => $definition) {
        if (! isset($tables[$name])) {
            continue; // already reported above
        }

        $want = [];
        foreach ($definition['defaults'] ?? [] as $column => $literal) {
            $normalized = normalizeDefault($literal);
            if ($normalized !== null) {
                $want[$column] = $normalized;
            }
        }

        $have = [];
        foreach ($tables[$name]->columns as $column) {
            if ($column->hasDefault && ($normalized = normalizeDefault($column->default)) !== null) {
                $have[$column->name] = $normalized;
            }
        }

        // App-owned columns have no spec default either (see APP_OWNED_COLUMNS).
        // Strip them before diffing so they are not reported as drift.
        foreach (ownEntries(APP_OWNED_COLUMNS, $name) as $col) {
            unset($have[$col], $want[$col]);
        }

        $missing = [];
        $extra = [];

        foreach ($want as $column => $value) {
            if (! array_key_exists($column, $have)) {
                $missing[] = $column . ' (spec: ' . $value . ')';
            } elseif ($have[$column] !== $value) {
                $missing[] = $column . ' (spec: ' . $value . ', migration: ' . $have[$column] . ')';
            }
        }

        foreach ($have as $column => $value) {
            if (! array_key_exists($column, $want)) {
                $extra[] = $column . ' (migration: ' . $value . ')';
            }
        }

        $expectedExtra = [];
        foreach ($knownExtensions['defaults'][$name] ?? [] as $column => $value) {
            $expectedExtra[] = $column . ' (migration: ' . $value . ')';
        }

        sort($missing);
        sort($extra);
        sort($expectedExtra);

        if ($missing !== [] || $extra !== $expectedExtra) {
            $problems[] = $name . ': ' . diffReport(
                $missing,
                array_values(array_merge(
                    array_diff($expectedExtra, $extra),
                    array_diff($extra, $expectedExtra),
                )),
                'defaults (only explicitly listed app defaults are permitted)'
            );
        }
    }

    assertTrue($problems === [], implode("\n      ", $problems));
});

check('Core indexes match; application-owned indexes are explicit', function () use ($tables, $spec, $knownExtensions): void {
    $problems = [];

    // Индексы, созданные сырым SQL (`CREATE UNIQUE INDEX ... ON <table>`),
    // рекордер схемы не видит: он собирает только объявления Blueprint. Без
    // этого разбора инвариант «одна живая версия схемы на зал» выглядел бы
    // несуществующим, хотя миграция его создаёт.
    $rawIndexes = [];
    foreach (\Illuminate\Database\Schema\Schema::rawStatements()->statements as $sql) {
        if (preg_match('/CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?(\w+)`?\s+ON\s+`?(\w+)`?/i', (string) $sql, $m)) {
            $rawIndexes[strtolower($m[2])][] = $m[1];
        }
    }

    foreach ($spec['tables'] as $name => $definition) {
        if (! isset($tables[$name])) {
            continue;
        }

        $have = [];

        foreach ($tables[$name]->indexes as $index) {
            if ($index['name'] !== null) {
                $have[] = $index['name'];
            }
        }

        // Индексы, объявленные на самой колонке (`foreignId('x')->index()` —
        // цепочка на ColumnDefinition, а не на Blueprint), лежат в
        // `$column->indexes`, и без этого обхода для diff-а их не существует:
        // реальный индекс создаётся, а проверка его не видит.
        foreach ($tables[$name]->columns as $column) {
            foreach ($column->indexes as $index) {
                if (($index['name'] ?? null) !== null) {
                    $have[] = $index['name'];
                }
            }
        }

        foreach ($rawIndexes[strtolower($name)] ?? [] as $indexName) {
            if (! in_array($indexName, $have, true)) {
                $have[] = $indexName;
            }
        }

        $want = $definition['indexes'];
        $expected = $knownExtensions['indexes'][$name] ?? [];
        $missing = array_values(array_diff($want, $have));
        $extra = array_values(array_diff($have, $want));
        // Оба ключа необязательны: запись может называть только `extra` (так для
        // hall_schema_versions). Без `?? []` в sort() уходил null и вся проверка
        // падала, не дойдя до сравнения.
        $expectedMissing = $expected['missing'] ?? [];
        $expectedExtra = $expected['extra'] ?? [];
        sort($missing);
        sort($extra);
        sort($expectedMissing);
        sort($expectedExtra);

        if ($missing !== $expectedMissing || $extra !== $expectedExtra) {
            $problems[] = sprintf(
                '%s: missing [%s], extra [%s]; expected missing [%s], extra [%s]',
                $name,
                implode(', ', $missing),
                implode(', ', $extra),
                implode(', ', $expectedMissing),
                implode(', ', $expectedExtra),

            );
        }
    }

    assertTrue($problems === [], implode("\n      ", $problems));
});

check('same foreign keys, including ON DELETE', function () use ($tables, $recorder, $spec, $knownExtensions): void {
    $have = [];

    foreach ($tables as $name => $blueprint) {
        foreach ($blueprint->foreignKeys as $fk) {
            if ($fk->name === null || $fk->table === '') {
                continue;
            }

            $have[(string) $fk->name] = sprintf(
                '%s.%s -> %s(%s) ON DELETE %s',
                $name,
                $fk->column,
                $fk->table,
                $fk->references ?? 'id',
                $fk->onDelete
            );
        }
    }

    foreach ($recorder->addedForeignKeys as $name => $fks) {
        foreach ($fks as $fk) {
            $have[(string) $fk->name] = sprintf(
                '%s.%s -> %s(%s) ON DELETE %s',
                $name,
                $fk->column,
                $fk->table,
                $fk->references ?? 'id',
                $fk->onDelete
            );
        }
    }

    $want = $spec['fks'];
    ksort($have);
    ksort($want);

    $problems = [];

    $seenDropped = [];

    foreach ($want as $name => $definition) {
        if (! isset($have[$name])) {
            // 1.5.0: FK на таблицы, ставшие VIEW, сняты намеренно.
            if (in_array($name, $knownExtensions['foreign_keys_missing'] ?? [], true)) {
                $seenDropped[] = $name;
                continue;
            }

            $problems[] = $name . ' is in the spec but not declared';
        } elseif ($have[$name] !== $definition) {
            $problems[] = sprintf('%s: spec says "%s", migration says "%s"', $name, $definition, $have[$name]);
        }
    }

    // self-ratcheting: снятый FK, который всё ещё объявлен в миграциях, — это
    // не «просто разрешение», а забытая чистка списка.
    foreach ($knownExtensions['foreign_keys_missing'] ?? [] as $name) {
        if (isset($have[$name])) {
            $problems[] = $name . ' is allow-listed as dropped but is still declared';
        } elseif (! in_array($name, $seenDropped, true)) {
            $problems[] = $name . ' is allow-listed as dropped but is missing from the spec';
        }
    }

    $seen = [];

    foreach (array_keys($have) as $name) {
        if (! isset($want[$name])) {
            if (in_array($name, $knownExtensions['foreign_keys'], true)) {
                $seen[] = $name;
                continue;
            }

            $problems[] = $name . ' is declared but not in the spec';
        }
    }

    // Ratchet: названное исключение обязано сработать. Если FK исчез из миграций,
    // строка в $knownExtensions осталась бы «мёртвой лицензией» и разрешала бы
    // любой будущий одноимённый ключ молча.
    foreach ($knownExtensions['foreign_keys'] as $name) {
        if (! in_array($name, $seen, true)) {
            $problems[] = $name . ' is allow-listed but no longer declared';
        }
    }

    assertTrue($problems === [], implode("\n      ", $problems));
});

check('every CHECK constraint from the spec is applied', function () use ($rawStatements, $spec): void {
    $have = [];

    foreach ($rawStatements as $sql) {
        if (preg_match('/ADD\s+CONSTRAINT\s+`?(\w+)`?\s+CHECK/i', $sql, $m)) {
            $have[$m[1]] = true;
        }
    }

    $want = $spec['checks'];
    ksort($have);
    ksort($want);

    assertTrue(
        array_keys($have) === array_keys($want),
        diffReport(
            array_values(array_diff(array_keys($want), array_keys($have))),
            array_values(array_diff(array_keys($have), array_keys($want))),
            'CHECK constraints'
        )
    );
});

check('the hall-schema immutability trigger is created', function () use ($rawStatements, $spec): void {
    $have = [];

    foreach ($rawStatements as $sql) {
        if (preg_match('/CREATE\s+TRIGGER\s+`?(\w+)`?/i', $sql, $m)) {
            $have[$m[1]] = true;
        }
    }

    $missing = array_values(array_diff(array_keys($spec['triggers']), array_keys($have)));
    assertTrue($missing === [], 'Triggers in the spec but never created: ' . implode(', ', $missing));
});

// ── 5. Targeted invariants worth naming explicitly ───────────────────────────
echo "\n[5] Domain invariants\n";

check('money columns are integers, never floats', function () use ($tables): void {
    $problems = [];

    foreach ($tables as $name => $blueprint) {
        foreach ($blueprint->columns as $col) {
            if (preg_match('/_(amount|price|fee|total)$/', $col->name) && $col->type === 'decimal') {
                $problems[] = $name . '.' . $col->name . ' is decimal (money must be integer minor units)';
            }
        }
    }

    assertTrue($problems === [], implode("\n      ", $problems));
});

check('revoked tickets are excluded from the terminal-state guard', function () use ($rawStatements): void {
    $found = false;

    foreach ($rawStatements as $sql) {
        if (str_contains($sql, 'ck_tickets_terminal_exclusive')) {
            $found = true;

            // used_at may not coexist with cancelled_at/refunded_at, but a ticket
            // that was admitted and later revoked by chargeback is legitimate and
            // must stay reportable — so revoked_at is deliberately absent here.
            assertTrue(
                ! str_contains($sql, 'revoked_at'),
                'ck_tickets_terminal_exclusive must not mention revoked_at (a chargeback '
                . 'after admission is legal and must remain reportable)'
            );
        }
    }

    assertTrue($found, 'ck_tickets_terminal_exclusive was never applied');
});

check('tickets.status accepts revoked', function () use ($rawStatements): void {
    foreach ($rawStatements as $sql) {
        if (str_contains($sql, 'ck_tickets_status')) {
            assertTrue(
                str_contains($sql, "'revoked'"),
                'tickets.status must accept revoked (TZ 43/44)'
            );

            return;
        }
    }

    throw new RuntimeException('ck_tickets_status was never applied');
});

check('hall schema revision is nullable and has no default', function () use ($tables): void {
    $columns = $tables['hall_schema_versions']->columns ?? [];

    foreach ($columns as $column) {
        if ($column->name === 'revision') {
            assertTrue($column->isNullable, 'hall_schema_versions.revision must be nullable for legacy rows');
            assertTrue(!$column->hasDefault, 'hall_schema_versions.revision must not have a default');

            return;
        }
    }

    throw new RuntimeException('hall_schema_versions.revision was never declared');
});

check('hall lifecycle triggers are emitted without a replacement gap', function () use ($rawStatements): void {
    $created = [];
    $lifecyclePosition = null;
    $legacyDropPosition = null;

    foreach ($rawStatements as $position => $sql) {
        if (preg_match('/CREATE\\s+TRIGGER\\s+`?(trg_\\w+)`?/i', $sql, $match)) {
            $created[$match[1]] = true;

            if ($match[1] === 'trg_schema_version_lifecycle_guard') {
                $lifecyclePosition = $position;
            }
        }

        if (preg_match('/DROP\\s+TRIGGER\\s+IF\\s+EXISTS\\s+`?trg_schema_version_immutable`?/i', $sql)) {
            $legacyDropPosition = $position;
        }
    }

    foreach ([
        'trg_schema_version_lifecycle_guard',
        'trg_schema_version_delete_guard',
        'trg_hall_frozen_schema_delete_guard',
    ] as $trigger) {
        assertTrue(isset($created[$trigger]), $trigger . ' was never created');
    }

    assertTrue(
        $lifecyclePosition !== null && $legacyDropPosition !== null && $lifecyclePosition < $legacyDropPosition,
        'The lifecycle update trigger must be created before the legacy guard is dropped'
    );
});

// ── summary ──────────────────────────────────────────────────────────────────
echo "\n" . str_repeat('─', 74), "\n";
printf("  %d passed, %d failed\n", $passed, $failed);

if ($failed > 0) {
    echo "\n  Failures:\n";

    foreach ($failures as $failure) {
        echo '    - ' . $failure . "\n";
    }

    echo "\n";
    exit(1);
}

echo "  migrations are equivalent to the spec bundle\n\n";
exit(0);
