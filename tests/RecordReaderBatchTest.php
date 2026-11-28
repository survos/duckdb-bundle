<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\DuckDbBundle\RecordReader;

final class RecordReaderBatchTest extends TestCase
{
    public function testBatchMatchesSingleReadsIncludingRevisionsAndMissingIds(): void
    {
        $db = new \PDO('duckdb::memory:');
        $db->exec('CREATE TABLE records (source_id VARCHAR, sequence INTEGER, body JSON)');
        $q = $db->prepare('INSERT INTO records VALUES (?, ?, ?)');
        foreach ([['a', 1, ['version' => 1]], ["b'", 2, ['box' => [1.5, 2.25]]], ['a', 3, ['version' => 2]], ['', 4, ['emptyId' => true]]] as [$id, $sequence, $body]) {
            $q->execute([$id, $sequence, json_encode($body, JSON_THROW_ON_ERROR)]);
        }
        $reader = new RecordReader($db);
        $many = $reader->getMany(['missing', 'a', "b'", 'a', '']);
        self::assertCount(3, $many);
        foreach (['a', "b'", ''] as $id) {
            self::assertSame($reader->get($id), $many[$id]);
        }
        self::assertSame(['version' => 2], $many['a']);
        self::assertArrayNotHasKey('missing', $many);
        self::assertSame([], $reader->getMany([]));
    }
}
