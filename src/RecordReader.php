<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle;

/** One connection per scan; accepts a factory-opened local or S3 snapshot. */
final readonly class RecordReader
{
    public function __construct(private \PDO $db, private string $table = 'records')
    {
    }

    public function metadata(): array
    {
        $json = $this->db->query('SELECT CAST(metadata AS VARCHAR) FROM acquisition')->fetchColumn();
        if (false === $json) {
            throw new \RuntimeException('Raw snapshot has no acquisition evidence.');
        }
        $meta = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (1 !== $meta['schema'] || true !== $meta['complete']) {
            throw new \RuntimeException('Unsupported or incomplete raw snapshot.');
        }

        return $meta;
    }

    public function rows(): \Generator
    {
        $this->metadata();
        $statement = $this->db->query('SELECT CAST(body::JSON AS VARCHAR) FROM '.$this->identifier().' ORDER BY sequence');
        while (false !== $json = $statement->fetchColumn()) {
            yield json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        }
    }

    public function get(string $sourceId): ?array
    {
        $statement = $this->db->prepare('SELECT CAST(body::JSON AS VARCHAR) FROM '.$this->identifier().' WHERE source_id = ? ORDER BY sequence DESC LIMIT 1');
        $statement->execute([$sourceId]);
        $json = $statement->fetchColumn();

        return false === $json ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Read a caller-bounded group in one scan; missing IDs are omitted.
     * As with get(), the latest sequence wins for repeated stored identities.
     *
     * @param list<string> $sourceIds
     *
     * @return array<string,array>
     */
    public function getMany(array $sourceIds): array
    {
        if ([] === $sourceIds) {
            return [];
        }
        foreach ($sourceIds as $id) {
            if (!is_string($id)) {
                throw new \InvalidArgumentException('Record identities must be strings.');
            }
        }
        $sourceIds = array_values(array_unique($sourceIds));
        $statement = $this->db->prepare('SELECT source_id, CAST(body::JSON AS VARCHAR) AS body FROM '.$this->identifier()
            .' WHERE source_id IN ('.implode(',', array_fill(0, count($sourceIds), '?')).') ORDER BY sequence DESC');
        $statement->execute($sourceIds);
        $records = [];
        while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
            if (!array_key_exists($row['source_id'], $records)) {
                $records[$row['source_id']] = json_decode($row['body'], true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $records;
    }

    private function identifier(): string
    {
        return '"'.str_replace('"', '""', $this->table).'"';
    }
}
