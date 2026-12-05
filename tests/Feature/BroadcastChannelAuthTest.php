<?php

namespace Tests\Feature;

use App\Enums\SessionStatus;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\QueueEntry;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BroadcastChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.options' => [
                'host' => 'localhost',
                'port' => 8080,
                'scheme' => 'http',
                'useTLS' => false,
            ],
        ]);

        // Channel callbacks are registered on the default driver at boot (null in
        // phpunit.xml). Re-bind them onto reverb after switching the driver.
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    public function test_staff_can_subscribe_to_own_tenant_role_channel(): void
    {
        $tenant = $this->makeTenant('auth-a');
        $manager = User::factory()->manager($tenant)->create();

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-tenant.'.$tenant->id.'.role.manager',
                'socket_id' => '1234.5678',
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_staff_wrong_role_channel_is_forbidden(): void
    {
        $tenant = $this->makeTenant('auth-role');
        $manager = User::factory()->manager($tenant)->create();

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-tenant.'.$tenant->id.'.role.admin',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    public function test_staff_cannot_subscribe_to_other_tenant_channel(): void
    {
        $alpha = $this->makeTenant('auth-alpha');
        $beta = $this->makeTenant('auth-beta');
        $manager = User::factory()->manager($alpha)->create();

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($alpha))
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'private-tenant.'.$beta->id.'.floor',
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    public function test_presence_staff_returns_member_payload(): void
    {
        $tenant = $this->makeTenant('auth-presence');
        $manager = User::factory()->manager($tenant)->create([
            'first_name' => 'Pat',
            'last_name' => 'Lee',
        ]);

        Sanctum::actingAs($manager);

        $response = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/broadcasting/auth', [
                'channel_name' => 'presence-tenant.'.$tenant->id.'.staff',
                'socket_id' => '1234.5678',
            ])
            ->assertOk()
            ->assertJsonStructure(['auth', 'channel_data']);

        $channelData = json_decode((string) $response->json('channel_data'), true);
        $this->assertSame($manager->id, $channelData['user_id'] ?? null);
        $this->assertSame('Pat Lee', $channelData['user_info']['name'] ?? null);
        $this->assertSame('manager', $channelData['user_info']['role'] ?? null);
    }

    public function test_guest_table_auth_succeeds_with_correct_token(): void
    {
        $tenant = $this->makeTenant('guest-table');
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
        ]);
        $session = TableSession::factory()->forTable($table)->create([
            'guest_token' => (string) Str::uuid(),
            'status' => SessionStatus::Open,
        ]);

        $this->withHeaders([
            ...$this->tenantHeaders($tenant),
            'X-Guest-Token' => $session->guest_token,
        ])
            ->postJson('/api/public/broadcasting/auth', [
                'channel_name' => 'private-guest.table.'.$session->id,
                'socket_id' => '1234.5678',
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_guest_table_auth_fails_with_wrong_token(): void
    {
        $tenant = $this->makeTenant('guest-bad');
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
        ]);
        $session = TableSession::factory()->forTable($table)->create();

        $this->withHeaders([
            ...$this->tenantHeaders($tenant),
            'X-Guest-Token' => (string) Str::uuid(),
        ])
            ->postJson('/api/public/broadcasting/auth', [
                'channel_name' => 'private-guest.table.'.$session->id,
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    public function test_guest_table_auth_fails_for_other_tenant_session(): void
    {
        $alpha = $this->makeTenant('guest-alpha');
        $beta = $this->makeTenant('guest-beta');
        $floor = Floor::factory()->create(['tenant_id' => $beta->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $beta->id,
            'floor_id' => $floor->id,
        ]);
        $session = TableSession::factory()->forTable($table)->create();

        $this->withHeaders([
            ...$this->tenantHeaders($alpha),
            'X-Guest-Token' => $session->guest_token,
        ])
            ->postJson('/api/public/broadcasting/auth', [
                'channel_name' => 'private-guest.table.'.$session->id,
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    public function test_guest_queue_auth_succeeds_with_matching_token(): void
    {
        $tenant = $this->makeTenant('guest-queue');
        $entry = QueueEntry::factory()->create([
            'tenant_id' => $tenant->id,
            'queue_token' => (string) Str::uuid(),
        ]);

        $this->withHeaders([
            ...$this->tenantHeaders($tenant),
            'X-Queue-Token' => $entry->queue_token,
        ])
            ->postJson('/api/public/broadcasting/auth', [
                'channel_name' => 'private-guest.queue.'.$entry->queue_token,
                'socket_id' => '1234.5678',
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_guest_queue_auth_fails_with_wrong_token(): void
    {
        $tenant = $this->makeTenant('guest-queue-bad');
        $entry = QueueEntry::factory()->create([
            'tenant_id' => $tenant->id,
            'queue_token' => (string) Str::uuid(),
        ]);

        $this->withHeaders([
            ...$this->tenantHeaders($tenant),
            'X-Queue-Token' => (string) Str::uuid(),
        ])
            ->postJson('/api/public/broadcasting/auth', [
                'channel_name' => 'private-guest.queue.'.$entry->queue_token,
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();
    }

    protected function makeTenant(string $slug): Tenant
    {
        return Tenant::factory()->create([
            'slug' => $slug,
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function tenantHeaders(Tenant $tenant): array
    {
        return [
            'X-Tenant-Slug' => $tenant->slug,
            'Origin' => 'http://'.$tenant->slug.'.localhost:5173',
            'Referer' => 'http://'.$tenant->slug.'.localhost:5173/',
        ];
    }
}
