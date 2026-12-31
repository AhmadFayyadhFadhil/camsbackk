<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Building;
use App\Models\ChecklistTemplate;
use App\Models\ChecklistTemplateItem;
use App\Models\Role;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Shift;
use App\Models\User;
use App\Services\TaskGeneratorService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RoomCustomChecklistTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Room $roomA;
    private Room $roomB;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (RoleEnum::cases() as $r) {
            Role::create(['name' => $r->value, 'description' => $r->value]);
        }

        $this->admin = User::create([
            'username' => 'admin_chk',
            'email' => 'admin-chk@cams.com',
            'password' => Hash::make('password'),
            'full_name' => 'Admin Check',
            'is_active' => true,
        ]);
        $this->admin->userRoles()->create([
            'role_id' => Role::where('name', RoleEnum::ADMIN->value)->first()->id,
            'assigned_by' => $this->admin->id,
        ]);

        $shiftWd = Shift::create(['kode_shift' => 'P-WD', 'nama_shift' => 'Pagi WD', 'jam_mulai' => '06:00:00', 'jam_selesai' => '14:00:00', 'is_overnight' => false, 'is_active' => true]);
        $shiftWe = Shift::create(['kode_shift' => 'P-WE', 'nama_shift' => 'Pagi WE', 'jam_mulai' => '06:00:00', 'jam_selesai' => '11:30:00', 'is_overnight' => false, 'is_active' => true]);

        $building = Building::create(['kode_gedung' => 'GD-A', 'nama_gedung' => 'GEDUNG A', 'is_active' => true, 'created_by' => $this->admin->id]);
        $building->shifts()->sync([$shiftWd->id, $shiftWe->id]);

        $tpl = ChecklistTemplate::create(['nama_template' => 'SOP Kantor', 'deskripsi' => 'Standar']);
        ChecklistTemplateItem::create(['checklist_template_id' => $tpl->id, 'nama_item' => 'Sapu Lantai', 'frekuensi' => 'harian']);

        $this->roomA = Room::create(['building_id' => $building->id, 'checklist_template_id' => $tpl->id, 'kode_ruangan' => 'A.1', 'nama_ruangan' => 'Lobby', 'is_active' => true]);
        $this->roomB = Room::create(['building_id' => $building->id, 'checklist_template_id' => $tpl->id, 'kode_ruangan' => 'A.2', 'nama_ruangan' => 'VVIP Lobby', 'is_active' => true]);
    }

    public function test_can_add_list_generate_and_delete_room_custom_checklist(): void
    {
        $create = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/rooms/{$this->roomA->id}/custom-checklists", [
                'nama_item' => 'Lap kaca pintu utama lobby',
                'frekuensi' => 'harian',
            ])
            ->assertStatus(201);

        $itemId = $create->json('data.checklist_item_id');

        // Appears in room A custom_items, NOT in room B
        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/rooms/{$this->roomA->id}/checklists")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.template_items')
            ->assertJsonCount(1, 'data.custom_items')
            ->assertJsonPath('data.custom_items.0.nama_item', 'Lap kaca pintu utama lobby');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/rooms/{$this->roomB->id}/checklists")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.custom_items');

        // TaskGenerator creates task ONLY for room A (1 WD task on Wednesday)
        $gen = app(TaskGeneratorService::class)->generateForDate(Carbon::parse('2026-12-30', 'Asia/Jakarta'));
        $this->assertSame(1, $gen['generated']);

        // Delete removes unused schedule & safely deactivates the one that already has generated tasks
        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/rooms/{$this->roomA->id}/custom-checklists/{$itemId}")
            ->assertStatus(200)
            ->assertJsonPath('data.deleted_schedules', 1)
            ->assertJsonPath('data.deactivated_schedules', 1);

        $this->assertSame(0, Schedule::where('room_id', $this->roomA->id)->where('is_active', true)->count());
    }
}
