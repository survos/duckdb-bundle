<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle\Mcp;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Exception\ToolCallException;
use Survos\DuckDbBundle\NamedSources;
use Survos\DuckDbBundle\SnapshotInspector;

/** Fixed read operations over operator-approved main-schema base tables. */
final readonly class DuckDbTools
{
    /** @param array<string, list<string>> $allowed */
    public function __construct(
        private NamedSources $sources,
        private SnapshotInspector $inspector,
        private array $allowed,
        private int $maxRows = 100,
        private int $maxBytes = 65536,
    ) {
    }

    /** List exposed source aliases and table names; never returns paths or credentials. */
    #[McpTool(name: 'duckdb_sources', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
    public function sources(): array
    {
        return $this->bounded(['sources' => $this->allowed]);
    }

    /** Describe the columns of one exposed table. */
    #[McpTool(name: 'duckdb_schema', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
    public function schema(string $source, string $table): array
    {
        return $this->run($source, $table, function (\PDO $db) use ($table): array {
            $stmt = $db->prepare('SELECT column_name, data_type, is_nullable FROM information_schema.columns WHERE table_catalog = current_database() AND table_schema = \'main\' AND table_name = ? ORDER BY ordinal_position LIMIT '.($this->maxRows + 1));
            $stmt->execute([$table]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            return ['columns' => array_slice($rows, 0, $this->maxRows), 'truncated' => count($rows) > $this->maxRows];
        });
    }

    /** Return a bounded, unordered sample. This is not a complete export or pagination API. */
    #[McpTool(name: 'duckdb_sample', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
    public function sample(string $source, string $table, int $limit = 10): array
    {
        $limit = $this->limit($limit);

        return $this->run($source, $table, function (\PDO $db) use ($table, $limit): array {
            $stmt = $db->query('SELECT * FROM "main".'.$this->identifier($table).' LIMIT '.($limit + 1));
            $rows = [];
            $bytes = 0;
            while (false !== ($row = $stmt->fetch(\PDO::FETCH_ASSOC))) {
                $bytes += strlen(json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
                if (count($rows) === $limit || $bytes > $this->maxBytes - 128) {
                    return ['rows' => $rows, 'truncated' => true];
                }
                $rows[] = $row;
            }

            return ['rows' => $rows, 'truncated' => false];
        });
    }

    /**
     * Inspect object keys in a VARIANT column.
     *
     * @param list<string> $path literal object keys
     */
    #[McpTool(name: 'duckdb_fields', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
    public function fields(string $source, string $table, array $path = [], string $column = 'body', int $limit = 20): array
    {
        $limit = $this->limit($limit);

        return $this->run($source, $table, fn (\PDO $db): array => $this->inspector->fields($db, $table, $path, $column, $limit));
    }

    /**
     * Count values at a VARIANT field path. Exact counts may scan the entire table.
     *
     * @param list<string> $path literal object keys
     */
    #[McpTool(name: 'duckdb_distribution', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
    public function distribution(string $source, string $table, array $path, string $column = 'body', int $limit = 20): array
    {
        $limit = $this->limit($limit);

        return $this->run($source, $table, fn (\PDO $db): array => $this->inspector->distribution($db, $table, $path, $column, $limit));
    }

    private function run(string $source, string $table, \Closure $operation): array
    {
        if (!in_array($table, $this->allowed[$source] ?? [], true)) {
            throw new ToolCallException('Source or table is not exposed.');
        }
        try {
            $db = $this->sources->open($source);
            // Exclude views: a view can hide external file reads or another table.
            $stmt = $db->prepare("SELECT 1 FROM information_schema.tables WHERE table_catalog = current_database() AND table_schema = 'main' AND table_name = ? AND table_type = 'BASE TABLE'");
            $stmt->execute([$table]);
            if (false === $stmt->fetchColumn()) {
                throw new ToolCallException('Only main-schema base tables can be inspected.');
            }
            $db->exec("SET search_path = 'main'");

            return $this->bounded($operation($db));
        } catch (ToolCallException $e) {
            throw $e;
        } catch (\Throwable) {
            // PDO/S3 errors can contain filesystem paths and connection details.
            throw new ToolCallException('DuckDB inspection failed. Check source availability, column names and field paths.');
        }
    }

    private function limit(int $limit): int
    {
        if ($limit < 1 || $limit > $this->maxRows) {
            throw new ToolCallException(sprintf('Limit must be between 1 and %d.', $this->maxRows));
        }

        return $limit;
    }

    private function bounded(array $result): array
    {
        if (strlen(json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)) > $this->maxBytes) {
            throw new ToolCallException('Result exceeds the response byte limit. Request fewer rows or a narrower field path.');
        }

        return $result;
    }

    private function identifier(string $value): string
    {
        return '"'.str_replace('"', '""', $value).'"';
    }
}
