<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\TestCase;

class McpOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const CLAUDE_REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    protected function setUp(): void
    {
        parent::setUp();

        if (! is_file(storage_path('oauth-private.key')) || ! is_file(storage_path('oauth-public.key'))) {
            $this->artisan('passport:keys', ['--force' => true])->assertSuccessful();
        }
    }

    public function test_unauthenticated_mcp_advertises_oauth_metadata(): void
    {
        $response = $this->mcpInitialize();

        $response->assertUnauthorized();
        $header = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('resource_metadata=', $header);

        $metadata = $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk();
        $metadata->assertJsonPath('resource', url('/mcp'));
        $metadata->assertJsonPath('authorization_servers.0', url('/'));
        $metadata->assertJsonPath('scopes_supported.0', 'mcp:use');

        $server = $this->getJson('/.well-known/oauth-authorization-server')->assertOk();
        $server->assertJsonPath('registration_endpoint', url('/oauth/register'));
        $server->assertJsonPath('code_challenge_methods_supported.0', 'S256');
        $this->assertContains('authorization_code', $server->json('grant_types_supported'));
        $this->assertContains('refresh_token', $server->json('grant_types_supported'));
    }

    public function test_registration_allows_claude_and_cursor_and_rejects_other_sites(): void
    {
        $claude = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => [self::CLAUDE_REDIRECT],
        ])->assertCreated();

        $claude->assertJsonPath('token_endpoint_auth_method', 'none');
        $this->assertContains(self::CLAUDE_REDIRECT, $claude->json('redirect_uris'));

        $cursor = $this->postJson('/oauth/register', [
            'client_name' => 'Cursor',
            'redirect_uris' => [
                'cursor://anysphere.cursor-mcp/oauth/callback',
                'https://www.cursor.com/agents/mcp/oauth/callback',
                'http://localhost:8787/callback',
            ],
        ])->assertCreated();

        $this->assertCount(3, $cursor->json('redirect_uris'));

        $this->postJson('/oauth/register', [
            'client_name' => 'Evil',
            'redirect_uris' => ['https://evil.example/callback'],
        ])->assertStatus(400);

        $this->postJson('/oauth/register', [
            'client_name' => 'Evil cursor',
            'redirect_uris' => ['cursor://evil.example/callback'],
        ])->assertStatus(400);
    }

    public function test_public_client_must_use_pkce_and_guest_is_sent_to_login(): void
    {
        $clientId = $this->registerClaudeClient();
        $user = User::factory()->create();

        $withoutPkce = $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::CLAUDE_REDIRECT,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'state-1',
        ]));

        $withoutPkce->assertStatus(400);
        $this->assertStringContainsString('invalid_request', $withoutPkce->getContent());
    }

    public function test_guest_authorize_redirects_to_login(): void
    {
        $clientId = $this->registerClaudeClient();

        $this->get('/oauth/authorize?'.http_build_query($this->authorizeQuery($clientId, $this->pkce()['challenge'])))
            ->assertRedirect('/login');
    }

    public function test_user_can_approve_and_call_mcp_until_they_disconnect(): void
    {
        $clientId = $this->registerClaudeClient();
        $user = User::factory()->create(['name' => 'Natalka']);
        $pkce = $this->pkce();

        $page = $this->actingAs($user)->get('/oauth/authorize?'.http_build_query(
            $this->authorizeQuery($clientId, $pkce['challenge'])
        ));

        $page->assertOk();
        $page->assertSee($user->email);
        $page->assertSee('claude.ai');
        $page->assertSee(__('mcp_oauth.allow', [], 'ru'));
        $page->assertDontSee('code=');

        preg_match('/name="auth_token" value="([^"]+)"/', $page->getContent(), $matches);
        $this->assertNotEmpty($matches[1] ?? null);

        $approved = $this->actingAs($user)->post('/oauth/authorize', [
            'state' => '',
            'client_id' => $clientId,
            'auth_token' => $matches[1],
        ]);

        $approved->assertRedirect();
        $location = (string) $approved->headers->get('Location');
        $this->assertStringStartsWith(self::CLAUDE_REDIRECT, $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? null);

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::CLAUDE_REDIRECT,
            'code' => $query['code'],
            'code_verifier' => $pkce['verifier'],
        ])->assertOk();

        $access = $tokens->json('access_token');
        $refresh = $tokens->json('refresh_token');
        $this->assertIsString($access);
        $this->assertIsString($refresh);

        $this->mcpInitialize($access)
            ->assertOk()
            ->assertSee('Task Tracker AVANT');

        $rotated = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id' => $clientId,
        ])->assertOk();

        $this->assertNotSame($refresh, $rotated->json('refresh_token'));
        $reused = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id' => $clientId,
        ]);
        $reused->assertStatus(400);
        $this->assertSame('invalid_grant', $reused->json('error'));

        $this->actingAs($user)
            ->get('/profile')
            ->assertOk()
            ->assertSee(__('api_token.mcp_disconnect', [], 'ru'));

        Volt::actingAs($user)->test('profile.api-tokens')->call('revokeMcpClient', $clientId);

        $this->actingAs($user)
            ->get('/profile')
            ->assertDontSee(__('api_token.mcp_disconnect', [], 'ru'));

        $this->assertDatabaseHas('oauth_access_tokens', [
            'client_id' => $clientId,
            'user_id' => $user->id,
            'revoked' => true,
        ]);

        $this->app['auth']->forgetGuards();

        $this->mcpInitialize($rotated->json('access_token'))->assertUnauthorized();
    }

    public function test_existing_sanctum_token_still_calls_mcp(): void
    {
        $user = User::factory()->create();
        $plain = $user->createToken('cursor-laptop')->plainTextToken;

        $this->mcpInitialize($plain)
            ->assertOk()
            ->assertSee('Task Tracker AVANT');
    }

    public function test_deactivated_user_cannot_use_oauth_token(): void
    {
        $clientId = $this->registerClaudeClient();
        $user = User::factory()->create();
        $access = $this->issueAccessToken($user, $clientId);

        $user->update(['is_active' => false]);

        $this->mcpInitialize($access)->assertForbidden();
    }

    private function registerClaudeClient(): string
    {
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => [self::CLAUDE_REDIRECT],
        ])->assertCreated();

        return (string) $response->json('client_id');
    }

    /**
     * @return array{verifier: string, challenge: string}
     */
    private function pkce(): array
    {
        $verifier = bin2hex(random_bytes(32));

        return [
            'verifier' => $verifier,
            'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function authorizeQuery(string $clientId, string $challenge): array
    {
        return [
            'client_id' => $clientId,
            'redirect_uri' => self::CLAUDE_REDIRECT,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'state-1',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ];
    }

    private function issueAccessToken(User $user, string $clientId): string
    {
        $pkce = $this->pkce();
        $page = $this->actingAs($user)->get('/oauth/authorize?'.http_build_query(
            $this->authorizeQuery($clientId, $pkce['challenge'])
        ));
        preg_match('/name="auth_token" value="([^"]+)"/', $page->getContent(), $matches);

        $approved = $this->actingAs($user)->post('/oauth/authorize', [
            'state' => '',
            'client_id' => $clientId,
            'auth_token' => $matches[1],
        ]);
        parse_str((string) parse_url((string) $approved->headers->get('Location'), PHP_URL_QUERY), $query);

        return (string) $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::CLAUDE_REDIRECT,
            'code' => $query['code'],
            'code_verifier' => $pkce['verifier'],
        ])->assertOk()->json('access_token');
    }

    private function mcpInitialize(?string $token = null): TestResponse
    {
        $request = $token === null ? $this : $this->withToken($token);

        return $request->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-03-26',
                'capabilities' => new \stdClass,
                'clientInfo' => ['name' => 'test', 'version' => '0'],
            ],
        ]);
    }
}
