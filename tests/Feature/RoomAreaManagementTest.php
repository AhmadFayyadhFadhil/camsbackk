<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Building;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomArea;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RoomAreaManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $adminUser;
    private User $supervisorUser;
    private User $picUser;
    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (RoleEnum::cases() as $role) {
            Role::create([
                'name' => $role->value,
                'description' => 'Role ' . $role->value,
            ]);
        }

        $this->adminUser = $this->createUserWithRole('admin_area', 'admin-area@cams.com', RoleEnum::ADMIN);
        $this->supervisorUser = $this->createUserWithRole('spv_area', 'spv-area@cams.com', RoleEnum::SUPERVISOR);
        $this->picUser = $this->createUserWithRole('pic_area', 'pic-area@cams.com', RoleEnum::PIC);

        $this->building = Building::create([
            'kode_gedung' => 'GD-01',
            'nama_gedung' => 'Gedung Office',
            'alamat' => 'Pandaan',
            'is_active' => true,
        ]);
    }

    private function createUserWithRole(string $username, string $email, RoleEnum $roleEnum): User
    {
        $user = User::create([
            'username' => $username,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'full_name' => strtoupper($username),
            'is_active' => true,
        ]);

        $role = Role::where('name', $roleEnum->value)->first();
        $user->userRoles()->create([
            'role_id' => $role->id,
            'assigned_by' => $user->id,
        ]);

        return $user;
    }

    public function test_admin_and_supervisor_can_crud_room_areas(): void
    {
        // Create as Admin without urutan -> defaults to 1
        $createRes = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/room-areas', [
                'nomor' => '1',
                'nama_area' => 'LOBBY UTAMA',
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.nomor', '1')
            ->assertJsonPath('data.nama_area', 'LOBBY UTAMA')
            ->assertJsonPath('data.urutan', 1)
            ->assertJsonPath('data.is_active', true);

        $areaId = $createRes->json('data.id');

        // Create second area as Supervisor -> auto urutan 2
        $createRes2 = $this->actingAs($this->supervisorUser, 'sanctum')
            ->postJson('/api/v1/room-areas', [
                'nomor' => '1.2',
                'nama_area' => 'OFFICE PRODUKSI',
            ]);

        $createRes2->assertStatus(201)
            ->assertJsonPath('data.urutan', 2);

        // Update first area
        $updateRes = $this->actingAs($this->supervisorUser, 'sanctum')
            ->putJson("/api/v1/room-areas/{$areaId}", [
                'nomor' => '1.1',
                'nama_area' => 'LOBBY BARAT',
                'urutan' => 5,
                'is_active' => false,
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.nomor', '1.1')
            ->assertJsonPath('data.nama_area', 'LOBBY BARAT')
            ->assertJsonPath('data.urutan', 5)
            ->assertJsonPath('data.is_active', false);

        // Filter is_active=true returns only active
        $listActive = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/room-areas?is_active=true');
        $listActive->assertStatus(200);
        $this->assertCount(1, $listActive->json('data'));
        $this->assertSame('OFFICE PRODUKSI', $listActive->json('data.0.nama_area'));
    }

    public function test_duplicate_nama_area_is_rejected_and_non_admin_cannot_write(): void
    {
        RoomArea::create([
            'nomor' => '1',
            'nama_area' => 'LOBBY',
            'urutan' => 1,
            'is_active' => true,
        ]);

        $dupRes = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/room-areas', [
                'nomor' => '2',
                'nama_area' => 'LOBBY',
            ]);
        $dupRes->assertStatus(422)
            ->assertJsonValidationErrors(['nama_area']);

        $forbiddenRes = $this->actingAs($this->picUser, 'sanctum')
            ->postJson('/api/v1/room-areas', [
                'nomor' => '3',
                'nama_area' => 'GUDANG',
            ]);
        $forbiddenRes->assertStatus(403);
    }

    public function test_deleting_area_detaches_rooms_without_deleting_them(): void
    {
        $area = RoomArea::create([
            'nomor' => '1.3',
            'nama_area' => 'RUANG MEETING',
            'urutan' => 1,
            'is_active' => true,
        ]);

        $room = Room::create([
            'building_id' => $this->building->id,
            'room_area_id' => $area->id,
            'urutan_area' => 1,
            'kode_ruangan' => 'MTG-01',
            'nama_ruangan' => 'Wida 12',
            'is_active' => true,
        ]);

        $deleteRes = $this->actingAs($this->adminUser, 'sanctum')
            ->deleteJson("/api/v1/room-areas/{$area->id}");

        $deleteRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.detached_rooms', 1);

        $this->assertDatabaseMissing('room_areas', ['id' => $area->id]);

        $room->refresh();
        $this->assertNull($room->room_area_id);
        $this->assertNull($room->urutan_area);
    }
}
