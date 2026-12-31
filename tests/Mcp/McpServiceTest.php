<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Mcp\McpKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The service as deployed: public paths, sign-in and one call going through to the API. */
final class McpServiceTest extends TestCase
{
    /** @var list<array{method: string, url: string, headers: list<string>}> */
    private array $apiCalls = [];

    #[DataProvider('closedPaths')]
    public function testEverythingElseIsNotFound(string $path): void
    {
        self::assertSame(404, $this->send(Request::create($path))->getStatusCode());
        self::assertSame([], $this->apiCalls);
    }

    public static function closedPaths(): iterable
    {
        foreach (['/mcp', '/people', '/docs', '/token', '/oauth/token', '/api-catalog', '/.well-known/oauth-authorization-server', '/health/x'] as $path) {
            yield $path => [$path];
        }
    }

    public function testHealthAndMetadataArePublic(): void
    {
        self::assertNotSame(404, $this->send(Request::create('/health'))->getStatusCode());

        $metadata = json_decode((string) $this->send(Request::create('/.well-known/oauth-protected-resource'))->getContent(), true);
        self::assertSame('https://mcp.controleonline.com', $metadata['resource']);
        self::assertSame(['https://api.controleonline.com'], $metadata['authorization_servers']);
    }

    public function testWithoutTokenTheClientIsSentToSignIn(): void
    {
        $response = $this->send(Request::create('/', 'POST', content: '{"jsonrpc":"2.0","id":1,"method":"initialize"}'));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('resource_metadata="https://mcp.controleonline.com/.well-known/oauth-protected-resource"', (string) $response->headers->get('WWW-Authenticate'));
        self::assertSame([], $this->apiCalls);
    }

    public function testTheOnlyToolIsApiAndItReadsFromTheApi(): void
    {
        $tools = $this->rpc('tools/list')['result']['tools'];
        self::assertSame(['api'], array_column($tools, 'name'));

        $result = $this->rpc('tools/call', ['name' => 'api', 'arguments' => ['action' => 'read', 'operation' => 'GET /orders/{id}', 'params' => ['id' => 7]]]);
        self::assertSame('{"status":200,"data":{"id":7}}', $result['result']['content'][0]['text']);

        $call = end($this->apiCalls);
        self::assertSame('https://api.controleonline.com/orders/7', $call['url']);
        self::assertContains('Authorization: Bearer ' . self::token(), $call['headers']);
    }

    private function rpc(string $method, array $params = []): array
    {
        $request = Request::create('/', 'POST', content: (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]));
        $request->headers->set('Authorization', 'Bearer ' . self::token());

        return json_decode((string) $this->send($request)->getContent(), true);
    }

    private function send(Request $request): Response
    {
        $kernel = new McpKernel('test', false);
        $kernel->boot();
        $kernel->getContainer()->get('test.service_container')->set('http_client', new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->apiCalls[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers']];

            return new MockResponse(str_ends_with($url, '/api-catalog') ? (string) json_encode([
                'areas' => ['orders' => 'Pedidos'],
                'operations' => [[
                    'area' => 'orders', 'resource' => 'Order', 'keywords' => 'pedido', 'method' => 'GET', 'path' => '/orders/{id}',
                    'collection' => false, 'kind' => 'rest', 'description' => '', 'query' => [], 'body' => null,
                ]],
            ]) : '{"id":7}');
        }));

        return $kernel->handle($request);
    }

    private static function token(): string
    {
        static $token = null;
        $claims = ['aud' => 'https://mcp.controleonline.com', 'exp' => time() + 600, 'scope' => 'mcp:read', 'jti' => bin2hex(random_bytes(8))];

        return $token ??= 'h.' . rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=') . '.s';
    }
}
