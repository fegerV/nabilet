<?php

declare(strict_types=1);

// CLI only, never included in the hosting archive. No default application/DB.
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = realpath(getenv('E2E_SITE_ROOT') ?: '');
if (PHP_SAPI !== 'cli' || getenv('E2E_REQUIRED') !== '1' || ! $root || ! is_file($root . '/storage/install.lock')) {
    throw new RuntimeException('E2E requires an explicitly installed disposable site');
}
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! in_array(config('database.connections.mysql.database'), ['install_smoke', 'upgrade_smoke'], true)
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || ! config('nabilet.payment.demo_mode')) {
    throw new RuntimeException('Refusing E2E outside loopback disposable DB with demo payments');
}

$action = $argv[1] ?? '';
if ($action === 'seed') {
    require __DIR__ . '/../../tests/Support/SellableSeatFixtures.php';
    $fixture = new class {
        use Nabilet\Tests\Support\SellableSeatFixtures;

        public function seed(): array
        {
            if (DB::table('orders')->exists()) {
                throw new RuntimeException('Fixture requires a clean installation');
            }
            $admin = DB::table('users')->where('email', 'admin@smoke.local')->first();
            $org = (int) DB::table('user_organization')->where('user_id', $admin->id)->value('organization_id');
            if (! $org) {
                throw new RuntimeException('Installer did not create administrator membership');
            }
            [$org, $event, $session, $inventory] = $this->seedSellableSeat(1, 125000, 'E2E Концерт', $org);
            $s = DB::table('sessions')->where('id', $session)->first();
            $zone = DB::table('inventory_items')->where('id', $inventory)->value('standing_zone_id');
            $sector = DB::table('standing_zones')->where('id', $zone)->value('sector_id');
            DB::table('sectors')->where('id', $sector)->update(['type' => 'seated']);
            $common = ['organization_id' => $org, 'created_at' => now(), 'updated_at' => now()];
            $row = DB::table('hall_rows')->insertGetId($common + [
                'public_id' => (string) Str::ulid(), 'sector_id' => $sector, 'number' => '3', 'name' => 'Ряд 3', 'price_amount' => 125000,
            ]);
            $seat = DB::table('seats')->insertGetId($common + [
                'public_id' => (string) Str::ulid(), 'row_id' => $row, 'number' => '7', 'x' => 0, 'y' => 0,
            ]);
            DB::table('inventory_items')->where('id', $inventory)->update([
                'type' => 'seat', 'standing_zone_id' => null, 'seat_id' => $seat,
            ]);
            DB::table('events')->where('id', $event)->update(['published_at' => now(), 'primary_session_id' => $session]);
            $e = DB::table('events')->where('id', $event)->first();

            return ['event' => $event, 'title' => $e->title, 'slug' => $e->slug,
                'session' => $session, 'starts_at' => $s->starts_at, 'timezone' => $s->timezone,
                'venue' => $s->venue_id, 'seat' => $seat, 'row' => 3, 'number' => 7,
                'inventory' => $inventory, 'price' => 125000];
        }
    };
    echo json_encode($fixture->seed(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} elseif ($action === 'snapshot') {
    $tables = ['venues', 'events', 'sessions', 'orders', 'order_items', 'payments', 'tickets', 'inventory_items'];
    $snapshot = [];
    foreach ($tables as $table) {
        $snapshot[$table] = DB::table($table)->orderBy('id')->get()->all();
    }
    echo json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} elseif ($action === 'update-status') {
    $update = DB::table('system_updates')->orderByDesc('id')->first();
    echo json_encode($update, JSON_THROW_ON_ERROR);
} elseif ($action === 'backup') {
    $state = json_decode((string) file_get_contents($root . '/storage/app/updates/local-backup.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($state['status'] ?? '') !== 'success') {
        throw new RuntimeException('Full backup worker did not succeed');
    }
    $file = $root . '/storage/app/backups/' . basename($state['file']);
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) {
        throw new RuntimeException('Full backup ZIP is missing or unreadable');
    }
    $dump = $zip->getFromName('database.sql');
    if (! is_string($dump) || ! str_contains($dump, 'INSERT INTO `tickets`') || ! str_contains($dump, 'INSERT INTO `orders`')) {
        $withData = [];
        if (is_string($dump) && preg_match_all('/INSERT INTO `([^`]+)`/', $dump, $m) > 0) {
            $withData = array_values(array_unique($m[1]));
        }

        throw new RuntimeException(sprintf(
            'Full backup does not contain sold tickets and orders (db=%s, live tickets=%d orders=%d, dump_bytes=%d, has_tickets=%d has_orders=%d, ticket_type=%s, has_create_tickets=%d, has_create_orders=%d, file=%s, tables_with_data=%s)',
            (string) DB::connection()->getDatabaseName(),
            DB::table('tickets')->count(),
            DB::table('orders')->count(),
            is_string($dump) ? strlen($dump) : -1,
            is_string($dump) && str_contains($dump, 'INSERT INTO `tickets`') ? 1 : 0,
            is_string($dump) && str_contains($dump, 'INSERT INTO `orders`') ? 1 : 0,
            (string) DB::table('information_schema.tables')
                ->where('table_schema', DB::connection()->getDatabaseName())
                ->where('table_name', 'tickets')
                ->value('table_type'),
            is_string($dump) && str_contains($dump, 'CREATE TABLE `tickets`') ? 1 : 0,
            is_string($dump) && str_contains($dump, 'CREATE TABLE `orders`') ? 1 : 0,
            basename($file),
            implode(',', $withData),
        ));
    }
    $zip->close();
    echo json_encode(['update_id' => $state['update_id'], 'status' => $state['status'],
        'sha256' => hash_file('sha256', $file), 'size' => filesize($file)], JSON_THROW_ON_ERROR);
} else {
    throw new RuntimeException('Unknown E2E action');
}
