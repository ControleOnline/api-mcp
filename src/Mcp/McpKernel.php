<?php

declare(strict_types=1);

namespace App\Mcp;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Kernel of this service: the MCP protocol in front of the API, without entities, database or tenants
 * (ControleOnline/api-community#1144). It reads only config/mcp; the files inherited from api-community, App\Kernel
 * included, stay as they are so the fork keeps merging, but are not loaded.
 */
final class McpKernel extends Kernel
{
    use MicroKernelTrait;

    private const GATEWAY = '/vendor/controleonline/mcp/config/gateway';

    public function registerBundles(): iterable
    {
        foreach (require $this->getProjectDir() . '/config/mcp/bundles.php' as $class) {
            yield new $class();
        }
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->import($this->getProjectDir() . '/config/mcp/packages/*.yaml');
        $container->import($this->getProjectDir() . self::GATEWAY . '/services.yaml');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        // The only public paths: "/", its OAuth metadata and /health.
        $routes->import($this->getProjectDir() . self::GATEWAY . '/routes.yaml');
        $routes->import('@HealthcheckBundle/config/routes.php');
    }
}
