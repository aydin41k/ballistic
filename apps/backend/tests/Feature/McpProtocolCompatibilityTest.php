<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\TokenAbility;
use App\Mcp\Servers\BallisticServer;
use App\Models\AppSetting;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Transport\StdioTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class McpProtocolCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private ?string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['feature_flags' => ['ai_assistant' => true]]);
        $this->token = $this->user->createToken('mcp-compatibility', [TokenAbility::Mcp->value])->plainTextToken;
    }

    public function test_initialise_accepts_2025_11_25(): void
    {
        $this->assertInitialises('2025-11-25');
    }

    public function test_existing_protocol_initialises_at_mcp_endpoint(): void
    {
        $this->assertInitialises('2025-06-18');
    }

    public function test_mcp_route_is_registered_once_at_the_intended_endpoint(): void
    {
        $routes = collect($this->app['router']->getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => in_array('POST', $route->methods(), true));
        $mcpRoutes = $routes->filter(fn (Route $route): bool => in_array('token.mcp', $route->gatherMiddleware(), true));

        $this->assertSame(['mcp'], $mcpRoutes->pluck('uri')->values()->all());
        $this->assertEqualsCanonicalizing([
            'Laravel\\Mcp\\Server\\Middleware\\ReorderJsonAccept',
            'Laravel\\Mcp\\Server\\Middleware\\AddWwwAuthenticateHeader',
            'auth:sanctum',
            'App\\Http\\Middleware\\EnsureAiAssistantEnabled',
            'token.mcp',
            'throttle:mcp',
        ], $mcpRoutes->sole()->gatherMiddleware());
        $this->assertNotNull(app('Laravel\\Mcp\\Server\\Registrar')->getWebServer('mcp'));
        $this->get('/mcp/mcp')->assertNotFound();
        $this->get('/')->assertOk();
    }

    /**
     * Derive the matrix from the installed package, not Ballistic's overrides.
     *
     * @return array<string, array{string}>
     */
    public static function upstreamProtocolVersions(): array
    {
        $server = new class(new StdioTransport('compatibility-provider')) extends Server {};

        return array_combine(
            $server->createContext()->supportedProtocolVersions,
            array_map(fn (string $version): array => [$version], $server->createContext()->supportedProtocolVersions),
        );
    }

    #[DataProvider('upstreamProtocolVersions')]
    public function test_upstream_protocol_preserves_initialisation_and_discovery(string $protocolVersion): void
    {
        $this->startMcpSession($protocolVersion);

        $tools = $this->rpc('tools/list')->json('result.tools');
        $this->assertEqualsCanonicalizing([
            'create_item', 'update_item', 'complete_item', 'delete_item', 'assign_item', 'search_items',
            'create_project', 'update_project', 'create_tag', 'lookup_users', 'update_profile',
        ], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            $this->assertNotEmpty($tool['description']);
            $this->assertSame('object', $tool['inputSchema']['type']);
            $this->assertNotEmpty($tool['inputSchema']['properties']);
        }
        $schemas = array_column($tools, 'inputSchema', 'name');
        $this->assertContains('title', $schemas['create_item']['required']);
        $this->assertContains('id', $schemas['update_item']['required']);
        $this->assertArrayHasKey('notes', $schemas['update_profile']['properties']);

        $resources = $this->rpc('resources/list')->json('result.resources');
        $this->assertEqualsCanonicalizing([
            'ballistic://users/me', 'ballistic://items', 'ballistic://projects', 'ballistic://tags', 'ballistic://connections',
        ], array_column($resources, 'uri'));
        $templates = $this->rpc('resources/templates/list')->json('result.resourceTemplates');
        $this->assertEqualsCanonicalizing([
            'ballistic://items/{itemId}', 'ballistic://projects/{projectId}',
        ], array_column($templates, 'uriTemplate'));
    }

    #[DataProvider('upstreamProtocolVersions')]
    public function test_upstream_protocol_preserves_item_operations_and_ownership(string $protocolVersion): void
    {
        $this->startMcpSession($protocolVersion);
        $foreign = Item::factory()->create(['title' => 'Compatibility foreign item']);
        $before = $foreign->fresh()->getRawOriginal();

        $created = $this->rpc('tools/call', [
            'name' => 'create_item',
            'arguments' => ['title' => 'Compatibility owned item'],
        ]);
        $this->assertFalse($created->json('result.isError') ?? false);
        $item = Item::query()->where('user_id', $this->user->id)->where('title', 'Compatibility owned item')->sole();
        $this->assertModelExists($item);

        $search = $this->content($this->rpc('tools/call', [
            'name' => 'search_items',
            'arguments' => ['search' => 'Compatibility', 'scope' => 'all'],
        ]), 'content');
        $this->assertSame([$item->id], array_column($search['items'], 'id'));

        $items = $this->content($this->rpc('resources/read', ['uri' => 'ballistic://items']), 'contents');
        $this->assertSame([$item->id], array_column($items['items'], 'id'));
        $detail = $this->content($this->rpc('resources/read', ['uri' => 'ballistic://items/'.$item->id]), 'contents');
        $this->assertSame($item->id, $detail['id']);
        $this->assertTrue($detail['permissions']['is_owner']);

        $deniedRead = $this->content($this->rpc('resources/read', ['uri' => 'ballistic://items/'.$foreign->id]), 'contents');
        $this->assertStringContainsString('not found or access denied', $deniedRead['error']);
        $this->assertArrayNotHasKey('title', $deniedRead);
        $deniedUpdate = $this->rpc('tools/call', [
            'name' => 'update_item',
            'arguments' => ['id' => $foreign->id, 'title' => 'Unauthorised change'],
        ]);
        $deniedUpdate->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('not found or access denied', $deniedUpdate->json('result.content.0.text'));
        $this->assertSame($before, $foreign->fresh()->getRawOriginal());
    }

    public function test_unsupported_protocol_returns_upstream_error_without_a_result(): void
    {
        $response = $this->initialise('unsupported-compatibility-version')->assertOk()
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('id', 1)
            ->assertJsonPath('error.code', -32602)
            ->assertJsonPath('error.message', 'Unsupported protocol version')
            ->assertJsonPath('error.data.requested', 'unsupported-compatibility-version')
            ->assertJsonMissingPath('result');
        $this->assertSame(array_keys(self::upstreamProtocolVersions()), $response->json('error.data.supported'));
    }

    public function test_omitted_protocol_uses_the_upstream_default(): void
    {
        $this->initialise(null)->assertOk()
            ->assertJsonPath('result.protocolVersion', array_key_first(self::upstreamProtocolVersions()))
            ->assertJsonMissingPath('error');
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function deniedInitialisations(): array
    {
        $cases = [];
        foreach (array_keys(self::upstreamProtocolVersions()) as $version) {
            foreach (['missing' => 401, 'invalid' => 401, 'api-only' => 403, 'user-disabled' => 404, 'global-disabled' => 404] as $case => $status) {
                $cases[$version.' '.$case] = [$version, $case, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('deniedInitialisations')]
    public function test_initialisation_preserves_authentication_scope_and_feature_gates(string $protocolVersion, string $case, int $status): void
    {
        if ($case === 'missing') {
            $this->token = null;
        } elseif ($case === 'invalid') {
            $this->token = 'invalid-compatibility-token';
        } elseif ($case === 'api-only') {
            $this->token = $this->user->createToken('api-only', [TokenAbility::Api->value])->plainTextToken;
        } elseif ($case === 'user-disabled') {
            $this->user->update(['feature_flags' => ['ai_assistant' => false]]);
        } elseif ($case === 'global-disabled') {
            AppSetting::set('feature_flags', ['ai_assistant' => false]);
        }

        $response = $this->initialise($protocolVersion)->assertStatus($status)->assertJsonMissingPath('result');
        if ($case === 'api-only') {
            $response->assertJsonPath('error.code', -32000)
                ->assertJsonPath('error.message', 'Token missing MCP scope. Create a dedicated MCP token.');
        }
    }

    private function startMcpSession(string $protocolVersion): void
    {
        $response = $this->assertInitialises($protocolVersion);
        $sessionId = $response->headers->get('MCP-Session-Id');
        $this->assertNotEmpty($sessionId);
        $response->assertJsonPath('result.capabilities', [
            'tools' => ['listChanged' => true],
            'resources' => ['listChanged' => true, 'subscribe' => true],
            'prompts' => ['listChanged' => false],
        ]);
        if (in_array($protocolVersion, ['2024-11-05', '2025-03-26'], true)) {
            $response->assertJsonMissingPath('result.instructions');
        } else {
            $response->assertJsonPath('result.instructions', app(BallisticServer::class, ['transport' => new StdioTransport('instructions')])->instructions);
        }

        $this->withHeaders(['MCP-Protocol-Version' => $protocolVersion, 'MCP-Session-Id' => $sessionId]);
        $this->withToken($this->token)->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
        ])->assertStatus(202)->assertContent('');
    }

    private function assertInitialises(string $protocolVersion): TestResponse
    {
        $response = $this->initialise($protocolVersion)->assertOk();
        $this->assertArrayNotHasKey('error', $response->json(), $response->getContent());
        $response->assertJsonPath('result.protocolVersion', $protocolVersion)
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('id', 1)
            ->assertJsonPath('result.serverInfo', ['name' => 'Ballistic Social', 'version' => '0.16.1'])
            ->assertJsonMissingPath('error');

        return $response;
    }

    private function initialise(?string $protocolVersion): TestResponse
    {
        $params = [
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'CompatibilityClient', 'version' => '1.0.0'],
        ];
        if ($protocolVersion !== null) {
            $params['protocolVersion'] = $protocolVersion;
        }

        if ($this->token === null) {
            $this->withoutToken();
        } else {
            $this->withToken($this->token);
        }

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => $params,
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function rpc(string $method, array $params = []): TestResponse
    {
        $response = $this->withToken($this->token)->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => $method, 'params' => $params,
        ])->assertOk()
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('id', 2)
            ->assertJsonMissingPath('error');

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function content(TestResponse $response, string $key): array
    {
        return json_decode($response->json('result.'.$key.'.0.text'), true, 512, JSON_THROW_ON_ERROR);
    }
}
