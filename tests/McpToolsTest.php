<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle\Tests;

use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\TestCase;
use Survos\DuckDbBundle\ConnectionFactory;
use Survos\DuckDbBundle\Mcp\DuckDbTools;
use Survos\DuckDbBundle\NamedSources;
use Survos\DuckDbBundle\SnapshotInspector;

final class McpToolsTest extends TestCase
{
    private string $file;
    private DuckDbTools $tools;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir().'/mcp-'.bin2hex(random_bytes(6)).'.dfolio';
        $db = new \PDO('duckdb:'.$this->file);
        $db->exec("CREATE TABLE records (body VARIANT); INSERT INTO records VALUES ('{\"title\":\"First\"}'::JSON::VARIANT), ('{\"title\":\"Second\"}'::JSON::VARIANT); CREATE TABLE secret (password VARCHAR); CREATE VIEW indirect AS SELECT * FROM secret; CHECKPOINT");
        $db = null;
        $this->tools = new DuckDbTools(new NamedSources(new ConnectionFactory(), ['fixture' => ['uri' => $this->file]]), new SnapshotInspector(), ['fixture' => ['records', 'indirect']], 20, 1024);
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    public function testInspectionAndTruncation(): void
    {
        self::assertSame(['fixture' => ['records', 'indirect']], $this->tools->sources()['sources']);
        self::assertSame('body', $this->tools->schema('fixture', 'records')['columns'][0]['column_name']);
        self::assertTrue($this->tools->sample('fixture', 'records', 1)['truncated']);
        self::assertCount(2, $this->tools->sample('fixture', 'records')['rows']);
        self::assertSame('title', $this->tools->fields('fixture', 'records')['fields'][0]['key']);
        self::assertCount(2, $this->tools->distribution('fixture', 'records', ['title'])['values']);
    }

    public function testUnexposedTableIsRejected(): void
    {
        $this->expectException(ToolCallException::class);
        $this->tools->sample('fixture', 'secret');
    }

    public function testSourceCannotBeAnArbitraryPath(): void
    {
        $this->expectException(ToolCallException::class);
        $this->tools->sample($this->file, 'records');
    }

    public function testViewsAreRejectedEvenWhenAllowlisted(): void
    {
        $this->expectExceptionMessage('Only main-schema base tables');
        $this->tools->sample('fixture', 'indirect');
    }

    public function testInvalidLimitIsRejected(): void
    {
        $this->expectException(ToolCallException::class);
        $this->tools->sample('fixture', 'records', 100000);
    }

    public function testSqlErrorsDoNotRevealPaths(): void
    {
        $this->expectExceptionMessage('DuckDB inspection failed. Check source availability, column names and field paths.');
        $this->tools->fields('fixture', 'records', column: 'missing');
    }

    public function testLargeCellIsNotReturned(): void
    {
        $db = new \PDO('duckdb:'.$this->file);
        $db->exec("INSERT INTO records VALUES (json_object('large', repeat('x', 10000))::VARIANT)");
        $db = null;
        $result = $this->tools->sample('fixture', 'records');
        self::assertTrue($result['truncated']);
        self::assertLessThanOrEqual(1024, strlen(json_encode($result)));
    }
}
