<?php

namespace Tests\Feature;

use App\Mail\NewQuoteRequestMail;
use App\Models\QuoteRequest;
use App\Models\Spa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuoteRequestTest extends TestCase
{
    use RefreshDatabase;

    private Spa $spa;
    private User $owner;
    private User $superuser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->spa = Spa::create([
            'name' => 'Riad Serenity Spa',
            'slug' => 'riad-serenity-spa',
        ]);

        $this->owner = User::create([
            'spa_id'    => $this->spa->id,
            'name'      => 'Salma Bennani',
            'email'     => 'owner@riad-serenity.test',
            'password'  => bcrypt('password123'),
            'role'      => 'owner',
            'is_active' => true,
        ]);

        $this->superuser = User::create([
            'spa_id'    => null,
            'name'      => 'YoSpa Superuser',
            'email'     => 'super@yospa.test',
            'password'  => bcrypt('SuperSecret123!'),
            'role'      => 'superuser',
            'is_active' => true,
        ]);
    }

    public function test_public_submission_creates_sanitized_quote_request_with_new_status(): void
    {
        $ip = '198.51.100.10';
        RateLimiter::clear('quote-10m|' . $ip);
        RateLimiter::clear('quote-1h|' . $ip);

        $response = $this->withServerVariables([
            'REMOTE_ADDR'     => $ip,
            'HTTP_USER_AGENT' => 'YoSpaTestBrowser/1.0',
        ])->postJson('/api/quote-requests', [
            'full_name'      => '  <b>Karim</b> El Fassi  ',
            'spa_name'       => '<script>alert(1)</script>Palais Royal Hammam',
            'email'          => 'karim@palais-royal.ma',
            'phone'          => '+212 6 11 22 33 44',
            'city'           => '<i>Marrakech</i>',
            'branches_count' => 3,
            'team_size'      => '15+',
            'plan_interest'  => 'enterprise',
            'message'        => '<img src=x onerror=alert(1)>Need multi-spa setup for 3 hotels.',
            'status'         => 'converted', // must be ignored and forced to 'new'
            'website'        => '', // empty honeypot is allowed
        ]);

        $response->assertStatus(201)
            ->assertExactJson([
                'message' => 'Quote request received successfully.',
                'status'  => 'new',
            ]);

        $record = QuoteRequest::firstOrFail();
        $this->assertSame('Karim El Fassi', $record->full_name);
        $this->assertSame('alert(1)Palais Royal Hammam', $record->spa_name);
        $this->assertSame('karim@palais-royal.ma', $record->email);
        $this->assertSame('+212 6 11 22 33 44', $record->phone);
        $this->assertSame('Marrakech', $record->city);
        $this->assertSame(3, $record->branches_count);
        $this->assertSame('15+', $record->team_size);
        $this->assertSame('enterprise', $record->plan_interest);
        $this->assertSame('Need multi-spa setup for 3 hotels.', $record->message);
        $this->assertSame('new', $record->status);
        $this->assertSame($ip, $record->ip_address);
        $this->assertSame('YoSpaTestBrowser/1.0', $record->user_agent);
        $this->assertNull($record->contacted_at);
    }

    public function test_honeypot_fields_reject_bot_submissions_with_422(): void
    {
        $ip = '198.51.100.11';
        RateLimiter::clear('quote-10m|' . $ip);
        RateLimiter::clear('quote-1h|' . $ip);

        $payload = [
            'full_name' => 'Bot Name',
            'spa_name'  => 'Spam Spa',
            'email'     => 'bot@spam.example',
            'phone'     => '+212600000000',
            'website'   => 'https://spam.example',
        ];

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/quote-requests', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['website']);

        unset($payload['website']);
        $payload['company_url'] = 'https://evil.example';

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/quote-requests', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['company_url']);

        $this->assertDatabaseCount('quote_requests', 0);
    }

    public function test_public_quote_request_rate_limit_blocks_fourth_request_in_ten_minutes(): void
    {
        $ip = '198.51.100.12';
        RateLimiter::clear('quote-10m|' . $ip);
        RateLimiter::clear('quote-1h|' . $ip);

        for ($i = 1; $i <= 3; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/quote-requests', [
                    'full_name' => "Lead {$i}",
                    'spa_name'  => "Spa {$i}",
                    'email'     => "lead{$i}@yospa.test",
                    'phone'     => "+21261234567{$i}",
                ])
                ->assertStatus(201);
        }

        $blocked = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/quote-requests', [
                'full_name' => 'Lead 4',
                'spa_name'  => 'Spa 4',
                'email'     => 'lead4@yospa.test',
                'phone'     => '+212612345674',
            ]);

        $blocked->assertStatus(429)
            ->assertJson(['message' => 'Too many quote requests. Please try again later.']);
        $this->assertTrue($blocked->headers->has('Retry-After'));
    }

    public function test_non_superusers_cannot_access_platform_quote_requests(): void
    {
        $quote = QuoteRequest::create([
            'full_name' => 'Nadia Tazi',
            'spa_name'  => 'Maison Tazi Spa',
            'email'     => 'nadia@tazi.ma',
            'phone'     => '+212611111111',
            'status'    => 'new',
        ]);

        // Unauthenticated -> 401
        $this->getJson('/api/platform/quote-requests')->assertStatus(401);
        $this->patchJson("/api/platform/quote-requests/{$quote->id}", ['status' => 'contacted'])->assertStatus(401);
        $this->deleteJson("/api/platform/quote-requests/{$quote->id}")->assertStatus(401);

        // Tenant owner -> 403
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/platform/quote-requests')->assertStatus(403);
        $this->patchJson("/api/platform/quote-requests/{$quote->id}", ['status' => 'contacted'])->assertStatus(403);
        $this->deleteJson("/api/platform/quote-requests/{$quote->id}")->assertStatus(403);
    }

    public function test_superuser_can_list_search_filter_update_and_delete_quote_requests(): void
    {
        $first = QuoteRequest::create([
            'full_name'      => 'Lina Filali',
            'spa_name'       => 'Atlas Royal Spa',
            'email'          => 'Lina@AtlasRoyal.ma',
            'phone'          => '+212600112233',
            'city'           => 'Casablanca',
            'branches_count' => 2,
            'plan_interest'  => 'enterprise',
            'status'         => 'new',
        ]);

        $second = QuoteRequest::create([
            'full_name'      => 'Omar Chraibi',
            'spa_name'       => 'Oasis Hammam',
            'email'          => 'omar@oasis.ma',
            'phone'          => '+212600998877',
            'city'           => 'Rabat',
            'branches_count' => 1,
            'plan_interest'  => 'premium',
            'status'         => 'contacted',
        ]);

        Sanctum::actingAs($this->superuser);

        // List with status summary counts
        $listRes = $this->getJson('/api/platform/quote-requests');
        $listRes->assertStatus(200)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('per_page', 15)
            ->assertJsonPath('counts.new', 1)
            ->assertJsonPath('counts.contacted', 1)
            ->assertJsonPath('counts.qualified', 0)
            ->assertJsonPath('counts.converted', 0)
            ->assertJsonPath('counts.rejected', 0);

        // Case-insensitive search using LOWER() LIKE
        DB::enableQueryLog();
        $searchRes = $this->getJson('/api/platform/quote-requests?search=casablanca');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $searchRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $first->id);

        $lowerSql = collect($queries)
            ->pluck('query')
            ->first(fn (string $sql) => str_contains($sql, 'LOWER(city) LIKE'));
        $this->assertNotNull($lowerSql, 'Expected case-insensitive LOWER() SQL in platform quote search');

        // Filter by status
        $this->getJson('/api/platform/quote-requests?status=contacted')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $second->id);

        // Update status from 'new' -> 'contacted' sets contacted_at automatically
        $updateRes = $this->patchJson("/api/platform/quote-requests/{$first->id}", [
            'status'      => 'contacted',
            'admin_notes' => 'Called via WhatsApp, demo scheduled for Thursday.',
        ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('status', 'contacted')
            ->assertJsonPath('admin_notes', 'Called via WhatsApp, demo scheduled for Thursday.');

        $first->refresh();
        $this->assertNotNull($first->contacted_at);
        $initialContactedAt = $first->contacted_at->toIso8601String();

        // Subsequent status update preserves initial contacted_at
        $this->patchJson("/api/platform/quote-requests/{$first->id}", [
            'status' => 'qualified',
        ])->assertStatus(200)
            ->assertJsonPath('status', 'qualified');

        $first->refresh();
        $this->assertSame($initialContactedAt, $first->contacted_at->toIso8601String());

        // Delete entry
        $this->deleteJson("/api/platform/quote-requests/{$second->id}")
            ->assertStatus(200)
            ->assertJson(['message' => 'Quote request deleted successfully.']);

        $this->assertDatabaseMissing('quote_requests', ['id' => $second->id]);
    }

    public function test_duplicate_active_email_or_normalized_phone_returns_409_and_rejected_can_reapply(): void
    {
        $ip1 = '198.51.100.21';
        $ip2 = '198.51.100.22';
        $ip3 = '198.51.100.23';
        $ip4 = '198.51.100.24';
        foreach ([$ip1, $ip2, $ip3, $ip4] as $ip) {
            RateLimiter::clear('quote-10m|' . $ip);
            RateLimiter::clear('quote-1h|' . $ip);
        }

        // 1. Initial submission succeeds and stores lowercase email
        $this->withServerVariables(['REMOTE_ADDR' => $ip1])
            ->postJson('/api/quote-requests', [
                'full_name' => 'Salma Bennani',
                'spa_name'  => 'Palais des Sens',
                'email'     => 'Salma@PalaisDesSens.ma',
                'phone'     => '+212 6 12 34 56 78',
            ])
            ->assertStatus(201);

        $existing = QuoteRequest::firstOrFail();
        $this->assertSame('salma@palaisdessens.ma', $existing->email);

        // 2. Duplicate email (uppercase) with different phone -> 409 ALREADY_REQUESTED
        $this->withServerVariables(['REMOTE_ADDR' => $ip2])
            ->postJson('/api/quote-requests', [
                'full_name' => 'Salma Bennani',
                'spa_name'  => 'Palais des Sens',
                'email'     => 'SALMA@PALAISDESSENS.MA',
                'phone'     => '+212699887766',
            ])
            ->assertStatus(409)
            ->assertJson([
                'code' => 'ALREADY_REQUESTED',
            ]);

        // 3. Duplicate phone (compact +2126... and local 06... Moroccan format) with different email -> 409
        $this->withServerVariables(['REMOTE_ADDR' => $ip3])
            ->postJson('/api/quote-requests', [
                'full_name' => 'Salma Second',
                'spa_name'  => 'Palais des Sens 2',
                'email'     => 'other@palaisdessens.ma',
                'phone'     => '+212612345678',
            ])
            ->assertStatus(409)
            ->assertJson([
                'code' => 'ALREADY_REQUESTED',
            ]);

        $this->withServerVariables(['REMOTE_ADDR' => $ip3])
            ->postJson('/api/quote-requests', [
                'full_name' => 'Salma Local Phone',
                'spa_name'  => 'Palais des Sens 2',
                'email'     => 'third@palaisdessens.ma',
                'phone'     => '06 12 34 56 78',
            ])
            ->assertStatus(409)
            ->assertJson([
                'code' => 'ALREADY_REQUESTED',
            ]);

        // 4. Mark existing request as rejected -> fresh submission with same email & phone succeeds
        $existing->update(['status' => 'rejected']);

        $this->withServerVariables(['REMOTE_ADDR' => $ip4])
            ->postJson('/api/quote-requests', [
                'full_name' => 'Salma Bennani',
                'spa_name'  => 'Palais des Sens',
                'email'     => 'salma@palaisdessens.ma',
                'phone'     => '0612345678',
            ])
            ->assertStatus(201);

        $this->assertDatabaseCount('quote_requests', 2);
    }

    public function test_valid_quote_request_sends_email_notification_with_reply_to(): void
    {
        Mail::fake();

        $ip = '198.51.100.30';
        RateLimiter::clear('quote-10m|' . $ip);
        RateLimiter::clear('quote-1h|' . $ip);

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/quote-requests', [
                'full_name'      => 'Yasmine Alaoui',
                'spa_name'       => 'Riad Jasmin Spa',
                'email'          => 'Yasmine@RiadJasmin.ma',
                'phone'          => '+212 6 55 44 33 22',
                'city'           => 'Casablanca',
                'branches_count' => 2,
                'team_size'      => '6-15',
                'plan_interest'  => 'premium',
                'message'        => 'Bonjour, je souhaite une démo cette semaine.',
            ])
            ->assertStatus(201);

        Mail::assertSent(NewQuoteRequestMail::class, function (NewQuoteRequestMail $mail) {
            $rendered = $mail->render();

            return $mail->hasTo('contact@yospa.ma')
                && $mail->hasReplyTo('yasmine@riadjasmin.ma')
                && $mail->hasSubject('Nouvelle demande de devis / démo — Riad Jasmin Spa (premium)')
                && str_contains($rendered, 'Yasmine Alaoui')
                && str_contains($rendered, 'Riad Jasmin Spa')
                && str_contains($rendered, 'Casablanca')
                && str_contains($rendered, 'PREMIUM')
                && str_contains($rendered, '/platform/quotes');
        });
    }

    public function test_duplicate_and_honeypot_submissions_do_not_send_notification_email(): void
    {
        Mail::fake();

        $ip = '198.51.100.31';
        RateLimiter::clear('quote-10m|' . $ip);
        RateLimiter::clear('quote-1h|' . $ip);

        // Pre-existing active request
        QuoteRequest::create([
            'full_name'     => 'Existing Lead',
            'spa_name'      => 'Existing Spa',
            'email'         => 'existing@spa.ma',
            'phone'         => '+212677889900',
            'plan_interest' => 'classic',
            'status'        => 'new',
        ]);

        // Duplicate (409) must NOT send email
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/quote-requests', [
                'full_name' => 'Duplicate Lead',
                'spa_name'  => 'Duplicate Spa',
                'email'     => 'existing@spa.ma',
                'phone'     => '+212611000000',
            ])
            ->assertStatus(409);

        // Honeypot (422) must NOT send email
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/quote-requests', [
                'full_name' => 'Bot Lead',
                'spa_name'  => 'Bot Spa',
                'email'     => 'bot@spam.ma',
                'phone'     => '+212622000000',
                'website'   => 'https://spam.example',
            ])
            ->assertStatus(422);

        Mail::assertNothingSent();
    }
}
