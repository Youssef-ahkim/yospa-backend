<?php

namespace Tests\Feature;

use App\Models\Spa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CookieAuthTest extends TestCase
{
    use RefreshDatabase;

    private Spa $spa;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->spa = Spa::create([
            'name' => 'Cookie Auth Spa',
            'slug' => 'cookie-auth-spa',
        ]);

        $this->owner = User::create([
            'spa_id'    => $this->spa->id,
            'name'      => 'Cookie Owner',
            'email'     => 'cookie-owner@yospa.test',
            'password'  => bcrypt('password123'),
            'role'      => 'owner',
            'is_active' => true,
        ]);
    }

    public function test_login_sets_httponly_cookie_and_authenticates_subsequent_requests(): void
    {
        $loginResponse = $this->postJson('/api/login', [
            'email'    => $this->owner->email,
            'password' => 'password123',
        ]);

        $loginResponse->assertStatus(200);
        $token = $loginResponse->json('token');
        $this->assertNotEmpty($token);

        // Verify HttpOnly, SameSite=Lax cookie is attached
        $cookies = $loginResponse->headers->getCookies();
        $sessionCookie = collect($cookies)->first(fn ($c) => $c->getName() === 'yospa_session_token');

        $this->assertNotNull($sessionCookie, 'Expected yospa_session_token cookie on login response');
        $this->assertSame($token, $sessionCookie->getValue());
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $sessionCookie->getSameSite()));
        $this->assertSame('/', $sessionCookie->getPath());

        // Subsequent request with ONLY the cookie (no Authorization header) succeeds
        $userResponse = $this->withCredentials()
            ->withUnencryptedCookie('yospa_session_token', $token)
            ->getJson('/api/user');

        $userResponse->assertStatus(200)
            ->assertJsonPath('id', $this->owner->id)
            ->assertJsonPath('email', $this->owner->email);
    }

    public function test_logout_revokes_token_and_clears_session_cookie(): void
    {
        $loginResponse = $this->postJson('/api/login', [
            'email'    => $this->owner->email,
            'password' => 'password123',
        ]);

        $token = $loginResponse->json('token');

        $logoutResponse = $this->withCredentials()
            ->withUnencryptedCookie('yospa_session_token', $token)
            ->postJson('/api/logout');

        $logoutResponse->assertStatus(200)
            ->assertJson(['message' => 'Logged out successfully']);

        // Verify the cookie is cleared (expired in the past)
        $cookies = $logoutResponse->headers->getCookies();
        $clearedCookie = collect($cookies)->first(fn ($c) => $c->getName() === 'yospa_session_token');
        $this->assertNotNull($clearedCookie, 'Expected yospa_session_token cookie to be expired on logout');
        $this->assertLessThanOrEqual(time(), $clearedCookie->getExpiresTime());

        // Reset auth guards and confirm the revoked token can no longer authenticate
        auth()->forgetGuards();

        $afterLogout = $this->withCredentials()
            ->withUnencryptedCookie('yospa_session_token', $token)
            ->getJson('/api/user');
        $afterLogout->assertStatus(401);
    }

    public function test_cors_preflight_allows_credentials_for_allowed_origin(): void
    {
        config(['cors.allowed_origins' => ['https://yospa.ma']]);

        $response = $this->call(
            'OPTIONS',
            '/api/login',
            [],
            [],
            [],
            [
                'HTTP_ORIGIN' => 'https://yospa.ma',
                'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
                'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'Content-Type',
            ]
        );

        $this->assertSame('https://yospa.ma', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
    }
}
