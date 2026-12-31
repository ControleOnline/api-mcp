<?php

declare(strict_types=1);

namespace App\Mcp;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * This service answers only the MCP, at "/" (ControleOnline/api-community#1144).
 *
 * The API routes stay registered because the MCP tools call them as sub-requests with the caller's permissions
 * (McpApiRequestDispatcher), so exposure is decided here, for main requests only. Everything not listed is a 404,
 * including /mcp, the OAuth endpoints and the API documentation: login and tokens belong to the API.
 */
final class McpOnlySubscriber implements EventSubscriberInterface
{
    /** Path the packages know the MCP by (tenant selection, OAuth and routing). Internal: never exposed. */
    private const INTERNAL_MCP_PATH = '/mcp';

    /** Besides "/": monitoring, and the document that tells MCP clients where to authenticate (RFC 9728). */
    public const PUBLIC_PATHS = [
        '/health',
        '/.well-known/oauth-protected-resource',
    ];

    public static function getSubscribedEvents(): array
    {
        // Before OAuth (1024), MCP tenant (600), database switch (512), CORS (250) and routing (32).
        return [KernelEvents::REQUEST => ['onKernelRequest', 4096]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        // "/index.php/health" and similar aliases are not part of the service.
        $path = $request->getBaseUrl() === '' ? $request->getPathInfo() : null;
        if ($path === '/') {
            $this->routeToMcp($request);

            return;
        }

        if (!in_array($path, self::PUBLIC_PATHS, true)) {
            $event->setResponse(new JsonResponse(['error' => 'not_found'], JsonResponse::HTTP_NOT_FOUND));
        }
    }

    private function routeToMcp(Request $request): void
    {
        $query = (string) $request->server->get('QUERY_STRING', '');
        $server = $request->server->all();
        $server['REQUEST_URI'] = self::INTERNAL_MCP_PATH . ($query === '' ? '' : '?' . $query);
        unset($server['PATH_INFO'], $server['ORIG_PATH_INFO']);
        $headers = $request->headers->all();

        $request->initialize(
            $request->query->all(),
            $request->request->all(),
            $request->attributes->all(),
            $request->cookies->all(),
            $request->files->all(),
            $server,
            $request->getContent()
        );
        // initialize() rebuilds the headers from the server bag; keep any set directly on the request.
        $request->headers->replace($headers);
    }
}
