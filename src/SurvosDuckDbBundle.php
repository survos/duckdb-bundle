<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle;

use Survos\Kit\AbstractSurvosBundle;
use Survos\Kit\SurvosKitBundle;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

#[RequiredBundle(SurvosKitBundle::class)]
// Symfony\Component\HttpKernel\Bundle\Bundle <-- Flex auto-registration marker (see Survos\Kit\AbstractSurvosBundle)
final class SurvosDuckDbBundle extends AbstractSurvosBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()->children()
            ->arrayNode('mcp')->addDefaultsIfNotSet()->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->integerNode('max_rows')->min(1)->max(1000)->defaultValue(100)->end()
                ->integerNode('max_bytes')->min(1024)->max(1048576)->defaultValue(65536)->end()
                ->arrayNode('sources')->useAttributeAsKey('name')->normalizeKeys(false)
                    ->arrayPrototype()->scalarPrototype()->end()->end()->end()
            ->end()->end()
            ->arrayNode('extensions')->scalarPrototype()->end()->defaultValue([])->end()
            ->booleanNode('profiling')->defaultNull()->end()
            ->booleanNode('collect_schema')->defaultTrue()->end()
            ->arrayNode('pool')->addDefaultsIfNotSet()->children()
                ->integerNode('ttl')->min(0)->defaultValue(300)->info('Seconds a pooled connection is reused before reopening; 0 = never expire.')->end()
                ->integerNode('max_connections')->min(1)->defaultValue(8)->end()
            ->end()->end()
            ->integerNode('max_queries')->min(1)->defaultValue(500)->end()
            ->arrayNode('sources')->useAttributeAsKey('name')->normalizeKeys(false)->arrayPrototype()->children()
                ->scalarNode('uri')->isRequired()->cannotBeEmpty()->end()
                ->arrayNode('postgres')->useAttributeAsKey('name')->normalizeKeys(false)->arrayPrototype()->children()
                    ->scalarNode('url')->isRequired()->cannotBeEmpty()->end()
                ->end()->end()->end()
                ->arrayNode('s3')->children()
                    ->scalarNode('endpoint')->defaultValue('https://s3.amazonaws.com')->end()
                    ->scalarNode('region')->defaultValue('us-east-1')->end()
                    ->enumNode('url_style')->values(['path', 'vhost'])->defaultValue('vhost')->end()
                    ->scalarNode('access_key')->defaultValue('')->end()
                    ->scalarNode('secret_key')->defaultValue('')->end()
                    ->scalarNode('session_token')->defaultNull()->end()
                ->end()->end()
            ->end()->end()->end()
        ->end();
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::loadExtension($config, $container, $builder);
        $services = $container->services();
        if ($config['mcp']['enabled']) {
            if (!class_exists(\Mcp\Server\Capability\Attribute\McpTool::class)) {
                throw new \LogicException('DuckDB MCP requires mcp/sdk 0.10 or newer and a compatible symfony/mcp-bundle (or a custom transport). Leave DuckDB MCP disabled with older SDK versions.');
            }
            foreach ($config['mcp']['sources'] as $name => $tables) {
                if (!isset($config['sources'][$name]) || [] === $tables) {
                    throw new \LogicException('Each MCP source must be a configured DuckDB source with an explicit table allowlist.');
                }
            }
            $services->set(Mcp\DuckDbTools::class)->args([
                service(NamedSources::class), service(SnapshotInspector::class),
                $config['mcp']['sources'], $config['mcp']['max_rows'], $config['mcp']['max_bytes'],
            ])->autoconfigure();
        }
        $services->set(SchemaInspector::class);
        $services->set(SnapshotInspector::class);
        $services->set(Inspection\LegacyProfileExporter::class);
        if (class_exists(\Symfony\Component\Console\Command\Command::class)) {
            $services->set(Command\InspectCommand::class)->args([
                service(ConnectionFactory::class), service(NamedSources::class),
                service(SnapshotInspector::class), service(Inspection\LegacyProfileExporter::class),
            ])->autoconfigure();
        }
        $factory = $services->set(ConnectionFactory::class)->arg('$extensions', $config['extensions']);
        $services->set(ConnectionCoordinator::class)->args([service(ConnectionFactory::class)]);
        $pool = $services->set(ConnectionPool::class)->arg('$ttlSeconds', $config['pool']['ttl'])->arg('$maxConnections', $config['pool']['max_connections']);
        if ($config['profiling'] ?? $builder->getParameter('kernel.debug')) {
            $services->set(Debug\QueryRecorder::class)->arg('$maxQueries', $config['max_queries'])->tag('kernel.reset', ['method' => 'reset']);
            $services->set(Debug\DuckDbDataCollector::class)->args([service(Debug\QueryRecorder::class)])
                ->tag('data_collector', ['id' => 'duckdb', 'template' => '@SurvosDuckDb/Collector/duckdb.html.twig']);
            $factory->arg('$recorder', service(Debug\QueryRecorder::class));
            $pool->arg('$recorder', service(Debug\QueryRecorder::class));
            if (interface_exists(\Doctrine\DBAL\Driver\Middleware::class)) {
                $services->set(Debug\Doctrine\ProfilingMiddleware::class)
                    ->args([service(Debug\QueryRecorder::class), $config['collect_schema'] ? service(SchemaInspector::class) : null])
                    ->tag('doctrine.middleware');
            }

            if ($config['collect_schema']) {
                $factory->arg('$inspector', service(SchemaInspector::class));
            }
        }
        $container->services()->set(NamedSources::class)->args([service(ConnectionFactory::class), $config['sources']]);
    }
}
