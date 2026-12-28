<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Nabilet\Modules\Agent\Mcp\NabiletAgentServer;
use Nabilet\Modules\Agent\Mcp\Tools\GetHallSchemaTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSeoReportTool;
use Nabilet\Modules\Agent\Mcp\Tools\SearchHallsTool;
use Nabilet\Modules\Agent\Mcp\Tools\ValidateEventTool;
use Nabilet\Modules\Core\Users\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class McpDefectRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_halls_public_id_passes_to_get_hall_schema(): void
    {
        [$orgId, $user] = $this->seedStaff();
        [$hallId] = $this->seedHall($orgId);

        $publicId = (string) DB::table('venues')->where('id', $hallId)->value('public_id');

        NabiletAgentServer::actingAs($user)
            ->tool(GetHallSchemaTool::class, ['hall_id' => $publicId])
            ->assertOk()
            ->assertStructuredContentPath('data.found', true)
            ->assertStructuredContentPath('data.public_id', $publicId);
    }

    public function test_validate_event_rejects_invalid_timezone_venue_schema(): void
    {
        [$orgId, $user] = $this->seedStaff();

        NabiletAgentServer::actingAs($user)
            ->tool(ValidateEventTool::class, ['payload' => [
                'title' => 'QA Event',
                'starts_at' => now()->addDay()->toDateTimeString(),
                'timezone' => 'NOT_A_TIMEZONE',
                'venue_id' => -1,
                'schema_version_id' => -1,
            ]])
            ->assertOk()
            ->assertStructuredContentPath('data.valid', false);
    }

    public function test_validate_event_accepts_valid_owned_data(): void
    {
        [$orgId, $user] = $this->seedStaff();
        [$venueId, $schemaVersionId] = $this->seedHallWithIds($orgId);

        NabiletAgentServer::actingAs($user)
            ->tool(ValidateEventTool::class, ['payload' => [
                'title' => 'QA Event',
                'starts_at' => now()->addDay()->toDateTimeString(),
                'timezone' => 'Asia/Yekaterinburg',
                'venue_id' => $venueId,
                'schema_version_id' => $schemaVersionId,
            ]])
            ->assertOk()
            ->assertStructuredContentPath('data.valid', true);
    }

    public function test_validate_event_rejects_foreign_and_missing_venue_with_same_error(): void
    {
        [$orgId, $user] = $this->seedStaff();
        $foreignOrg = $this->seedOrg('Чужая организация');
        [$foreignVenueId] = $this->seedHall($foreignOrg);

        // Non-existent venue id.
        NabiletAgentServer::actingAs($user)
            ->tool(ValidateEventTool::class, ['payload' => [
                'title' => 'QA Event',
                'starts_at' => now()->addDay()->toDateTimeString(),
                'venue_id' => 999999,
            ]])
            ->assertOk()
            ->assertStructuredContentPath('data.valid', false)
            ->assertStructuredContentPath('data.errors.venue_id.0', 'Площадка не найдена.');

        // Foreign venue id returns the same message (no existence leak).
        NabiletAgentServer::actingAs($user)
            ->tool(ValidateEventTool::class, ['payload' => [
                'title' => 'QA Event',
                'starts_at' => now()->addDay()->toDateTimeString(),
                'venue_id' => $foreignVenueId,
            ]])
            ->assertOk()
            ->assertStructuredContentPath('data.valid', false)
            ->assertStructuredContentPath('data.errors.venue_id.0', 'Площадка не найдена.');
    }

    public function test_validate_event_rejects_token_without_organization(): void
    {
        $now = now()->toDateTimeString();
        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'email' => 'noorg-' . Str::random(5) . '@example.test',
            'first_name' => 'No',
            'last_name' => 'Org',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        /** @var User $user */
        $user = User::query()->findOrFail($userId);
        $user->withAccessToken(new PersonalAccessToken(['name' => 'test', 'token' => hash('sha256', 'test'), 'abilities' => [
            'agent:read', 'agent:content:read',
        ]]));

        NabiletAgentServer::actingAs($user)
            ->tool(ValidateEventTool::class, ['payload' => [
                'title' => 'QA Event',
                'starts_at' => now()->addDay()->toDateTimeString(),
            ]])
            ->assertOk()
            ->assertStructuredContentPath('data.valid', false);
    }

    public function test_validate_event_accepts_public_ids(): void
    {
        [$orgId, $user] = $this->seedStaff();
        [$venueId, $schemaVersionId] = $this->seedHallWithIds($orgId);
        $venuePublicId = (string) DB::table('venues')->where('id', $venueId)->value('public_id');
        $schemaPublicId = (string) DB::table('hall_schema_versions')->where('id', $schemaVersionId)->value('public_id');

        NabiletAgentServer::actingAs($user)
            ->tool(ValidateEventTool::class, ['payload' => [
                'title' => 'QA Event',
                'starts_at' => now()->addDay()->toDateTimeString(),
                'timezone' => 'Asia/Yekaterinburg',
                'venue_public_id' => $venuePublicId,
                'schema_version_public_id' => $schemaPublicId,
            ]])
            ->assertOk()
            ->assertStructuredContentPath('data.valid', true);
    }

    public function test_seo_report_empty_returns_no_data(): void
    {
        [$orgId, $user] = $this->seedStaff();

        NabiletAgentServer::actingAs($user)
            ->tool(GetSeoReportTool::class)
            ->assertOk()
            ->assertStructuredContentPath('data.status', 'no_data')
            ->assertStructuredContentPath('data.pages_total', 0)
            ->assertStructuredContentPath('data.message', 'Нет страниц для SEO-анализа');
    }

    private function seedStaff(): array
    {
        $orgId = $this->seedOrg('Моя организация');
        $now = now()->toDateTimeString();
        $userId = (int) DB::table('users')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'email' => 'content-' . Str::random(5) . '@example.test',
            'first_name' => 'Content',
            'last_name' => 'Agent',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $roleId = (int) (DB::table('roles')->where('slug', 'admin')->value('id')
            ?? DB::table('roles')->insertGetId(['name' => 'Администратор', 'slug' => 'admin']));
        DB::table('user_roles')->insert([
            'user_id' => $userId, 'organization_id' => $orgId, 'role_id' => $roleId, 'created_at' => $now,
        ]);
        DB::table('user_organization')->insert([
            'user_id' => $userId, 'organization_id' => $orgId, 'role_id' => $roleId, 'created_at' => $now,
        ]);

        /** @var User $user */
        $user = User::query()->findOrFail($userId);
        $user->withAccessToken(new PersonalAccessToken(['name' => 'test', 'token' => hash('sha256', 'test'), 'abilities' => [
            'agent:read', 'agent:system:read', 'agent:content:read', 'agent:events:write',
            'agent:schemas:publish', 'agent:refunds:write', 'agent:actions:confirm', 'agent:content:write',
        ]]));

        return [$orgId, $user];
    }

    private function seedOrg(string $name): int
    {
        $now = now()->toDateTimeString();

        return (int) DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'name' => $name,
            'slug' => 'org-' . Str::random(6),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @return array{0: int} */
    private function seedHall(int $orgId): array
    {
        $now = now()->toDateTimeString();
        $venueId = (int) DB::table('venues')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $orgId,
            'name' => 'Площадка ' . Str::random(4),
            'slug' => 'venue-' . Str::random(6),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('venues')->where('id', $venueId)->update(['hall_name' => 'Зал ' . Str::random(4)]);
        DB::table('hall_schema_versions')->insert([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $orgId,
            'hall_id' => $venueId,
            'version' => 1,
            'status' => 'published',
            'width' => 1000,
            'height' => 800,
            'schema_json' => json_encode(['version' => '1.0', 'canvas' => ['width' => 1000, 'height' => 800], 'sectors' => [['name' => 'Партер', 'seats' => [['id' => 'a1', 'x' => 10, 'y' => 10]]]]]),
            'published_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$venueId];
    }

    /** @return array{0: int, 1: int} */
    private function seedHallWithIds(int $orgId): array
    {
        $now = now()->toDateTimeString();
        $venueId = (int) DB::table('venues')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $orgId,
            'name' => 'Площадка ' . Str::random(4),
            'slug' => 'venue-' . Str::random(6),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('venues')->where('id', $venueId)->update(['hall_name' => 'Зал ' . Str::random(4)]);
        $schemaId = (int) DB::table('hall_schema_versions')->insertGetId([
            'public_id' => (string) Str::ulid()->toBase32(),
            'organization_id' => $orgId,
            'hall_id' => $venueId,
            'version' => 1,
            'status' => 'published',
            'width' => 1000,
            'height' => 800,
            'schema_json' => json_encode(['version' => '1.0', 'canvas' => ['width' => 1000, 'height' => 800], 'sectors' => [['name' => 'Партер', 'seats' => [['id' => 'a1', 'x' => 10, 'y' => 10]]]]]),
            'published_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$venueId, $schemaId];
    }
}