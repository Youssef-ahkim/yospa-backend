<?php

namespace Tests\Feature;

use App\Models\Spa;
use App\Models\Team;
use App\Models\Therapist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TeamTest extends TestCase
{
    use RefreshDatabase;

    private Spa $spaA;
    private User $ownerA;
    private User $adminA;
    private User $staffA;
    private Spa $spaB;
    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->spaA = Spa::create([
            'name'   => 'Spa Alpha',
            'slug'   => 'spa-alpha',
            'status' => 'active',
        ]);

        $this->ownerA = User::create([
            'name'      => 'Alice Owner',
            'email'     => 'alice@alpha.test',
            'password'  => Hash::make('secret123'),
            'spa_id'    => $this->spaA->id,
            'role'      => 'owner',
            'is_active' => true,
        ]);

        $this->adminA = User::create([
            'name'      => 'Adam Admin',
            'email'     => 'adam@alpha.test',
            'password'  => Hash::make('secret123'),
            'spa_id'    => $this->spaA->id,
            'role'      => 'admin',
            'is_active' => true,
        ]);

        $this->staffA = User::create([
            'name'      => 'Sam Staff',
            'email'     => 'sam@alpha.test',
            'password'  => Hash::make('secret123'),
            'spa_id'    => $this->spaA->id,
            'role'      => 'staff',
            'is_active' => true,
        ]);

        $this->spaB = Spa::create([
            'name'   => 'Spa Beta',
            'slug'   => 'spa-beta',
            'status' => 'active',
        ]);

        $this->ownerB = User::create([
            'name'      => 'Bob Owner',
            'email'     => 'bob@beta.test',
            'password'  => Hash::make('secret123'),
            'spa_id'    => $this->spaB->id,
            'role'      => 'owner',
            'is_active' => true,
        ]);
    }

    public function test_owner_and_admin_can_create_team_with_defaults_and_validation(): void
    {
        Sanctum::actingAs($this->ownerA);

        $res1 = $this->postJson('/api/teams', [
            'name'        => 'Coiffure',
            'description' => 'Coiffure et soins capillaires',
            'color'       => 'violet',
            'sort_order'  => 1,
        ]);

        $res1->assertStatus(201)
            ->assertJsonPath('message', 'Team created successfully')
            ->assertJsonPath('team.name', 'Coiffure')
            ->assertJsonPath('team.color', 'violet')
            ->assertJsonPath('team.sort_order', 1)
            ->assertJsonPath('team.is_active', true);

        $this->assertDatabaseHas('teams', [
            'spa_id' => $this->spaA->id,
            'name'   => 'Coiffure',
            'color'  => 'violet',
        ]);

        // Duplicate name in same spa (case-insensitive) returns 422
        $resDup = $this->postJson('/api/teams', [
            'name' => 'coiffure',
        ]);
        $resDup->assertStatus(422)
            ->assertJsonValidationErrors(['name']);

        // Admin can create team
        Sanctum::actingAs($this->adminA);
        $resAdmin = $this->postJson('/api/teams', [
            'name'  => 'Massage Femmes',
            'color' => 'emerald',
        ]);
        $resAdmin->assertStatus(201)
            ->assertJsonPath('team.name', 'Massage Femmes');

        // Invalid color returns 422
        $resInvalidColor = $this->postJson('/api/teams', [
            'name'  => 'Soins Visage',
            'color' => 'neon-pink',
        ]);
        $resInvalidColor->assertStatus(422)
            ->assertJsonValidationErrors(['color']);

        // Same name in Spa B succeeds
        Sanctum::actingAs($this->ownerB);
        $resB = $this->postJson('/api/teams', [
            'name' => 'Coiffure',
        ]);
        $resB->assertStatus(201);
    }

    public function test_teams_index_listing_filtering_and_pagination(): void
    {
        Team::create([
            'spa_id'      => $this->spaA->id,
            'name'        => 'Team Beta',
            'description' => 'Second team',
            'color'       => 'amber',
            'is_active'   => true,
            'sort_order'  => 2,
        ]);

        Team::create([
            'spa_id'      => $this->spaA->id,
            'name'        => 'Team Alpha',
            'description' => 'First team',
            'color'       => 'violet',
            'is_active'   => true,
            'sort_order'  => 1,
        ]);

        Team::create([
            'spa_id'      => $this->spaA->id,
            'name'        => 'Team Inactive',
            'description' => 'Old team',
            'color'       => 'slate',
            'is_active'   => false,
            'sort_order'  => 3,
        ]);

        Sanctum::actingAs($this->ownerA);

        // Default: active only, unpaginated with header, ordered by sort_order asc, name asc
        $res = $this->getJson('/api/teams');
        $res->assertStatus(200)
            ->assertHeader('X-Legacy-Unpaginated', '1')
            ->assertJsonCount(2);

        $data = $res->json();
        $this->assertEquals('Team Alpha', $data[0]['name']);
        $this->assertEquals('Team Beta', $data[1]['name']);

        // ?all=1 includes inactive
        $resAll = $this->getJson('/api/teams?all=1');
        $resAll->assertStatus(200)
            ->assertJsonCount(3);

        // Pagination
        $resPage = $this->getJson('/api/teams?page=1&per_page=1&all=1');
        $resPage->assertStatus(200)
            ->assertJsonPath('total', 3)
            ->assertJsonPath('per_page', 1)
            ->assertJsonCount(1, 'data');

        // Escaped search
        Team::create([
            'spa_id'      => $this->spaA->id,
            'name'        => '100%_Pure_Massage',
            'description' => 'Specialized team',
            'color'       => 'rose',
            'is_active'   => true,
            'sort_order'  => 0,
        ]);

        $resSearch = $this->getJson('/api/teams?search=100%25_Pure');
        $resSearch->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', '100%_Pure_Massage');
    }

    public function test_teams_show_eager_loads_therapists_and_counts(): void
    {
        $team = Team::create([
            'spa_id'      => $this->spaA->id,
            'name'        => 'Coiffure',
            'description' => 'Coiffure team',
            'color'       => 'violet',
            'is_active'   => true,
        ]);

        Therapist::create([
            'spa_id'    => $this->spaA->id,
            'team_id'   => $team->id,
            'name'      => 'Khadija Coiffeuse',
            'role_tag'  => 'Coiffeuse Senior',
            'is_active' => true,
        ]);

        Therapist::create([
            'spa_id'    => $this->spaA->id,
            'team_id'   => $team->id,
            'name'      => 'Fatima Coiffeuse',
            'role_tag'  => 'Coloriste',
            'is_active' => false,
        ]);

        Sanctum::actingAs($this->staffA);

        $res = $this->getJson("/api/teams/{$team->id}");
        $res->assertStatus(200)
            ->assertJsonPath('name', 'Coiffure')
            ->assertJsonPath('therapists_count', 2)
            ->assertJsonPath('active_therapists_count', 1)
            ->assertJsonCount(2, 'therapists')
            ->assertJsonPath('therapists.0.name', 'Fatima Coiffeuse') // ordered by name
            ->assertJsonPath('therapists.1.name', 'Khadija Coiffeuse')
            ->assertJsonPath('therapists.1.role_tag', 'Coiffeuse Senior');
    }

    public function test_owner_and_admin_can_update_team(): void
    {
        $team = Team::create([
            'spa_id'      => $this->spaA->id,
            'name'        => 'Old Name',
            'color'       => 'violet',
            'description' => 'Old description',
            'sort_order'  => 0,
        ]);

        Team::create([
            'spa_id' => $this->spaA->id,
            'name'   => 'Existing Name',
            'color'  => 'sky',
        ]);

        Sanctum::actingAs($this->ownerA);

        // Update succeeds
        $res = $this->putJson("/api/teams/{$team->id}", [
            'name'        => 'New Name',
            'color'       => 'emerald',
            'description' => 'New description',
            'sort_order'  => 5,
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('message', 'Team updated successfully')
            ->assertJsonPath('team.name', 'New Name')
            ->assertJsonPath('team.color', 'emerald')
            ->assertJsonPath('team.sort_order', 5);

        // Case-insensitive duplicate check allows keeping self name
        $resSelf = $this->patchJson("/api/teams/{$team->id}", [
            'name' => 'new name',
        ]);
        $resSelf->assertStatus(200);

        // Duplicate with existing team in same spa fails
        $resDup = $this->patchJson("/api/teams/{$team->id}", [
            'name' => 'Existing Name',
        ]);
        $resDup->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    }

    public function test_delete_team_unassigns_therapists_without_deleting_them(): void
    {
        $team = Team::create([
            'spa_id' => $this->spaA->id,
            'name'   => 'Hammam Team',
            'color'  => 'amber',
        ]);

        $therapist1 = Therapist::create([
            'spa_id'    => $this->spaA->id,
            'team_id'   => $team->id,
            'name'      => 'Aicha Masseuse',
            'role_tag'  => 'Kessala',
            'is_active' => true,
        ]);

        $therapist2 = Therapist::create([
            'spa_id'    => $this->spaA->id,
            'team_id'   => $team->id,
            'name'      => 'Nadia Masseuse',
            'role_tag'  => 'Kessala',
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->ownerA);

        $res = $this->deleteJson("/api/teams/{$team->id}");
        $res->assertStatus(200)
            ->assertJsonPath('message', 'Team deleted successfully');

        $this->assertDatabaseMissing('teams', ['id' => $team->id]);

        // Therapists still exist with team_id set to null
        $this->assertDatabaseHas('therapists', [
            'id'      => $therapist1->id,
            'team_id' => null,
        ]);

        $this->assertDatabaseHas('therapists', [
            'id'      => $therapist2->id,
            'team_id' => null,
        ]);
    }

    public function test_staff_role_permissions_on_teams(): void
    {
        $team = Team::create([
            'spa_id' => $this->spaA->id,
            'name'   => 'Coiffure',
            'color'  => 'violet',
        ]);

        Sanctum::actingAs($this->staffA);

        // Staff can read
        $this->getJson('/api/teams')->assertStatus(200);
        $this->getJson("/api/teams/{$team->id}")->assertStatus(200);

        // Staff cannot mutate
        $this->postJson('/api/teams', ['name' => 'Interdit'])->assertStatus(403);
        $this->putJson("/api/teams/{$team->id}", ['name' => 'Interdit'])->assertStatus(403);
        $this->deleteJson("/api/teams/{$team->id}")->assertStatus(403);
        $this->postJson("/api/teams/{$team->id}/assign-therapists", ['therapist_ids' => [1]])->assertStatus(403);
    }

    public function test_cross_spa_team_isolation(): void
    {
        $teamB = Team::create([
            'spa_id' => $this->spaB->id,
            'name'   => 'Beta Team',
            'color'  => 'sky',
        ]);

        $therapistB = Therapist::create([
            'spa_id' => $this->spaB->id,
            'name'   => 'Beta Therapist',
        ]);

        $teamA = Team::create([
            'spa_id' => $this->spaA->id,
            'name'   => 'Alpha Team',
            'color'  => 'violet',
        ]);

        Sanctum::actingAs($this->ownerA);

        // Cross-spa team returns 404
        $this->getJson("/api/teams/{$teamB->id}")->assertStatus(404);
        $this->putJson("/api/teams/{$teamB->id}", ['name' => 'Hacked'])->assertStatus(404);
        $this->deleteJson("/api/teams/{$teamB->id}")->assertStatus(404);
        $this->postJson("/api/teams/{$teamB->id}/assign-therapists", ['therapist_ids' => [1]])->assertStatus(404);

        // Assigning Spa B's therapist to Spa A's team returns 422
        $res = $this->postJson("/api/teams/{$teamA->id}/assign-therapists", [
            'therapist_ids' => [$therapistB->id],
        ]);
        $res->assertStatus(422)
            ->assertJsonValidationErrors(['therapist_ids']);
    }

    public function test_therapist_crud_with_team_id_and_role_tag(): void
    {
        $team = Team::create([
            'spa_id' => $this->spaA->id,
            'name'   => 'Massage',
            'color'  => 'emerald',
        ]);

        $teamB = Team::create([
            'spa_id' => $this->spaB->id,
            'name'   => 'Beta Team',
            'color'  => 'sky',
        ]);

        Sanctum::actingAs($this->ownerA);

        // Store therapist with team_id and role_tag
        $res = $this->postJson('/api/therapists', [
            'name'     => 'Salma Masseuse',
            'team_id'  => $team->id,
            'role_tag' => 'Masseuse Pro',
            'color'    => '#10B981',
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('therapist.name', 'Salma Masseuse')
            ->assertJsonPath('therapist.role_tag', 'Masseuse Pro')
            ->assertJsonPath('therapist.team.id', $team->id)
            ->assertJsonPath('therapist.team.name', 'Massage');

        $therapistId = $res->json('therapist.id');

        // Cross-spa team_id rejected on store
        $resCross = $this->postJson('/api/therapists', [
            'name'    => 'Other Therapist',
            'team_id' => $teamB->id,
        ]);
        $resCross->assertStatus(422)
            ->assertJsonValidationErrors(['team_id']);

        // Update therapist
        $resUpdate = $this->putJson("/api/therapists/{$therapistId}", [
            'role_tag' => 'Masseuse Senior',
            'team_id'  => null,
        ]);
        $resUpdate->assertStatus(200)
            ->assertJsonPath('therapist.role_tag', 'Masseuse Senior')
            ->assertJsonPath('therapist.team', null);

        // Filter: team_id
        $t1 = Therapist::create([
            'spa_id'   => $this->spaA->id,
            'team_id'  => $team->id,
            'name'     => 'In Team Therapist',
            'role_tag' => 'Spécialiste',
        ]);

        $resFiltered = $this->getJson("/api/therapists?team_id={$team->id}");
        $resFiltered->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $t1->id);

        // Filter: unassigned
        $resUnassigned = $this->getJson('/api/therapists?unassigned=1');
        $resUnassigned->assertStatus(200);
        $unassignedIds = collect($resUnassigned->json())->pluck('id')->all();
        $this->assertContains($therapistId, $unassignedIds);
        $this->assertNotContains($t1->id, $unassignedIds);

        // Search by role_tag
        $resRoleSearch = $this->getJson('/api/therapists?search=Spécialiste');
        $resRoleSearch->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $t1->id);
    }

    public function test_bulk_assign_therapists_to_team(): void
    {
        $team = Team::create([
            'spa_id' => $this->spaA->id,
            'name'   => 'Ménage',
            'color'  => 'slate',
        ]);

        $t1 = Therapist::create([
            'spa_id' => $this->spaA->id,
            'name'   => 'Ménage 1',
        ]);

        $t2 = Therapist::create([
            'spa_id' => $this->spaA->id,
            'name'   => 'Ménage 2',
        ]);

        Sanctum::actingAs($this->ownerA);

        $res = $this->postJson("/api/teams/{$team->id}/assign-therapists", [
            'therapist_ids' => [$t1->id, $t2->id],
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('message', 'Therapists assigned to team successfully')
            ->assertJsonPath('updated_count', 2);

        $this->assertEquals($team->id, $t1->fresh()->team_id);
        $this->assertEquals($team->id, $t2->fresh()->team_id);
    }
}
