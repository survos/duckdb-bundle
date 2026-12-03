<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle;

use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/** Cooperating local processes share a file by locking its entire connection lifetime. */
final class ConnectionCoordinator
{
    private static bool $active = false;

    public function __construct(private readonly ConnectionFactory $factory = new ConnectionFactory())
    {
    }

    /**
     * @template T
     *
     * @param callable(CoordinatedSession): T $operation
     *
     * @return T
     */
    public function write(string $path, callable $operation, bool $blocking = true): mixed
    {
        return $this->run($path, $operation, false, $blocking);
    }

    /**
     * @template T
     *
     * @param callable(CoordinatedSession): T $operation
     *
     * @return T
     */
    public function read(string $path, callable $operation, bool $blocking = true): mixed
    {
        return $this->run($path, $operation, true, $blocking);
    }

    private function run(string $path, callable $operation, bool $readOnly, bool $blocking): mixed
    {
        if (self::$active) {
            throw new \LogicException('Nested coordinated DuckDB operations are not supported; use the current session.');
        }
        $path = $this->canonicalPath($path);
        // Adjacent locks are shared across applications/releases, unlike a kernel-scoped lock directory.
        // Keep lock files: unlinking/replacing an inode while another process waits is unsafe.
        $lock = (new LockFactory(new FlockStore(dirname($path))))->createLock('duckdb:'.$path, ttl: null);
        $acquired = $readOnly ? $lock->acquireRead($blocking) : $lock->acquire($blocking);
        if (!$acquired) {
            throw new LockConflictedException('DuckDB file is in use; retry the operation.');
        }
        self::$active = true;
        $db = null;
        $session = null;
        try {
            if ($readOnly && !is_file($path)) {
                throw new \InvalidArgumentException('A coordinated reader requires an existing DuckDB file.');
            }
            ConnectionFactory::assertDriver();
            $db = $this->factory->pdo('duckdb:'.$path, 'coordinated', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::DUCKDB_ATTR_CONFIG => ['access_mode' => $readOnly ? 'read_only' : 'read_write'],
            ], location: $path);
            $session = new CoordinatedSession($db);
            if (!$readOnly) {
                $db->beginTransaction();
            }
            $result = $operation($session);
            if (!$readOnly) {
                $db->commit();
            }

            return $result;
        } catch (\Throwable $error) {
            if ($db?->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        } finally {
            $session?->close();
            $db = null;
            self::$active = false;
            $lock->release();
        }
    }

    private function canonicalPath(string $path): string
    {
        if ('' === $path || str_contains($path, "\0") || str_contains($path, '://') || str_contains($path, ':')) {
            throw new \InvalidArgumentException('Coordinated access requires a local filesystem path, not a DSN or remote URI.');
        }
        clearstatcache(true);
        if (is_link($path) && !file_exists($path)) {
            throw new \InvalidArgumentException('Dangling DuckDB symlinks are not supported.');
        }
        $resolved = realpath($path);
        if (false !== $resolved) {
            if (!is_file($resolved) || (stat($resolved)['nlink'] ?? 0) !== 1) {
                throw new \InvalidArgumentException('Expected a regular DuckDB file without hard-link aliases.');
            }

            return $resolved;
        }
        $parent = realpath(dirname($path));
        if (false === $parent || !is_dir($parent)) {
            throw new \InvalidArgumentException('Create the DuckDB parent directory before acquiring a session.');
        }

        return $parent.DIRECTORY_SEPARATOR.basename($path);
    }
}
