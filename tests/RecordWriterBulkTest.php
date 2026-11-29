<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\DuckDbBundle\ConnectionFactory;
use Survos\DuckDbBundle\RecordReader;
use Survos\DuckDbBundle\RecordWriter;

final class RecordWriterBulkTest extends TestCase
{
    public function testOversizedRecordPreservesEvidenceWithinMemoryLimit(): void
    {
        $root = sys_get_temp_dir().'/record-oversized-'.bin2hex(random_bytes(8));
        mkdir($root);
        $path = $root.'/raw.duckdb';
        try {
            $writer = new RecordWriter($path, memoryLimit: '512MB', threads: 1, repack: false, rowGroupSize: 2048);
            $text = str_repeat('Source evidence with "quotes", café and line breaks.\n', 440000);
            $writer->write(['position' => 'before'], 'before');
            $writer->write(['text' => $text, 'box' => [1.0, 2.125], 'flag' => false], 'large');
            $writer->suspend();
            $writer->write(['position' => 'after'], 'after');
            $writer->selectTable('source');
            $writer->write(['text' => $text], null);
            $writer->finish(['dataset' => 'test/oversized']);
            unset($writer);
            $db = (new ConnectionFactory())->open($path);
            $reader = new RecordReader($db);
            self::assertSame($text, $reader->get('large')['text']);
            self::assertSame([1.0, 2.125], $reader->get('large')['box']);
            self::assertFalse($reader->get('large')['flag']);
            self::assertSame(['before', 'large', 'after'], $db->query('SELECT source_id FROM records ORDER BY sequence')->fetchAll(\PDO::FETCH_COLUMN));
            self::assertSame(['records' => 3, 'source' => 1], $reader->metadata()['tables']);
            self::assertSame(1, (int) $db->query('SELECT count(*) FROM source WHERE source_id IS NULL')->fetchColumn());
        } finally {
            unset($writer, $reader, $db);
            foreach (glob($root.'/*') as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }

    public function testSmallRowGroupsSurviveSuspendAndBothPublicationModes(): void
    {
        $root = sys_get_temp_dir().'/record-groups-'.bin2hex(random_bytes(8));
        mkdir($root);
        try {
            foreach ([false, true] as $repack) {
                $path = $root.'/'.(int) $repack.'.duckdb';
                $writer = new RecordWriter($path, repack: $repack, rowGroupSize: 2048);
                for ($i = 0; $i < 5000; ++$i) {
                    $writer->write(['i' => $i, 'box' => [1.25, 2.5]], (string) $i);
                    if (2500 === $i) {
                        $writer->suspend();
                    }
                }
                $writer->finish(['dataset' => 'test/groups']);
                unset($writer);
                $db = (new ConnectionFactory())->open($path);
                self::assertGreaterThanOrEqual(3, (int) $db->query("SELECT count(DISTINCT row_group_id) FROM pragma_storage_info('records')")->fetchColumn());
                self::assertLessThanOrEqual(2048, (int) $db->query("SELECT max(count) FROM pragma_storage_info('records') WHERE column_name = 'sequence'")->fetchColumn());
                $reader = new RecordReader($db);
                $last = $reader->get('4999');
                self::assertSame(4999, $last['i']);
                self::assertSame([1.25, 2.5], $last['box']);
                self::assertSame(5000, $reader->metadata()['rows']);
                unset($reader, $db);
            }
            $this->expectException(\InvalidArgumentException::class);
            new RecordWriter($root.'/invalid.duckdb', rowGroupSize: 2047);
        } finally {
            unset($writer, $reader, $db);
            foreach (glob($root.'/*') as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }

    public function testBulkPreservesTypesIdentifiersOrderAndTableSwitches(): void
    {
        $root = sys_get_temp_dir().'/record-bulk-'.bin2hex(random_bytes(8));
        mkdir($root);
        $path = $root.'/raw.duckdb';
        try {
            $writer = new RecordWriter($path, table: 'obj');
            $payload = ['array' => [null, false, 0, 1.0, '1', [], ['nested' => 'é " \\ \n']], 'empty' => '', 'null' => null];
            for ($i = 0; $i < 16401; ++$i) {
                $writer->write(['i' => $i] + $payload, 0 === $i ? 'null' : (string) $i);
                if (9137 === $i) {
                    $writer->suspend();
                }
            }
            $writer->selectTable('doc');
            $writer->write(['other' => true], null);
            $writer->selectTable('obj');
            $writer->write(['i' => 16401] + $payload, '');
            $writer->dataset(['code' => 'test/bulk']);
            $writer->finish(['dataset' => 'test/bulk']);
            unset($writer);
            $db = (new ConnectionFactory())->open($path);
            $reader = new RecordReader($db, 'obj');
            $i = 0;
            foreach ($reader->rows() as $row) {
                self::assertEquals(['i' => $i++] + $payload, $row);
                self::assertIsFloat($row['array'][3]);
            }
            self::assertSame(16402, $i);
            self::assertSame(0, $reader->get('null')['i']);
            self::assertSame(16401, $reader->get('')['i']);
            self::assertSame(['obj' => 16402, 'doc' => 1], $reader->metadata()['tables']);
            self::assertSame([['other' => true]], iterator_to_array((new RecordReader($db, 'doc'))->rows()));
            self::assertSame(1, (int) $db->query('SELECT count(*) FROM doc WHERE source_id IS NULL')->fetchColumn());
        } finally {
            unset($writer,$reader,$db);
            foreach (glob($root.'/*') as $f) {
                unlink($f);
            }rmdir($root);
        }
    }

    public function testLargeRecordsFlushByBytesAndRetainTheWholeValue(): void
    {
        $root = sys_get_temp_dir().'/record-bytes-'.bin2hex(random_bytes(8));
        mkdir($root);
        $path = $root.'/raw.duckdb';
        try {
            $writer = new RecordWriter($path);
            $text = str_repeat('OCR text.', 600000);
            for ($i = 0; $i < 3; ++$i) {
                $writer->write(['i' => $i, 'text' => $text], (string) $i);
            }
            $writer->finish(['dataset' => 'test/bytes']);
            unset($writer);
            $reader = new RecordReader((new ConnectionFactory())->open($path));
            foreach ($reader->rows() as $row) {
                self::assertSame($text, $row['text']);
            }
            self::assertSame(3, $reader->metadata()['rows']);
        } finally {
            unset($writer,$reader);
            foreach (glob($root.'/*') as $f) {
                unlink($f);
            }rmdir($root);
        }
    }

    public function testAMemoryLimitAndThreadCountAreAppliedAndCheckedBeforeOpening(): void
    {
        $root = sys_get_temp_dir().'/record-limit-'.bin2hex(random_bytes(8));
        mkdir($root);
        $path = $root.'/raw.duckdb';
        try {
            $writer = new RecordWriter($path, table: 'obj', memoryLimit: '256MB', threads: 1);
            for ($i = 0; $i < 9000; ++$i) {
                $writer->write(['i' => $i]);
            }
            $writer->finish(['dataset' => 'test/limit']);
            unset($writer);
            $db = (new ConnectionFactory())->open($path);
            self::assertSame(9000, (int) $db->query('SELECT count(*) FROM obj')->fetchColumn());
            unset($db);
            self::assertSame([$path], glob($root.'/{,.}[!.]*', GLOB_BRACE));

            $this->expectException(\InvalidArgumentException::class);
            new RecordWriter($path, memoryLimit: "1GB'; DROP TABLE obj; --");
        } finally {
            unset($writer, $db);
            foreach (glob($root.'/*') as $f) {
                unlink($f);
            }rmdir($root);
        }
    }

    public function testDirectPublicationPreservesCompletedDestinationUntilFinish(): void
    {
        $root = sys_get_temp_dir().'/record-direct-'.bin2hex(random_bytes(8));
        mkdir($root);
        $path = $root.'/raw.duckdb';
        try {
            $writer = new RecordWriter($path);
            $writer->write(['generation' => 'original'], 'old');
            $writer->finish(['dataset' => 'test/direct']);
            unset($writer);
            $originalHash = hash_file('sha256', $path);

            $writer = new RecordWriter($path, memoryLimit: '256MB', threads: 1, repack: false);
            $payload = ['id' => 'page:1', 'words' => [['text' => 'taxes', 'x' => 2.125]], 'empty' => [], 'flag' => false];
            $writer->write($payload, 'page:1');
            $writer->selectTable('source');
            $writer->write(['id' => 'copy:1'], 'copy:1');
            $writer->suspend();
            self::assertSame($originalHash, hash_file('sha256', $path));
            $writer->dataset(['code' => 'test/direct']);
            $writer->finish(['dataset' => 'test/direct']);
            unset($writer);
            $db = (new ConnectionFactory())->open($path);
            $reader = new RecordReader($db);
            self::assertEquals($payload, $reader->get('page:1'));
            self::assertSame(2.125, $reader->get('page:1')['words'][0]['x']);
            self::assertSame(['records' => 1, 'source' => 1], $reader->metadata()['tables']);
            self::assertTrue($reader->metadata()['complete']);
            self::assertSame(1, (int) $db->query('SELECT count(*) FROM dataset')->fetchColumn());
            self::assertSame([$path], glob($root.'/*'));
            unset($reader, $db);

            $publishedHash = hash_file('sha256', $path);
            $writer = new RecordWriter($path, repack: false);
            $writer->write(['incomplete' => true], 'unfinished');
            $writer->suspend();
            unset($writer);
            self::assertSame($publishedHash, hash_file('sha256', $path));
            self::assertSame([$path], glob($root.'/*'));
        } finally {
            unset($writer, $reader, $db);
            foreach (glob($root.'/*') as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }
}
