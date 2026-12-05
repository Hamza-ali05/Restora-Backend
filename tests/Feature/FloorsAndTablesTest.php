<?php

namespace Tests\Feature;

use App\Enums\TableStatus;
use App\Enums\UserRole;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FloorsAndTablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_crud_floors_and_tables(): void
    {
        [$tenant, $manager] = $this->blinkManager();
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Patio']);

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floors', ['name' => 'Mezzanine', 'sort_order' => 2])
            ->assertCreated()
            ->assertJsonPath('floor.name', 'Mezzanine');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/tables', [
                'floor_id' => $floor->id,
                'label' => 'T-99',
                'capacity' => 4,
            ])
            ->assertCreated()
            ->assertJsonPath('table.label', 'T-99')
            ->assertJsonPath('table.status', TableStatus::Available->value);

        $tableId = DiningTable::query()->where('label', 'T-99')->value('id');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/tenant/tables/{$tableId}/status", ['status' => TableStatus::Occupied->value])
            ->assertOk()
            ->assertJsonPath('table.status', TableStatus::Occupied->value);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/floors')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Patio']);
    }


    public function test_manager_cannot_create_admin_staff(): void
    {
        [$tenant, $manager] = $this->blinkManager();
        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'first_name' => 'Bad',
                'last_name' => 'Admin',
                'email' => 'bad-admin@blink.test',
                'mobile_number' => '03001112233',
                'password' => 'Password1!',
                'password_confirmation' => 'Password1!',
                'role' => UserRole::Admin->value,
                'actor_password' => 'password',
            ])
            ->assertUnprocessable();
    }

    public function test_manager_cannot_touch_owner_or_admin(): void
    {
        [$tenant, $manager] = $this->blinkManager();
        $owner = User::factory()->superAdmin($tenant)->create(['email' => 'owner@blink.test']);
        $admin = User::factory()->admin($tenant)->create(['email' => 'admin@blink.test']);

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->patchJson('/api/tenant/staff/'.$owner->id, ['first_name' => 'Hacked'])
            ->assertForbidden();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->patchJson('/api/tenant/staff/'.$admin->id, ['first_name' => 'Hacked'])
            ->assertForbidden();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/staff')
            ->assertOk()
            ->assertJsonMissing(['email' => 'owner@blink.test'])
            ->assertJsonMissing(['email' => 'admin@blink.test'])
            ->assertJsonMissing(['id' => $manager->id]);
    }

    public function test_staff_list_hides_self_and_higher_roles(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink']);
        $owner = User::factory()->superAdmin($tenant)->create(['email' => 'owner-vis@blink.test']);
        $admin = User::factory()->admin($tenant)->create(['email' => 'admin-vis@blink.test']);
        $adminPeer = User::factory()->admin($tenant)->create(['email' => 'admin-peer@blink.test']);
        $manager = User::factory()->manager($tenant)->create(['email' => 'manager-vis@blink.test']);
        $managerPeer = User::factory()->manager($tenant)->create(['email' => 'manager-peer@blink.test']);

        Sanctum::actingAs($owner);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/staff')
            ->assertOk()
            ->assertJsonMissing(['id' => $owner->id])
            ->assertJsonFragment(['email' => 'admin-vis@blink.test'])
            ->assertJsonFragment(['email' => 'manager-vis@blink.test']);

        Sanctum::actingAs($admin);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/staff')
            ->assertOk()
            ->assertJsonMissing(['id' => $admin->id])
            ->assertJsonMissing(['email' => 'owner-vis@blink.test'])
            ->assertJsonFragment(['email' => 'admin-peer@blink.test'])
            ->assertJsonFragment(['email' => 'manager-vis@blink.test']);

        $kitchen = User::factory()->kitchen($tenant)->create(['email' => 'kitchen-vis@blink.test']);
        $waiter = User::factory()->waiter($tenant)->create(['email' => 'waiter-vis@blink.test']);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/staff')
            ->assertOk()
            ->assertJsonMissing(['id' => $manager->id])
            ->assertJsonMissing(['email' => 'owner-vis@blink.test'])
            ->assertJsonMissing(['email' => 'admin-vis@blink.test'])
            ->assertJsonMissing(['email' => 'manager-peer@blink.test'])
            ->assertJsonFragment(['email' => $kitchen->email])
            ->assertJsonFragment(['email' => $waiter->email]);
    }

    public function test_manager_can_only_create_waiter_and_kitchen_staff(): void
    {
        [$tenant, $manager] = $this->blinkManager();
        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'full_name' => 'Peer Manager',
                'mobile_number' => '03001112233',
                'address' => 'Floor station near host stand',
                'cnic_number' => '35202-1112223-1',
                'role' => UserRole::Manager->value,
                'actor_password' => 'password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'full_name' => 'Floor Waiter',
                'mobile_number' => '03001112244',
                'address' => 'Service alley beside pass',
                'cnic_number' => '35202-1112224-1',
                'role' => UserRole::Waiter->value,
                'actor_password' => 'password',
            ])
            ->assertCreated()
            ->assertJsonPath('staff.role', UserRole::Waiter->value);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'full_name' => 'Line Cook',
                'mobile_number' => '03001112255',
                'address' => 'Hot line prep station',
                'cnic_number' => '35202-1112225-1',
                'role' => UserRole::Kitchen->value,
                'actor_password' => 'password',
            ])
            ->assertCreated()
            ->assertJsonPath('staff.role', UserRole::Kitchen->value);
    }

    public function test_assigned_manager_only_sees_own_floor_orders_and_tables(): void
    {
        [$tenant, $manager] = $this->blinkManager();
        $floorA = Floor::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Floor A']);
        $floorB = Floor::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Floor B']);
        $manager->update(['floor_id' => $floorA->id]);

        $tableA = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floorA->id,
            'label' => 'A-1',
            'code' => 'A-1',
        ]);
        $tableB = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floorB->id,
            'label' => 'B-1',
            'code' => 'B-1',
        ]);

        Sanctum::actingAs($manager);

        $floors = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/floors')
            ->assertOk()
            ->json('floors');
        $this->assertCount(1, $floors);
        $this->assertSame($floorA->id, $floors[0]['id']);

        $tables = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/tables')
            ->assertOk()
            ->json('tables');
        $this->assertCount(1, $tables);
        $this->assertSame($tableA->id, $tables[0]['id']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->patchJson('/api/tenant/tables/'.$tableB->id, ['capacity' => 8])
            ->assertNotFound();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floors', ['name' => 'Extra'])
            ->assertForbidden();

        // Unassigned manager sees all floors again.
        $manager->update(['floor_id' => null]);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/floors')
            ->assertOk()
            ->assertJsonCount(2, 'floors');
    }

    public function test_cross_tenant_table_access_is_forbidden(): void
    {
        $blink = Tenant::factory()->create(['slug' => 'blink']);
        $other = Tenant::factory()->create(['slug' => 'other']);
        $manager = User::factory()->manager($blink)->create();
        $otherFloor = Floor::factory()->create(['tenant_id' => $other->id]);
        $otherTable = DiningTable::factory()->create([
            'tenant_id' => $other->id,
            'floor_id' => $otherFloor->id,
        ]);

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($other))
            ->getJson('/api/tenant/tables')
            ->assertForbidden();

        $this->withHeaders($this->tenantHeaders($blink))
            ->patchJson('/api/tenant/tables/'.$otherTable->id, ['capacity' => 8])
            ->assertNotFound();
    }

    public function test_label_uniqueness_on_same_floor(): void
    {
        [$tenant, $manager] = $this->blinkManager();
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'label' => 'T-1',
            'code' => 'T-1',
        ]);

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/tables', [
                'floor_id' => $floor->id,
                'label' => 'T-1',
                'capacity' => 2,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['label']);
    }

    public function test_delete_blocked_when_open_session_exists(): void
    {
        [$tenant, $manager] = $this->blinkManager();
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
        ]);

        TableSession::query()->create([
            'tenant_id' => $tenant->id,
            'dining_table_id' => $table->id,
            'guest_token' => (string) Str::uuid(),
            'status' => 'open',
            'opened_at' => now(),
        ]);

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->deleteJson('/api/tenant/tables/'.$table->id)
            ->assertUnprocessable();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->deleteJson('/api/tenant/floors/'.$floor->id)
            ->assertUnprocessable();
    }

    public function test_bulk_create_tables(): void
    {
        [$tenant, $manager] = $this->blinkManager();
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/tables/bulk', [
                'floor_id' => $floor->id,
                'prefix' => 'T-',
                'start' => 10,
                'count' => 3,
                'capacity' => 4,
            ])
            ->assertCreated()
            ->assertJsonCount(3, 'tables')
            ->assertJsonPath('tables.0.label', 'T-10')
            ->assertJsonPath('tables.2.label', 'T-12');
    }

    public function test_inactive_staff_cannot_login_and_sessions_revoked_on_deactivate(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $owner = User::factory()->superAdmin($tenant)->create();
        $waiter = User::factory()->manager($tenant)->create([
            'email' => 'waiter@blink.test',
            'password' => 'password',
            'is_active' => true,
        ]);

        DB::table('sessions')->insert([
            'id' => 'sess-waiter-1',
            'user_id' => $waiter->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => 'x',
            'last_activity' => time(),
        ]);

        Sanctum::actingAs($owner);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->patchJson('/api/tenant/staff/'.$waiter->id, [
                'is_active' => false,
                'actor_password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('staff.is_active', false);

        $this->assertDatabaseMissing('sessions', ['user_id' => $waiter->id]);

        // Drop Sanctum actingAs so Auth::attempt uses the web session guard.
        auth()->forgetGuards();
        $this->flushSession();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/login', [
                'email' => 'waiter@blink.test',
                'password' => 'password',
            ])
            ->assertUnprocessable();
    }

    public function test_manager_sees_seeded_style_floors_and_tables(): void
    {
        [$tenant, $manager] = $this->blinkManager();

        $ground = Floor::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Ground Floor',
            'sort_order' => 0,
        ]);
        $rooftop = Floor::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Rooftop',
            'sort_order' => 1,
        ]);

        DiningTable::factory()->count(6)->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $ground->id,
        ]);
        DiningTable::factory()->count(6)->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $rooftop->id,
        ]);

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/floors')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Ground Floor'])
            ->assertJsonFragment(['name' => 'Rooftop']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/tables')
            ->assertOk()
            ->assertJsonCount(12, 'tables');
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    protected function blinkManager(): array
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $manager = User::factory()->manager($tenant)->create();

        return [$tenant, $manager];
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
