<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FindingsEnhancementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $pelapor;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (RoleEnum::cases() as $r) {
            Role::create(['name' => $r->value, 'description' => $r->value]);
        }

        $this->admin = $this->makeUser('admin', 'admin@cams.com', RoleEnum::ADMIN);
        $this->pelapor = $this->makeUser('pelapor', 'pelapor@cams.com', RoleEnum::GUEST);
    }

    private function makeUser(string $username, string $email, RoleEnum $role): User
    {
        $u = User::create([
            'username' => $username,
            'email' => $email,
            'password' => Hash::make('password'),
            'full_name' => ucfirst($username),
            'is_active' => true,
        ]);
        $u->userRoles()->create([
            'role_id' => Role::where('name', $role->value)->first()->id,
            'assigned_by' => $u->id,
        ]);
        return $u;
    }

    public function test_guest_reporter_requires_name_and_department_and_supports_manual_location(): void
    {
        $photo = UploadedFile::fake()->image('rusak.jpg', 400, 400);

        // Missing reporter_name & reporter_department -> 422
        $this->actingAs($this->pelapor, 'sanctum')
            ->post('/api/v1/findings', [
                'manual_location' => 'Parkir Timur',
                'deskripsi' => 'Lampu mati',
                'prioritas' => 'high',
                'foto_temuan' => $photo,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reporter_name', 'reporter_department']);

        // Valid manual location report with name & department -> 201
        $res = $this->actingAs($this->pelapor, 'sanctum')
            ->post('/api/v1/findings', [
                'manual_location' => 'Parkir Timur',
                'reporter_name' => 'Andi',
                'reporter_department' => 'GA',
                'deskripsi' => 'Lampu tiang timur mati',
                'prioritas' => 'high',
                'foto_temuan' => UploadedFile::fake()->image('rusak2.jpg', 400, 400),
            ], ['Accept' => 'application/json'])
            ->assertStatus(201)
            ->assertJsonPath('data.manual_location', 'Parkir Timur')
            ->assertJsonPath('data.reporter_name', 'Andi')
            ->assertJsonPath('data.reporter_department', 'GA');

        $findingId = $res->json('data.id');

        // Guest CANNOT change status -> 403
        $this->actingAs($this->pelapor, 'sanctum')
            ->patchJson("/api/v1/findings/{$findingId}/status", ['status' => 'resolved'])
            ->assertStatus(403);

        // Index returns counts summary
        $this->actingAs($this->pelapor, 'sanctum')
            ->getJson('/api/v1/findings')
            ->assertStatus(200)
            ->assertJsonPath('counts.open', 1)
            ->assertJsonPath('counts.in_progress', 0)
            ->assertJsonPath('counts.resolved', 0);

        // Admin moves to in_progress -> counts reflect it
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/findings/{$findingId}/status", ['status' => 'in_progress'])
            ->assertStatus(200);

        $this->actingAs($this->pelapor, 'sanctum')
            ->getJson('/api/v1/findings')
            ->assertStatus(200)
            ->assertJsonPath('counts.open', 0)
            ->assertJsonPath('counts.in_progress', 1);
    }
}
