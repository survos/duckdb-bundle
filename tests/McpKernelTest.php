<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\DuckDbBundle\SurvosDuckDbBundle;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class McpKernelTest extends TestCase
{
    public function testMcpContainerDiscoversToolsAndRoute(): void
    {
        $kernel = new McpFixtureKernel(true);
        try {
            $kernel->boot();
            $application = new \Symfony\Bundle\FrameworkBundle\Console\Application($kernel);
            $application->setAutoExit(false);
            $output = new \Symfony\Component\Console\Output\BufferedOutput();
            self::assertSame(0, $application->run(new \Symfony\Component\Console\Input\ArrayInput(['command' => 'debug:mcp']), $output));
            $text = $output->fetch();
            foreach (['duckdb_sources', 'duckdb_schema', 'duckdb_sample', 'duckdb_fields', 'duckdb_distribution'] as $name) {
                self::assertStringContainsString($name, $text);
            }
            self::assertNotEmpty($kernel->getContainer()->get('router')->getRouteCollection()->all());
        } finally {
            $kernel->shutdown();
            (new Filesystem())->remove($kernel->getProjectDir());
        }
    }

    public function testDefaultBootDoesNotNeedMcpBundle(): void
    {
        $kernel = new McpFixtureKernel(false);
        try {
            $kernel->boot();
            self::assertFalse($kernel->getContainer()->has(\Survos\DuckDbBundle\Mcp\DuckDbTools::class));
        } finally {
            $kernel->shutdown();
            (new Filesystem())->remove($kernel->getProjectDir());
        }
    }
}

final class McpFixtureKernel extends Kernel
{
    use MicroKernelTrait;
    private string $directory;

    public function __construct(private bool $mcp)
    {
        $this->directory = sys_get_temp_dir().'/duck-mcp-kernel-'.bin2hex(random_bytes(6));
        parent::__construct('test', true);
    }

    public function getProjectDir(): string
    {
        return $this->directory;
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SurvosDuckDbBundle();
        if ($this->mcp) {
            yield new McpBundle();
        }
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'fixture', 'router' => ['utf8' => true]]);
        $container->extension('survos_duck_db', ['profiling' => false, 'sources' => ['fixture' => ['uri' => '/not-opened-by-discovery.dfolio']], 'mcp' => ['enabled' => $this->mcp, 'sources' => ['fixture' => ['records']]]]);
        if ($this->mcp) {
            $container->extension('mcp', ['servers' => ['fixture' => ['name' => 'Fixture', 'registry' => 'Survos\\DuckDbBundle\\Mcp\\', 'http' => ['path' => '/mcp']]]]);
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        if ($this->mcp) {
            $routes->import('.', 'mcp');
        }
    }
}
