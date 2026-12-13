<?php

declare(strict_types=1);

namespace Tests\Feature\Updater;

use Tests\TestCase;

/**
 * Остановка новых коммерческих записей на время обновления.
 *
 * Между «окно чистое» и «файлы заменены» успевает прийти оплата; поэтому
 * проверка только по моменту времени недостаточна. Пока активна отметка:
 *   - новая запись получает 503 `UPDATE_IN_PROGRESS`;
 *   - чтение, платежные вебхуки и вход продолжают работать;
 *   - отметка самоистекает, и падение процесса не блокирует продажи навсегда.
 */
final class UpdateQuiesceTest extends TestCase
{
    private string $gateFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateFile = storage_path('framework/updates/quiesce.json');
        @unlink($this->gateFile);
    }

    protected function tearDown(): void
    {
        @unlink($this->gateFile);

        parent::tearDown();
    }

    public function test_new_write_is_rejected_while_the_gate_is_open(): void
    {
        $this->openGate(time() + 600);

        $response = $this->postJson('/api/v1/cart/items', [
            'inventory_item_id' => 1,
            'quantity' => 1,
        ]);

        $response->assertStatus(503);
        $this->assertSame('UPDATE_IN_PROGRESS', $response->json('error.code'));
    }

    public function test_reads_and_exempt_paths_stay_available(): void
    {
        $this->openGate(time() + 600);

        // Чтение витрины не останавливается: обновление не должно гасить каталог.
        $this->getJson('/api/v1/events')->assertStatus(200);

        // Платёжный вебхук обязан приниматься: деньги не ждут конца обновления.
        $response = $this->postJson('/api/v1/payments/webhook/yookassa', ['event' => 'payment.succeeded']);
        $this->assertNotSame(503, $response->getStatusCode(), 'Вебхук не должен получать 503 от отметки обновления.');
    }

    public function test_expired_gate_does_not_block_writes(): void
    {
        $this->openGate(time() - 1);

        $response = $this->postJson('/api/v1/cart/items', [
            'inventory_item_id' => 1,
            'quantity' => 1,
        ]);

        $this->assertNotSame(503, $response->getStatusCode(), 'Просроченная отметка не блокирует записи.');
        $this->assertFileDoesNotExist($this->gateFile, 'Просроченная отметка удаляется при первой проверке.');
    }

    private function openGate(int $expiresAt): void
    {
        $dir = dirname($this->gateFile);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($this->gateFile, (string) json_encode([
            'update_id' => 1,
            'opened_at' => time(),
            'expires_at' => $expiresAt,
        ]));
    }
}
