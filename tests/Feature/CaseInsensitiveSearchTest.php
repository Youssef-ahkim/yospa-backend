<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Reservation;
use App\Models\Service;
use App\Models\Spa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CaseInsensitiveSearchTest extends TestCase
{
    use RefreshDatabase;

    private Spa $spa;
    private User $owner;
    private Client $lina;
    private Client $otherClient;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->spa = Spa::create([
            'name' => 'Atlas Wellness Spa',
            'slug' => 'atlas-wellness-spa',
        ]);

        $this->owner = User::create([
            'spa_id'    => $this->spa->id,
            'name'      => 'Salma Bennani',
            'email'     => 'salma@atlas-spa.test',
            'password'  => bcrypt('password123'),
            'role'      => 'owner',
            'is_active' => true,
        ]);

        $this->lina = Client::create([
            'spa_id'    => $this->spa->id,
            'full_name' => 'Lina Filali',
            'phone'     => '+212600112233',
            'email'     => 'Lina.Filali@Example.com',
        ]);

        $this->otherClient = Client::create([
            'spa_id'    => $this->spa->id,
            'full_name' => 'Youssef Amrani',
            'phone'     => '+212600998877',
            'email'     => 'youssef@example.com',
        ]);

        $this->service = Service::create([
            'spa_id'           => $this->spa->id,
            'name'             => 'Hammam Royal',
            'duration_minutes' => 60,
            'price'            => 350,
            'is_active'        => true,
        ]);

        Reservation::create([
            'spa_id'      => $this->spa->id,
            'client_id'   => $this->lina->id,
            'service_id'  => $this->service->id,
            'start_time'  => now()->addDay()->setTime(10, 0),
            'end_time'    => now()->addDay()->setTime(11, 0),
            'status'      => 'confirmed',
            'total_price' => 350,
        ]);

        Reservation::create([
            'spa_id'      => $this->spa->id,
            'client_id'   => $this->otherClient->id,
            'service_id'  => $this->service->id,
            'start_time'  => now()->addDay()->setTime(14, 0),
            'end_time'    => now()->addDay()->setTime(15, 0),
            'status'      => 'confirmed',
            'total_price' => 350,
        ]);
    }

    public function test_clients_search_is_case_insensitive_and_uses_lower_sql(): void
    {
        Sanctum::actingAs($this->owner);

        DB::enableQueryLog();
        $lowerRes = $this->getJson('/api/clients?search=lina&page=1');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $lowerRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.full_name', 'Lina Filali');

        // Confirm PostgreSQL-safe LOWER(...) LIKE query is generated
        $clientSearchSql = collect($queries)
            ->pluck('query')
            ->first(fn (string $sql) => str_contains($sql, 'LOWER(full_name) LIKE'));
        $this->assertNotNull($clientSearchSql, 'Expected clients search SQL to use LOWER(full_name) LIKE');

        // Multi-word full-name search in lowercase and uppercase
        $this->getJson('/api/clients?search=lina+filali&page=1')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->lina->id);

        $this->getJson('/api/clients?search=LINA+FILALI&page=1')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->lina->id);
    }

    public function test_reservations_search_is_case_insensitive_and_uses_lower_sql(): void
    {
        Sanctum::actingAs($this->owner);

        DB::enableQueryLog();
        $res = $this->getJson('/api/reservations?search=lina&page=1');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.client.full_name', 'Lina Filali');

        // Confirm PostgreSQL-safe LOWER(...) LIKE query is generated
        $resSearchSql = collect($queries)
            ->pluck('query')
            ->first(fn (string $sql) => str_contains($sql, 'LOWER(full_name) LIKE'));
        $this->assertNotNull($resSearchSql, 'Expected reservations search SQL to use LOWER(full_name) LIKE');

        // Multi-word lowercase search
        $this->getJson('/api/reservations?search=lina+filali&page=1')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.client.id', $this->lina->id);
    }
}
