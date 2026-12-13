<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Nabilet\Modules\Agent\Support\AgentSettings;
use Tests\TestCase;

/**
 * Диагностический MCP-режим (/mcp-test) без OAuth и токенов.
 */
final class AgentDiagnosticMcpTest extends TestCase
{
    use RefreshDatabase;

    private function mcp(string $method, array $params = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/mcp-test', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params === [] ? new \stdClass() : $params,
        ], [
            'Accept' => 'application/json, text/event-stream',
        ]);
    }

    private function callTool(string $name, array $args = []): \Illuminate\Testing\TestResponse
    {
        return $this->mcp('tools/call', ['name' => $name, 'arguments' => $args]);
    }

    public function test_disabled_mode_answers_404(): void
    {
        $this->mcp('tools/list')->assertNotFound();
        $this->mcp('ping')->assertNotFound();
    }

    public function test_enabled_mode_answers_tools_list_and_safe_tools(): void
    {
        AgentSettings::set(AgentSettings::DIAGNOSTIC_MCP_ENABLED, true);
        $this->assertTrue(AgentSettings::diagnosticMcpEnabled());

        $list = $this->mcp('tools/list')->assertOk()->json('result.tools');
        $names = array_column($list, 'name');
        $this->assertContains('ping', $names);
        $this->assertContains('get_server_time', $names);
        $this->assertContains('get_mcp_protocol_version', $names);
        $this->assertCount(3, $names);

        $this->assertStringContainsString('pong', $this->callTool('ping')->assertOk()->getContent());
        $this->assertStringContainsString('server_time', $this->callTool('get_server_time')->assertOk()->getContent());
    }

    public function test_mode_auto_disables_after_60_minutes(): void
    {
        AgentSettings::set(AgentSettings::DIAGNOSTIC_MCP_ENABLED, true);
        DB::table('agent_settings')
            ->where('key', AgentSettings::DIAGNOSTIC_MCP_ENABLED_AT)
            ->update(['value' => now()->subMinutes(61)->toDateTimeString()]);

        $this->assertFalse(AgentSettings::diagnosticMcpEnabled());
        $this->mcp('ping')->assertNotFound();
    }

    public function test_request_is_logged_without_tokens(): void
    {
        AgentSettings::set(AgentSettings::DIAGNOSTIC_MCP_ENABLED, true);
        $this->mcp('ping')->assertOk();

        $log = DB::table('mcp_request_logs')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(200, (int) $log->status);
        $this->assertSame('POST', $log->method);
        $this->assertNotEmpty($log->ip_hash);
        $this->assertSame('mcp-test', $log->route);
    }
}
