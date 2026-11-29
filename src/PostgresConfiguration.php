<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle;

/** Temporary credentials and a read-only attachment; credentials never enter ATTACH SQL. */
final readonly class PostgresConfiguration
{
    public function __construct(#[\SensitiveParameter] private string $url)
    {
        $parts = parse_url($url);
        if (false === $parts || !in_array($parts['scheme'] ?? '', ['postgres', 'postgresql'], true)
            || empty($parts['host']) || empty($parts['path']) || '/' === $parts['path'] || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('Expected a PostgreSQL connection URL.');
        }
    }

    public function attach(\PDO $db, string $alias = 'app'): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/D', $alias)) {
            throw new \InvalidArgumentException('Postgres aliases must be simple lowercase identifiers.');
        }
        $secret = 'postgres_'.$alias;
        $parts = parse_url($this->url);
        parse_str($parts['query'] ?? '', $options);
        $host = rawurldecode((string) ($options['host'] ?? $parts['host']));
        $port = (int) ($options['port'] ?? $parts['port'] ?? 5432);
        $database = rawurldecode((string) ($options['dbname'] ?? ltrim($parts['path'], '/')));
        $start = hrtime(true);
        $success = false;
        try {
            $db->prepare('CREATE TEMPORARY SECRET '.$secret.' (TYPE postgres, URI ?)')->execute([$this->connectionUrl()]);
            $db->exec("ATTACH '' AS \"$alias\" (TYPE postgres, READ_ONLY, SECRET $secret)");
            $success = true;
        } catch (\Throwable) {
            // Native exceptions can contain credentials; deliberately do not chain them.
            throw new \RuntimeException(sprintf('Unable to attach Postgres database "%s" at %s:%d as "%s". Check provisioning, connectivity and credentials.', $database, $host, $port, $alias));
        } finally {
            if ($db instanceof Debug\TraceablePdo) {
                $db->recordPostgresAttachment($alias, $host, $port, $database, (hrtime(true) - $start) / 1e6, $success);
            }
        }
    }

    public function __debugInfo(): array
    {
        return ['url' => '[redacted]'];
    }

    private function connectionUrl(): string
    {
        // Doctrine's metadata options are not libpq connection parameters.
        [$base, $query] = array_pad(explode('?', $this->url, 2), 2, '');
        parse_str($query, $options);
        unset($options['serverVersion']);
        if (isset($options['charset'])) {
            $options['client_encoding'] ??= $options['charset'];
            unset($options['charset']);
        }

        return $base.($options ? '?'.http_build_query($options, '', '&', PHP_QUERY_RFC3986) : '');
    }
}
