<?php

namespace Tests\Feature;

use App\Models\Spa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserActivityTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function makeSpa(string $name, string $slug): Spa
    {
        return Spa::create([
            'name'   => $name,
            'slug'   => $slug,
            'status' => 'active',
        ]);
    }

    private function makeSuperuser(): User
    {
        return User::factory()->create([
            'spa_id'    => null,
            'role'      => 'superuser',
            'is_active' => true,
        ]);
    }

    public function test_authenticated_request_sets_last_seen_at_and_is_online_without_touching_updated_at(): void
    {
        $spa = $this->makeSpa('Atlas Spa', 'atlas-spa');
        $createdAt = Carbon::parse('2026-12-01 10:00:00');
        Carbon::setTestNow($createdAt);

        $user = User::factory()->create([
            'spa_id'    => $spa->id,
            'role'      => 'owner',
            'is_active' => true,
        ]);

        $originalUpdatedAt = $user->updated_at->toIso8601String();
        $this->assertNull($user->last_seen_at);
        $this->assertFalse($user->isOnline());

        $requestTime = Carbon::parse('2026-12-09 14:30:00');
        Carbon::setTestNow($requestTime);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/user');

        $response->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('is_online', true);

        $this->assertNotNull($response->json('last_seen_at'));

        $fresh = $user->fresh();
        $this->assertNotNull($fresh->last_seen_at);
        $this->assertTrue($fresh->isOnline());
        $this->assertSame($requestTime->toDateTimeString(), $fresh->last_seen_at->toDateTimeString());
        $this->assertSame($originalUpdatedAt, $fresh->updated_at->toIso8601String());

        Carbon::setTestNow();
    }

    public function test_subsequent_requests_within_two_minutes_are_throttled_by_cache(): void
    {
        $spa = $this->makeSpa('Throttle Spa', 'throttle-spa');
        $user = User::factory()->create([
            'spa_id'    => $spa->id,
            'role'      => 'owner',
            'is_active' => true,
        ]);

        $t0 = Carbon::parse('2026-12-09 15:00:00');
        Carbon::setTestNow($t0);

        $this->actingAs($user, 'sanctum')->getJson('/api/user')->assertOk();
        $firstRecorded = $user->fresh()->last_seen_at->toDateTimeString();
        $this->assertSame($t0->toDateTimeString(), $firstRecorded);

        // Travel 60 seconds (< 2 minutes throttle window): DB should NOT update
        $t1 = $t0->copy()->addSeconds(60);
        Carbon::setTestNow($t1);

        $this->actingAs($user, 'sanctum')->getJson('/api/user')->assertOk();
        $this->assertSame($firstRecorded, $user->fresh()->last_seen_at->toDateTimeString());

        // Travel past 2 minutes (TTL expired): DB SHOULD update
        $t2 = $t0->copy()->addMinutes(3);
        Carbon::setTestNow($t2);

        $this->actingAs($user, 'sanctum')->getJson('/api/user')->assertOk();
        $this->assertSame($t2->toDateTimeString(), $user->fresh()->last_seen_at->toDateTimeString());

        Carbon::setTestNow();
    }

    public function test_user_seen_more_than_five_minutes_ago_is_offline_but_preserves_last_seen_at(): void
    {
        $spa = $this->makeSpa('Offline Spa', 'offline-spa');
        $user = User::factory()->create([
            'spa_id'    => $spa->id,
            'role'      => 'staff',
            'is_active' => true,
        ]);

        $sixMinutesAgo = now()->subMinutes(6)->startOfSecond();
        DB::table('users')->where('id', $user->id)->update(['last_seen_at' => $sixMinutesAgo]);

        $fresh = $user->fresh();
        $this->assertNotNull($fresh->last_seen_at);
        $this->assertSame($sixMinutesAgo->toDateTimeString(), $fresh->last_seen_at->toDateTimeString());
        $this->assertFalse($fresh->isOnline());
        $this->assertFalse($fresh->toArray()['is_online']);
    }

    public function test_last_seen_at_is_not_mass_assignable(): void
    {
        $spa = $this->makeSpa('Guarded Spa', 'guarded-spa');
        $user = User::create([
            'name'         => 'Spoof Attempt',
            'email'        => 'spoof@example.com',
            'password'     => 'password123',
            'spa_id'       => $spa->id,
            'role'         => 'staff',
            'is_active'    => true,
            'last_seen_at' => now(),
        ]);

        $this->assertNull($user->fresh()->last_seen_at);
    }

    public function test_platform_spas_and_users_endpoints_expose_accurate_activity_and_filters(): void
    {
        $now = Carbon::parse('2026-12-09 16:00:00');
        Carbon::setTestNow($now);

        $superuser = $this->makeSuperuser();

        $onlineSpa = $this->makeSpa('Online Spa', 'online-spa');
        $offlineSpa = $this->makeSpa('Offline Spa', 'offline-spa');
        $neverSpa = $this->makeSpa('Never Spa', 'never-spa');

        $onlineOwner = User::factory()->create([
            'name'      => 'Amina Online',
            'email'     => 'amina@online.ma',
            'spa_id'    => $onlineSpa->id,
            'role'      => 'owner',
            'is_active' => true,
        ]);
        $onlineStaff = User::factory()->create([
            'name'      => 'Badr Online',
            'email'     => 'badr@online.ma',
            'spa_id'    => $onlineSpa->id,
            'role'      => 'staff',
            'is_active' => true,
        ]);
        $recentOfflineUser = User::factory()->create([
            'name'      => 'Chaima Recent',
            'email'     => 'chaima@offline.ma',
            'spa_id'    => $offlineSpa->id,
            'role'      => 'owner',
            'is_active' => true,
        ]);
        $inactiveUser = User::factory()->create([
            'name'      => 'Driss Inactive',
            'email'     => 'driss@offline.ma',
            'spa_id'    => $offlineSpa->id,
            'role'      => 'staff',
            'is_active' => true,
        ]);
        $neverUser = User::factory()->create([
            'name'      => 'Elise Never',
            'email'     => 'elise@never.ma',
            'spa_id'    => $neverSpa->id,
            'role'      => 'owner',
            'is_active' => true,
        ]);

        // Set exact timestamps directly
        DB::table('users')->where('id', $onlineOwner->id)->update(['last_seen_at' => $now->copy()->subMinutes(1)]);
        DB::table('users')->where('id', $onlineStaff->id)->update(['last_seen_at' => $now->copy()->subMinutes(4)]);
        DB::table('users')->where('id', $recentOfflineUser->id)->update(['last_seen_at' => $now->copy()->subDays(2)]);
        DB::table('users')->where('id', $inactiveUser->id)->update(['last_seen_at' => $now->copy()->subDays(20)]);
        // $neverUser remains null

        // 1. Check /api/platform/spas
        $spasResponse = $this->actingAs($superuser, 'sanctum')->getJson('/api/platform/spas');
        $spasResponse->assertOk();

        $spasById = collect($spasResponse->json())->keyBy('id');

        $this->assertTrue($spasById[$onlineSpa->id]['is_online']);
        $this->assertSame(2, $spasById[$onlineSpa->id]['online_users_count']);
        $this->assertSame(
            $now->copy()->subMinutes(1)->toIso8601String(),
            $spasById[$onlineSpa->id]['last_seen_at']
        );

        $this->assertFalse($spasById[$offlineSpa->id]['is_online']);
        $this->assertSame(0, $spasById[$offlineSpa->id]['online_users_count']);
        $this->assertSame(
            $now->copy()->subDays(2)->toIso8601String(),
            $spasById[$offlineSpa->id]['last_seen_at']
        );

        $this->assertFalse($spasById[$neverSpa->id]['is_online']);
        $this->assertSame(0, $spasById[$neverSpa->id]['online_users_count']);
        $this->assertNull($spasById[$neverSpa->id]['last_seen_at']);

        // 2. Check /api/platform/spas/{id} detail view
        $spaDetail = $this->actingAs($superuser, 'sanctum')->getJson("/api/platform/spas/{$onlineSpa->id}");
        $spaDetail->assertOk()
            ->assertJsonPath('spa.is_online', true)
            ->assertJsonPath('spa.online_users_count', 2)
            ->assertJsonPath('spa.last_seen_at', $now->copy()->subMinutes(1)->toIso8601String());

        $detailUsers = collect($spaDetail->json('users'))->keyBy('id');
        $this->assertTrue($detailUsers[$onlineOwner->id]['is_online']);
        $this->assertNotNull($detailUsers[$onlineOwner->id]['last_seen_at']);

        // 3. Check /api/platform/users with default sort (last_seen_desc) and counts
        $usersResponse = $this->actingAs($superuser, 'sanctum')->getJson('/api/platform/users');
        $usersResponse->assertOk()
            ->assertJsonPath('counts.total', 5)
            ->assertJsonPath('counts.online', 2)
            ->assertJsonPath('counts.active_7d', 3)
            ->assertJsonPath('counts.inactive_14d', 2)
            ->assertJsonPath('counts.never', 1);

        $orderedIds = collect($usersResponse->json('data'))->pluck('id')->all();
        $this->assertSame(
            [$onlineOwner->id, $onlineStaff->id, $recentOfflineUser->id, $inactiveUser->id, $neverUser->id],
            $orderedIds
        );

        // 4. Filter by activity=online
        $onlineFilter = $this->actingAs($superuser, 'sanctum')->getJson('/api/platform/users?activity=online');
        $onlineFilter->assertOk();
        $this->assertEqualsCanonicalizing(
            [$onlineOwner->id, $onlineStaff->id],
            collect($onlineFilter->json('data'))->pluck('id')->all()
        );

        // 5. Filter by activity=active_7d
        $active7dFilter = $this->actingAs($superuser, 'sanctum')->getJson('/api/platform/users?activity=active_7d');
        $active7dFilter->assertOk();
        $this->assertEqualsCanonicalizing(
            [$onlineOwner->id, $onlineStaff->id, $recentOfflineUser->id],
            collect($active7dFilter->json('data'))->pluck('id')->all()
        );

        // 6. Filter by activity=inactive_14d
        $inactive14dFilter = $this->actingAs($superuser, 'sanctum')->getJson('/api/platform/users?activity=inactive_14d');
        $inactive14dFilter->assertOk();
        $this->assertEqualsCanonicalizing(
            [$inactiveUser->id, $neverUser->id],
            collect($inactive14dFilter->json('data'))->pluck('id')->all()
        );

        // 7. Filter by activity=never
        $neverFilter = $this->actingAs($superuser, 'sanctum')->getJson('/api/platform/users?activity=never');
        $neverFilter->assertOk();
        $this->assertSame([$neverUser->id], collect($neverFilter->json('data'))->pluck('id')->all());

        // 8. Check /api/platform/stats online counts
        $statsResponse = $this->actingAs($superuser, 'sanctum')->getJson('/api/platform/stats');
        $statsResponse->assertOk()
            ->assertJsonPath('spas.online', 1)
            ->assertJsonPath('online_users', 2);

        // 9. Non-superuser gets 403 on /api/platform/users
        $this->actingAs($onlineOwner, 'sanctum')
            ->getJson('/api/platform/users')
            ->assertForbidden();

        Carbon::setTestNow();
    }
}
