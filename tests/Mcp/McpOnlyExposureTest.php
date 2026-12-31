<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Kernel;
use App\Mcp\McpOnlySubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** The whole public surface of the service; a route added by any module must not widen it. */
final class McpOnlyExposureTest extends KernelTestCase
{
    private const HOST = 'https://mcp.controleonline.com';

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    protected function setUp(): void
    {
        // Self-contained: no server .env.local, no database.
        foreach ([
            'APP_SECRET' => 'test', 'TENANCY_SECRET' => 'test', 'MULTI_TENANCY' => '0', 'MAILER_DSN' => 'null://null',
            'DATABASE_HOST' => '127.0.0.1', 'DATABASE_PORT' => '1', 'DATABASE_NAME' => 'test',
            'DATABASE_USER' => 'test', 'DATABASE_PASSWORD' => 'test',
        ] as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        unset($_ENV['OAUTH_RESOURCE'], $_ENV['OAUTH_AUTHORIZATION_SERVER'], $_SERVER['OAUTH_RESOURCE'], $_SERVER['OAUTH_AUTHORIZATION_SERVER']);
    }

    public function testPublicSurfaceIsExactlyTheMcpHealthAndDiscovery(): void
    {
        self::assertSame(['/health', '/.well-known/oauth-protected-resource'], McpOnlySubscriber::PUBLIC_PATHS);
    }

    public function testEveryRegisteredRouteOutsideThePublicSurfaceIsNotFound(): void
    {
        self::bootKernel();
        $checked = 0;
        foreach (self::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            $path = preg_replace(['/\{\._format\}/', '/\{!?\w+(?:<[^>]*>)?\??\}/'], ['', '1'], $route->getPath());
            if ($path === '/' || in_array($path, McpOnlySubscriber::PUBLIC_PATHS, true)) {
                continue;
            }
            foreach ($route->getMethods() ?: ['GET', 'POST'] as $method) {
                self::assertSame(404, $this->request($method, $path)->getStatusCode(), "$method $path ($name)");
                ++$checked;
            }
        }

        self::assertGreaterThan(300, $checked, 'The API routes must stay registered: MCP tools call them internally.');
    }

    #[DataProvider('hiddenPaths')]
    public function testHiddenPaths(string $method, string $path): void
    {
        self::bootKernel();
        self::assertSame(404, $this->request($method, $path)->getStatusCode());
    }

    public static function hiddenPaths(): iterable
    {
        foreach ([
            '/mcp', '/mcp/', '/mcp/api.controleonline.com', '/mcp/chat', '/mcp/oauth/consent', '/docs', '/docs.jsonld',
            '/contexts/People', '/people', '/token', '/health/', '//', '/index.php', '/index.php/people', '/%2e/people',
        ] as $path) {
            yield "GET $path" => ['GET', $path];
        }
        foreach (['/mcp', '/token', '/oauth/token', '/oauth/register', '/oauth/revoke', '/oauth/authorize'] as $path) {
            yield "POST $path" => ['POST', $path];
        }
        yield 'authorization server metadata' => ['GET', '/.well-known/oauth-authorization-server'];
        yield 'metadata of the old path' => ['GET', '/.well-known/oauth-protected-resource/mcp'];
    }

    #[DataProvider('mcpMethods')]
    public function testRootIsTheMcpAndRequiresAToken(string $method): void
    {
        self::bootKernel();
        $response = $this->request($method, '/?session=1');

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['error' => 'invalid_token'], json_decode((string) $response->getContent(), true));
        self::assertStringContainsString(
            'resource_metadata="' . self::HOST . '/.well-known/oauth-protected-resource"',
            (string) $response->headers->get('WWW-Authenticate')
        );
    }

    public static function mcpMethods(): iterable
    {
        yield ['GET'];
        yield ['POST'];
    }

    public function testDiscoverySendsClientsToTheApi(): void
    {
        self::bootKernel();
        $response = $this->request('GET', '/.well-known/oauth-protected-resource');
        $metadata = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::HOST, $metadata['resource']);
        self::assertSame(['https://api.controleonline.com'], $metadata['authorization_servers']);
    }

    public function testHealthIsReachable(): void
    {
        self::bootKernel();
        self::assertNotContains($this->request('GET', '/health')->getStatusCode(), [401, 403, 404]);
    }

    public function testToolsStillReachTheApiThroughSubRequests(): void
    {
        self::bootKernel();
        $response = self::$kernel->handle(Request::create(self::HOST . '/people'), HttpKernelInterface::SUB_REQUEST);

        self::assertNotSame(404, $response->getStatusCode());
    }

    public function testRootKeepsBodyQueryAndHeadersForTheMcp(): void
    {
        $request = Request::create(self::HOST . '/?a=1', 'POST', content: '{"id":7}');
        $request->headers->set('Authorization', 'Bearer abc');
        (new McpOnlySubscriber())->onKernelRequest(new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST
        ));

        self::assertSame('/mcp', $request->getPathInfo());
        self::assertSame('1', $request->query->get('a'));
        self::assertSame('{"id":7}', $request->getContent());
        self::assertSame('Bearer abc', $request->headers->get('Authorization'));
        self::assertSame('mcp.controleonline.com', $request->getHost());
    }

    private function request(string $method, string $path): Response
    {
        // Same variables nginx sends to php-fpm.
        $request = Request::create(self::HOST . '/', $method, server: ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/index.php']);
        $server = $request->server->all();
        $server['REQUEST_URI'] = $path;
        $server['QUERY_STRING'] = (string) parse_url('http://x' . $path, PHP_URL_QUERY);
        parse_str($server['QUERY_STRING'], $query);
        $request->initialize($query, [], [], [], [], $server, $method === 'POST' ? '{"jsonrpc":"2.0","id":1,"method":"ping"}' : null);

        return self::$kernel->handle($request);
    }
}
