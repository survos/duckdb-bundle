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
    public function testHttpProtocolDiscoversToolsAndReturnsSafeToolErrors(): void
    {
        $kernel = new McpFixtureKernel(true);
        $session = null;
        $version = '2025-06-18';
        $request = function (string $method, array $params, int $id) use ($kernel, &$session, &$version): array {
            $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => $version];
            if ($session) {
                $headers['HTTP_MCP_SESSION_ID'] = $session;
            }
            $request = \Symfony\Component\HttpFoundation\Request::create('http://localhost/mcp', 'POST', server: $headers, content: json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params]));
            $response = $kernel->handle($request);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $session = $response->headers->get('Mcp-Session-Id') ?? $session;
            if ($response instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
                ob_start();
                $response->sendContent();
                $body = ob_get_clean();
                preg_match('/^data: (.+)$/m', $body, $match);
                $body = $match[1] ?? $body;
            } else {
                $body = $response->getContent();
            }
            $kernel->terminate($request, $response);

            return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        };
        try {
            $init = $request('initialize', ['protocolVersion' => $version, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'duckdb-test', 'version' => '1']], 1);
            $version = $init['result']['protocolVersion'];
            $tools = $request('tools/list', [], 2);
            self::assertCount(5, $tools['result']['tools']);
            self::assertContains('duckdb_sample', array_column($tools['result']['tools'], 'name'));
            $result = $request('tools/call', ['name' => 'duckdb_sources', 'arguments' => new \stdClass()], 3);
            self::assertFalse($result['result']['isError'] ?? false);
            self::assertStringContainsString('fixture', json_encode($result));
            $error = $request('tools/call', ['name' => 'duckdb_sample', 'arguments' => ['source' => 'fixture', 'table' => 'private']], 4);
            self::assertTrue($error['result']['isError']);
            self::assertStringContainsString('Source or table is not exposed.', json_encode($error));
            self::assertStringNotContainsString('/not-opened', json_encode([$result, $error]));
        } finally {
            $kernel->shutdown();
            (new Filesystem())->remove($kernel->getProjectDir());
        }
    }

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
