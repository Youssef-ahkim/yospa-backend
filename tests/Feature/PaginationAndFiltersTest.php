<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Reservation;
use App\Models\Service;
use App\Models\Spa;
use App\Models\Therapist;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaginationAndFiltersTest extends TestCase
{
    use RefreshDatabase;

    private Spa $spaA;
    private Spa $spaB;
    private User $ownerA;
    private User $ownerB;
    private Service $serviceA;
    private Therapist $therapistA1;
    private Therapist $therapistA2;
    private Therapist $therapistB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->spaA = Spa::create(['name' => 'Spa Alpha', 'slug' => 'spa-alpha', 'status' => 'active']);
        $this->spaB = Spa::create(['name' => 'Spa Beta', 'slug' => 'spa-beta', 'status' => 'active']);

        $this->ownerA = User::create([
            'name'      => 'Alice Owner',
            'email'     => 'alice@alpha.test',
            'password'  => Hash::make('password123'),
            'spa_id'    => $this->spaA->id,
            'role'      => 'owner',
            'is_active' => true,
        ]);

        $this->ownerB = User::create([
            'name'      => 'Bob Owner',
            'email'     => 'bob@beta.test',
            'password'  => Hash::make('password123'),
            'spa_id'    => $this->spaB->id,
            'role'      => 'owner',
            'is_active' => true,
        ]);

        $this->serviceA = Service::create([
            'spa_id'           => $this->spaA->id,
            'name'             => 'Signature Massage',
            'duration_minutes' => 60,
            'price'            => 150.00,
            'is_active'        => true,
        ]);

        $this->therapistA1 = Therapist::create([
            'spa_id'    => $this->spaA->id,
            'name'      => 'Therapist Alice',
            'is_active' => true,
        ]);

        $this->therapistA2 = Therapist::create([
            'spa_id'    => $this->spaA->id,
            'name'      => 'Therapist Amber',
            'is_active' => false,
        ]);

        $this->therapistB = Therapist::create([
            'spa_id'    => $this->spaB->id,
            'name'      => 'Therapist Bob',
            'is_active' => true,
        ]);
    }

    public function test_legacy_unpaginated_returns_flat_array_with_header(): void
    {
        Sanctum::actingAs($this->ownerA);

        Client::create([
            'spa_id'    => $this->spaA->id,
            'full_name' => 'Client One',
            'phone'     => '111111111',
        ]);

        $response = $this->get('/api/clients');

        $response->assertStatus(200);
        $response->assertHeader('X-Legacy-Unpaginated', '1');
        $data = $response->json();
        $this->assertIsArray($data);
        $this->assertArrayNotHasKey('data', $data);
        $this->assertCount(1, $data);
    }

    public function test_reservations_pagination_meta_and_page_size_cap(): void
    {
        Sanctum::actingAs($this->ownerA);

        $client = Client::create([
            'spa_id'    => $this->spaA->id,
            'full_name' => 'Regular Client',
            'phone'     => '123456789',
        ]);

        for ($i = 1; $i <= 30; $i++) {
            Reservation::create([
                'spa_id'       => $this->spaA->id,
                'client_id'    => $client->id,
                'service_id'   => $this->serviceA->id,
                'therapist_id' => $this->therapistA1->id,
                'start_time'   => now()->addDays($i)->format('Y-m-d 10:00:00'),
                'end_time'     => now()->addDays($i)->format('Y-m-d 11:00:00'),
                'status'       => 'confirmed',
                'total_price'  => 150.00,
            ]);
        }

        // Default pagination: per_page 25
        $res = $this->get('/api/reservations?page=1');
        $res->assertStatus(200);
        $res->assertHeaderMissing('X-Legacy-Unpaginated');
        $json = $res->json();
        $this->assertArrayHasKey('data', $json);
        $this->assertArrayHasKey('current_page', $json);
        $this->assertArrayHasKey('last_page', $json);
        $this->assertArrayHasKey('total', $json);
        $this->assertEquals(25, count($json['data']));
        $this->assertEquals(30, $json['total']);
        $this->assertEquals(2, $json['last_page']);

        // Custom per_page: 10
        $res10 = $this->get('/api/reservations?page=1&per_page=10');
        $res10->assertStatus(200);
        $this->assertCount(10, $res10->json('data'));

        // Max cap: per_page=1000 is capped to 100
        $resOver = $this->get('/api/reservations?page=1&per_page=1000');
        $resOver->assertStatus(200);
        $this->assertEquals(100, $resOver->json('per_page'));
    }

    public function test_reservations_status_filter(): void
    {
        Sanctum::actingAs($this->ownerA);

        $client = Client::create(['spa_id' => $this->spaA->id, 'full_name' => 'Status Client', 'phone' => '123']);

        Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $client->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => now()->addHour(),
            'end_time'    => now()->addHours(2),
            'status'      => 'pending',
            'total_price' => 150,
        ]);

        Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $client->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => now()->addHours(3),
            'end_time'    => now()->addHours(4),
            'status'      => 'completed',
            'total_price' => 150,
        ]);

        $res = $this->get('/api/reservations?status=pending&page=1');
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('data'));
        $this->assertEquals('pending', $res->json('data.0.status'));
    }

    public function test_reservations_therapist_and_client_filters_with_tenant_isolation(): void
    {
        Sanctum::actingAs($this->ownerA);

        $clientA = Client::create(['spa_id' => $this->spaA->id, 'full_name' => 'Client A', 'phone' => '111']);
        $clientB = Client::create(['spa_id' => $this->spaB->id, 'full_name' => 'Client B', 'phone' => '222']);

        $resA = Reservation::create([
            'spa_id'       => $this->spaA->id,
            'client_id'    => $clientA->id,
            'service_id'   => $this->serviceA->id,
            'therapist_id' => $this->therapistA1->id,
            'start_time'   => now()->addHour(),
            'end_time'     => now()->addHours(2),
            'status'       => 'confirmed',
            'total_price'  => 150,
        ]);

        // Filter with own therapist succeeds
        $resOwn = $this->get("/api/reservations?therapist_id={$this->therapistA1->id}&page=1");
        $resOwn->assertStatus(200);
        $this->assertCount(1, $resOwn->json('data'));

        // Filter with foreign therapist returns 422
        $resForeign = $this->get("/api/reservations?therapist_id={$this->therapistB->id}&page=1");
        $resForeign->assertStatus(422);
        $resForeign->assertJsonValidationErrors(['therapist_id']);

        // Filter with foreign client returns 422
        $resForeignClient = $this->get("/api/reservations?client_id={$clientB->id}&page=1");
        $resForeignClient->assertStatus(422);
        $resForeignClient->assertJsonValidationErrors(['client_id']);
    }

    public function test_reservations_date_range_inclusive_edges(): void
    {
        Sanctum::actingAs($this->ownerA);

        $client = Client::create(['spa_id' => $this->spaA->id, 'full_name' => 'Edge Client', 'phone' => '123']);

        $targetDate = '2026-12-15';

        // Appointment at the beginning of target date
        $resEarly = Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $client->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => "{$targetDate} 08:00:00",
            'end_time'    => "{$targetDate} 09:00:00",
            'status'      => 'confirmed',
            'total_price' => 150,
        ]);

        // Appointment at the end of target date
        $resLate = Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $client->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => "{$targetDate} 21:30:00",
            'end_time'    => "{$targetDate} 22:30:00",
            'status'      => 'confirmed',
            'total_price' => 150,
        ]);

        // Appointment on next day
        $resNextDay = Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $client->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => '2026-12-16 10:00:00',
            'end_time'    => '2026-12-16 11:00:00',
            'status'      => 'confirmed',
            'total_price' => 150,
        ]);

        // Filtering for exactly targetDate inclusive
        $res = $this->get("/api/reservations?from={$targetDate}&to={$targetDate}&page=1");
        $res->assertStatus(200);
        $ids = collect($res->json('data'))->pluck('id');
        $this->assertContains($resEarly->id, $ids);
        $this->assertContains($resLate->id, $ids);
        $this->assertNotContains($resNextDay->id, $ids);

        // Invalid date range (to before from) returns 422
        $invalid = $this->get('/api/reservations?from=2026-12-20&to=2026-12-10&page=1');
        $invalid->assertStatus(422);
    }

    public function test_search_with_wildcards_escaped(): void
    {
        Sanctum::actingAs($this->ownerA);

        $c1 = Client::create(['spa_id' => $this->spaA->id, 'full_name' => '100% Pure', 'phone' => '111']);
        $c2 = Client::create(['spa_id' => $this->spaA->id, 'full_name' => 'Pure Regular', 'phone' => '222']);
        $c3 = Client::create(['spa_id' => $this->spaA->id, 'full_name' => 'User_Underscore', 'phone' => '333']);
        $c4 = Client::create(['spa_id' => $this->spaA->id, 'full_name' => 'User Regular', 'phone' => '444']);

        // Searching '%' should only return '100% Pure', not everything
        $resPercent = $this->get('/api/clients?search=%&page=1');
        $resPercent->assertStatus(200);
        $names = collect($resPercent->json('data'))->pluck('full_name');
        $this->assertContains('100% Pure', $names);
        $this->assertNotContains('Pure Regular', $names);

        // Searching '_' should only return 'User_Underscore'
        $resUnderscore = $this->get('/api/clients?search=_&page=1');
        $resUnderscore->assertStatus(200);
        $namesU = collect($resUnderscore->json('data'))->pluck('full_name');
        $this->assertContains('User_Underscore', $namesU);
        $this->assertNotContains('User Regular', $namesU);
    }

    public function test_whitelisted_sorting_and_stable_ordering_across_pages(): void
    {
        Sanctum::actingAs($this->ownerA);

        for ($i = 1; $i <= 10; $i++) {
            Client::create([
                'spa_id'    => $this->spaA->id,
                'full_name' => sprintf('Client %02d', $i),
                'phone'     => (string) (1000 + $i),
            ]);
        }

        // Page 1 with per_page=5
        $p1 = $this->get('/api/clients?page=1&per_page=5&sort=full_name&direction=asc');
        $p1->assertStatus(200);
        $idsP1 = collect($p1->json('data'))->pluck('id');

        // Page 2 with per_page=5
        $p2 = $this->get('/api/clients?page=2&per_page=5&sort=full_name&direction=asc');
        $p2->assertStatus(200);
        $idsP2 = collect($p2->json('data'))->pluck('id');

        $this->assertCount(5, $idsP1);
        $this->assertCount(5, $idsP2);
        // Stable ordering: no overlap between pages
        $this->assertEmpty($idsP1->intersect($idsP2));

        // Invalid sort column returns 422
        $invalid = $this->get('/api/clients?sort=nonexistent&page=1');
        $invalid->assertStatus(422);
    }

    public function test_reservations_query_count_stays_constant_across_page_sizes(): void
    {
        Sanctum::actingAs($this->ownerA);

        $client = Client::create(['spa_id' => $this->spaA->id, 'full_name' => 'Query Client', 'phone' => '123']);

        for ($i = 1; $i <= 10; $i++) {
            Reservation::create([
                'spa_id'       => $this->spaA->id,
                'client_id'    => $client->id,
                'service_id'   => $this->serviceA->id,
                'therapist_id' => $this->therapistA1->id,
                'start_time'   => now()->addDays($i)->format('Y-m-d 10:00:00'),
                'end_time'     => now()->addDays($i)->format('Y-m-d 11:00:00'),
                'status'       => 'confirmed',
                'total_price'  => 150.00,
            ]);
        }

        // Warm up throttled user activity tracking before counting queries
        $this->get('/api/user')->assertStatus(200);

        // Measure query count for per_page = 2 vs per_page = 8
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->get('/api/reservations?page=1&per_page=2')->assertStatus(200);
        $queriesPage2 = $queries;

        $queries = 0;
        $this->get('/api/reservations?page=1&per_page=8')->assertStatus(200);
        $queriesPage8 = $queries;

        // N+1 check: queries count should be constant regardless of number of items on page
        $this->assertGreaterThan(0, $queriesPage2);
        $this->assertEquals($queriesPage2, $queriesPage8);
    }

    public function test_staff_and_therapists_pagination_and_all_flag(): void
    {
        Sanctum::actingAs($this->ownerA);

        // Therapists: default returns active only
        $resActive = $this->get('/api/therapists?page=1&per_page=10');
        $resActive->assertStatus(200);
        $namesActive = collect($resActive->json('data'))->pluck('name');
        $this->assertContains('Therapist Alice', $namesActive);
        $this->assertNotContains('Therapist Amber', $namesActive);

        // Therapists with ?all=1 returns both active and inactive
        $resAll = $this->get('/api/therapists?all=1&page=1&per_page=10');
        $resAll->assertStatus(200);
        $namesAll = collect($resAll->json('data'))->pluck('name');
        $this->assertContains('Therapist Alice', $namesAll);
        $this->assertContains('Therapist Amber', $namesAll);
    }

    public function test_validation_errors_are_422_without_accept_header(): void
    {
        Sanctum::actingAs($this->ownerA);

        // Call without Accept: application/json header
        $res = $this->withHeaders(['Accept' => '*/*'])->get('/api/reservations?per_page=invalid');
        $res->assertStatus(422);
        $res->assertJsonStructure(['message', 'errors']);
    }

    public function test_dashboard_summary_aggregates_and_tenant_isolation(): void
    {
        Sanctum::actingAs($this->ownerA);

        $clientA = Client::create(['spa_id' => $this->spaA->id, 'full_name' => 'Dash Client A', 'phone' => '111']);
        $clientB = Client::create(['spa_id' => $this->spaB->id, 'full_name' => 'Dash Client B', 'phone' => '222']);

        // Today's confirmed reservation for Spa A
        Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $clientA->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => now()->format('Y-m-d 10:00:00'),
            'end_time'    => now()->format('Y-m-d 11:00:00'),
            'status'      => 'confirmed',
            'total_price' => 150.00,
        ]);

        // Today's completed reservation for Spa A (counts towards revenue)
        Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $clientA->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => now()->format('Y-m-d 12:00:00'),
            'end_time'    => now()->format('Y-m-d 13:00:00'),
            'status'      => 'completed',
            'total_price' => 200.00,
        ]);

        // Upcoming pending reservation for Spa A
        Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $clientA->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => now()->addDays(2)->format('Y-m-d 14:00:00'),
            'end_time'    => now()->addDays(2)->format('Y-m-d 15:00:00'),
            'status'      => 'pending',
            'total_price' => 150.00,
        ]);

        // Reservation for Spa B (should NEVER bleed into Spa A's summary)
        Reservation::create([
            'spa_id'      => $this->spaB->id,
            'client_id'   => $clientB->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => now()->format('Y-m-d 10:00:00'),
            'end_time'    => now()->format('Y-m-d 11:00:00'),
            'status'      => 'completed',
            'total_price' => 999.00,
        ]);

        $res = $this->get('/api/dashboard/summary');
        $res->assertStatus(200);

        $json = $res->json();
        $this->assertEquals(2, $json['today_reservations_count']);
        $this->assertEquals(200.00, $json['revenue']);
        $this->assertEquals(1, $json['total_clients']);
        $this->assertEquals(3, $json['total_reservations']);
        $this->assertEquals(1, $json['counts_by_status']['confirmed']);
        $this->assertEquals(1, $json['counts_by_status']['completed']);
        $this->assertEquals(1, $json['counts_by_status']['pending']);
        $this->assertEquals(0, $json['counts_by_status']['cancelled']);

        // Staff user can call summary but revenue is null following price-visibility rules
        $staffA = User::create([
            'name'      => 'Staff Member',
            'email'     => 'staff@alpha.test',
            'password'  => Hash::make('password123'),
            'spa_id'    => $this->spaA->id,
            'role'      => 'staff',
            'is_active' => true,
        ]);
        Sanctum::actingAs($staffA);
        $resStaff = $this->get('/api/dashboard/summary');
        $resStaff->assertStatus(200);
        $this->assertNull($resStaff->json('revenue'));
        $this->assertEquals(2, $resStaff->json('today_reservations_count'));
    }

    public function test_dashboard_summary_spa_timezone_alignment(): void
    {
        Sanctum::actingAs($this->ownerA);

        $client = Client::create(['spa_id' => $this->spaA->id, 'full_name' => 'Tz Client', 'phone' => '123']);

        // 1. 2026-11-23 23:30:00 UTC must count as Nov 24 (00:30 local in Africa/Casablanca) for "today":
        Carbon::setTestNow(Carbon::parse('2026-11-23 23:30:00', 'UTC'));

        $resNov24 = Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $client->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => '2026-11-24 00:30:00',
            'end_time'    => '2026-11-24 01:30:00',
            'status'      => 'confirmed',
            'total_price' => 100.00,
        ]);

        $summaryToday = $this->get('/api/dashboard/summary')->json();
        $this->assertEquals(1, $summaryToday['today_reservations_count']);

        // 2. A reservation at 15:30 local must be "upcoming" at 14:00 local and not at 16:00 local:
        $resUpcoming = Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $client->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => '2026-11-24 15:30:00',
            'end_time'    => '2026-11-24 16:30:00',
            'status'      => 'confirmed',
            'total_price' => 150.00,
        ]);

        // At 14:00 local (13:00 UTC):
        Carbon::setTestNow(Carbon::parse('2026-11-24 13:00:00', 'UTC'));
        $summaryAt14 = $this->get('/api/dashboard/summary')->json();
        $this->assertEquals(1, $summaryAt14['upcoming_count']);

        // At 16:00 local (15:00 UTC):
        Carbon::setTestNow(Carbon::parse('2026-11-24 15:00:00', 'UTC'));
        $summaryAt16 = $this->get('/api/dashboard/summary')->json();
        $this->assertEquals(0, $summaryAt16['upcoming_count']);

        // 3. Month boundary (e.g. 2026-11-30 23:30 UTC) rolls into December for the default range:
        Carbon::setTestNow(Carbon::parse('2026-11-30 23:30:00', 'UTC'));

        // Completed reservation in November (2026-11-30 20:00:00 local)
        Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $client->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => '2026-11-30 20:00:00',
            'end_time'    => '2026-11-30 21:00:00',
            'status'      => 'completed',
            'total_price' => 500.00,
        ]);

        // Completed reservation in December (2026-12-01 00:15:00 local)
        Reservation::create([
            'spa_id'      => $this->spaA->id,
            'client_id'   => $client->id,
            'service_id'  => $this->serviceA->id,
            'start_time'  => '2026-12-01 00:15:00',
            'end_time'    => '2026-12-01 01:15:00',
            'status'      => 'completed',
            'total_price' => 300.00,
        ]);

        $summaryDec = $this->get('/api/dashboard/summary')->json();
        $this->assertEquals(300.00, $summaryDec['revenue']);

        Carbon::setTestNow();
    }

    public function test_reservation_naive_datetime_serialization_and_roundtrip(): void
    {
        Sanctum::actingAs($this->ownerA);

        $client = Client::create(['spa_id' => $this->spaA->id, 'full_name' => 'Serial Client', 'phone' => '12345']);

        // (a) POST a reservation with start_time "2026-11-23 14:00:00" and assert response has "2026-11-23T14:00:00" with no Z
        $postRes = $this->postJson('/api/reservations', [
            'client_id'    => $client->id,
            'service_id'   => $this->serviceA->id,
            'therapist_id' => $this->therapistA1->id,
            'start_time'   => '2026-11-23 14:00:00',
            'end_time'     => '2026-11-23 15:00:00',
            'total_price'  => 150.00,
        ]);

        $postRes->assertStatus(201);
        $this->assertEquals('2026-11-23T14:00:00', $postRes->json('reservation.start_time'));
        $this->assertEquals('2026-11-23T15:00:00', $postRes->json('reservation.end_time'));
        $this->assertStringNotContainsString('Z', $postRes->json('reservation.start_time'));

        $resId = $postRes->json('reservation.id');

        // GET endpoint also returns "2026-11-23T14:00:00" with no Z
        $getRes = $this->get("/api/reservations/{$resId}");
        $getRes->assertStatus(200);
        $this->assertEquals('2026-11-23T14:00:00', $getRes->json('start_time'));
        $this->assertEquals('2026-11-23T15:00:00', $getRes->json('end_time'));
        $this->assertStringNotContainsString('Z', $getRes->json('start_time'));

        // (b) PATCH the same reservation with the exact string it returned and assert stored time is unchanged (round trip, repeat twice)
        for ($i = 0; $i < 2; $i++) {
            $returnedStart = $getRes->json('start_time');
            $returnedEnd = $getRes->json('end_time');

            $patchRes = $this->patchJson("/api/reservations/{$resId}", [
                'start_time' => $returnedStart,
                'end_time'   => $returnedEnd,
            ]);
            $patchRes->assertStatus(200);
            $this->assertEquals('2026-11-23T14:00:00', $patchRes->json('reservation.start_time'));
            $this->assertEquals('2026-11-23T15:00:00', $patchRes->json('reservation.end_time'));

            // Check database raw value directly
            $rawDb = DB::table('reservations')->where('id', $resId)->first();
            $this->assertStringStartsWith('2026-11-23 14:00:00', (string) $rawDb->start_time);
            $this->assertStringStartsWith('2026-11-23 15:00:00', (string) $rawDb->end_time);

            $getRes = $this->get("/api/reservations/{$resId}");
        }

        // (c) The API still accepts both "2026-11-23 14:00:00" and "2026-11-23T14:00:00" on input
        $patchWithSpace = $this->patchJson("/api/reservations/{$resId}", [
            'start_time' => '2026-11-23 16:00:00',
            'end_time'   => '2026-11-23 17:00:00',
        ]);
        $patchWithSpace->assertStatus(200);
        $this->assertEquals('2026-11-23T16:00:00', $patchWithSpace->json('reservation.start_time'));

        $patchWithT = $this->patchJson("/api/reservations/{$resId}", [
            'start_time' => '2026-11-23T18:00:00',
            'end_time'   => '2026-11-23T19:00:00',
        ]);
        $patchWithT->assertStatus(200);
        $this->assertEquals('2026-11-23T18:00:00', $patchWithT->json('reservation.start_time'));

        // (d) A reservation nested under a client or therapist response has the same format
        $clientWithReservations = Client::with('reservations')->find($client->id);
        $clientJson = $clientWithReservations->toArray();
        $this->assertEquals('2026-11-23T18:00:00', $clientJson['reservations'][0]['start_time']);
        $this->assertStringNotContainsString('Z', $clientJson['reservations'][0]['start_time']);

        $therapistWithReservations = Therapist::with('reservations')->find($this->therapistA1->id);
        $therapistJson = $therapistWithReservations->toArray();
        $this->assertEquals('2026-11-23T18:00:00', $therapistJson['reservations'][0]['start_time']);
        $this->assertStringNotContainsString('Z', $therapistJson['reservations'][0]['start_time']);
    }
}
