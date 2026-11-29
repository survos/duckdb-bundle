<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle;

/** Builds a checkpointed snapshot without exposing a partially written destination. */
final class RecordWriter
{
    private ?\PDO $db = null;
    private ?string $temporary = null;
    private array $batch = [];
    private int $batchBytes = 0;
    private const int BATCH_ROWS = 8192;
    private const int BATCH_BYTES = 8 * 1024 * 1024;
    private int $rows = 0;
    private array $counts = [];
    private string $table;
    private bool $finished = false;

    public function __construct(private readonly string $path, private readonly ConnectionFactory $factory = new ConnectionFactory(), string $table = 'records', private readonly int $minimumShreddingSize = 128, private readonly ?string $memoryLimit = null, private readonly ?int $threads = null, private readonly bool $repack = true, private readonly ?int $rowGroupSize = null)
    {
        if (null !== $memoryLimit && !preg_match('/^\d+(\.\d+)?\s?(K|M|G)i?B$/D', $memoryLimit)) {
            throw new \InvalidArgumentException('Memory limit must look like 2GB or 512MiB.');
        }
        if (null !== $threads && $threads < 1) {
            throw new \InvalidArgumentException('Threads must be positive.');
        }
        if (null !== $rowGroupSize && ($rowGroupSize < 2048 || 0 !== $rowGroupSize % 2048)) {
            throw new \InvalidArgumentException('Row group size must be a positive multiple of 2048.');
        }
        if (!is_dir(dirname($path))) {
            throw new \InvalidArgumentException('Create the snapshot directory before opening a writer.');
        }
        $this->temporary = $path.'.building-'.bin2hex(random_bytes(8));
        $this->open();
        $this->table = $table;
        $this->createTable($table);
        $this->db->exec('CREATE TABLE acquisition (metadata JSON)');
    }

    /** Temporarily release the connection without completing or publishing the snapshot. */
    public function suspend(): void
    {
        $this->flush();
        $this->db = null;
    }

    /** Reopen the same staging database after an LRU eviction; never recreate its tables. */
    public function resume(): void
    {
        if ($this->finished) {
            throw new \LogicException('Snapshot writer is finished.');
        }
        if (null === $this->db) {
            $this->open();
        }
    }

    private function open(): void
    {
        if ($this->minimumShreddingSize < 1) {
            throw new \InvalidArgumentException('Minimum shredding size must be positive.');
        }
        $this->db = $this->factory->pdo(null === $this->rowGroupSize ? 'duckdb:'.$this->temporary : 'duckdb::memory:', 'raw-build');
        $version = ltrim((string) $this->db->query('SELECT version()')->fetchColumn(), 'v');
        if (version_compare($version, '2.0.0', '<')) {
            throw new \RuntimeException('Record snapshots require DuckDB 2.0 or newer; upgrade ext-pdo_duckdb and its embedded engine.');
        }
        // Raw snapshots are often smaller than DuckDB's default 30,000-row threshold.
        $this->db->exec('SET variant_minimum_shredding_size = '.$this->minimumShreddingSize);
        // Without a limit DuckDB takes 80% of the host's memory, per process: parallel builders then exhaust it.
        // Above the limit it spills to <snapshot>.tmp, next to the snapshot.
        if (null !== $this->memoryLimit) {
            $this->db->exec("SET memory_limit = '".$this->memoryLimit."'");
        }
        if (null !== $this->threads) {
            $this->db->exec('SET threads = '.$this->threads);
        }
        if (null !== $this->rowGroupSize) {
            // Reapply the attachment option after suspend(), and retain disk spill
            // beside the staging file rather than in the working directory.
            $this->db->exec('SET temp_directory = '.$this->db->quote($this->temporary.'.tmp'));
            $this->db->exec('ATTACH '.$this->db->quote($this->temporary).' AS snapshot (ROW_GROUP_SIZE '.$this->rowGroupSize.')');
            $this->db->exec('USE snapshot');
        }
    }

    private function createTable(string $table): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/D', $table) || in_array($table, ['acquisition', 'dataset'], true)) {
            throw new \InvalidArgumentException('Invalid or reserved record table name.');
        }
        if (!isset($this->counts[$table])) {
            $this->db->exec('CREATE TABLE "'.$table.'" (sequence BIGINT, source_id VARCHAR, body VARIANT)');
            $this->counts[$table] = 0;
        }
    }

    public function selectTable(string $table): void
    {
        $this->resume();
        $this->flush();
        $this->createTable($table);
        $this->table = $table;
    }

    public function dataset(array $metadata): void
    {
        $this->resume();
        $this->db->exec('CREATE TABLE dataset (body VARIANT)');
        $this->db->prepare('INSERT INTO dataset VALUES (CAST(CAST(? AS JSON) AS VARIANT))')
            ->execute([json_encode($metadata, JSON_THROW_ON_ERROR)]);
    }

    public function write(array $row, ?string $sourceId = null): void
    {
        $this->resume();
        $json = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        ++$this->rows;
        // Keep each body as JSON until DuckDB casts it directly to VARIANT. A single
        // parameter avoids preparing thousands of scalar SQL expressions per batch.
        $entry = '['.(++$this->counts[$this->table]).','.json_encode($sourceId, JSON_THROW_ON_ERROR).','.$json.']';
        if (strlen($entry) >= self::BATCH_BYTES) {
            // json_each materializes the enclosing array and extracted JSON values.
            // A record larger than the batch budget cannot be split: insert its
            // body directly to avoid multiplying its memory footprint.
            $this->flush();
            $this->db->prepare('INSERT INTO "'.$this->table.'" VALUES (?, ?, CAST(CAST(? AS JSON) AS VARIANT))')
                ->execute([$this->counts[$this->table], $sourceId, $json]);

            return;
        }
        if ([] !== $this->batch && $this->batchBytes + strlen($entry) > self::BATCH_BYTES) {
            $this->flush();
        }
        $this->batch[] = $entry;
        $this->batchBytes += strlen($entry);
        if (count($this->batch) >= self::BATCH_ROWS || $this->batchBytes >= self::BATCH_BYTES) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        if ([] === $this->batch) {
            return;
        }
        $statement = $this->db->prepare('INSERT INTO "'.$this->table.'"
            SELECT CAST(value->>0 AS BIGINT), value->>1, CAST(value->2 AS VARIANT)
            FROM json_each(CAST(? AS JSON)) ORDER BY CAST(key AS BIGINT)');
        $statement->execute(['['.implode(',', $this->batch).']']);
        $this->batch = [];
        $this->batchBytes = 0;
    }

    /** Completion describes the declared acquisition scope, including an explicit record limit. */
    public function finish(array $evidence): void
    {
        $this->resume();
        if ([] === $evidence) {
            throw new \LogicException('An open writer and acquisition evidence are required.');
        }
        $this->flush();
        $statement = $this->db->prepare('INSERT INTO acquisition VALUES (CAST(? AS JSON))');
        $statement->execute([json_encode(['schema' => 1, 'complete' => true, 'rows' => $this->rows, 'tables' => $this->counts, 'source' => $evidence], JSON_THROW_ON_ERROR)]);
        $statement = null;
        $this->db->exec('CHECKPOINT');
        // Large source archives can publish the checkpointed staging file directly.
        // Repacking is optional: COPY FROM DATABASE can require archive-sized allocations.
        if (!$this->repack) {
            $this->db = null;
            if (is_file($this->temporary.'.wal')) {
                throw new \RuntimeException('Snapshot has an unmerged WAL.');
            }
            if (!rename($this->temporary, $this->path)) {
                throw new \RuntimeException('Cannot publish raw snapshot.');
            }
            $this->finished = true;

            return;
        }
        // Match the folio export's measured packing policy. Block size is fixed at creation,
        // so copy the completed database before hashing/sealing rather than changing it in place.
        clearstatcache(true, $this->temporary);
        $blockSize = filesize($this->temporary) < 16 * 1024 * 1024 ? 16384 : 65536;
        $packed = $this->temporary.'.packed';
        $rowGroupOption = null === $this->rowGroupSize ? '' : ', ROW_GROUP_SIZE '.$this->rowGroupSize;
        $this->db->exec('ATTACH '.$this->db->quote($packed).' AS packed (BLOCK_SIZE '.$blockSize.$rowGroupOption.')');
        $database = '"'.str_replace('"', '""', (string) $this->db->query('SELECT current_database()')->fetchColumn()).'"';
        $this->db->exec('COPY FROM DATABASE '.$database.' TO packed');
        $this->db->exec('CHECKPOINT packed');
        $this->db->exec('DETACH packed');
        $this->db = null;
        if (is_file($packed.'.wal') || is_file($this->temporary.'.wal')) {
            throw new \RuntimeException('Snapshot has an unmerged WAL.');
        }
        $this->finished = true;
        if (!rename($packed, $this->path)) {
            throw new \RuntimeException('Cannot publish raw snapshot.');
        }
    }

    public function __destruct()
    {
        $this->db = null;
        if (null === $this->temporary) {
            return;
        }
        foreach ([$this->temporary, $this->temporary.'.wal', $this->temporary.'.packed', $this->temporary.'.packed.wal'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
