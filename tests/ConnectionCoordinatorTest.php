<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\DuckDbBundle\ConnectionCoordinator;
use Survos\DuckDbBundle\CoordinatedSession;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Process\Process;

final class ConnectionCoordinatorTest extends TestCase
{
    private string $directory;
    private string $path;
    private ConnectionCoordinator $coordinator;
    private array $processes = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/duckdb-coordinator-'.bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($this->directory);
        $this->path = $this->directory.'/cache.duckdb';
        $this->coordinator = new ConnectionCoordinator();
        $this->coordinator->write($this->path, function (CoordinatedSession $session): void {
            $session->execute('CREATE TABLE counter (value INTEGER)');
            $session->execute('INSERT INTO counter VALUES (?)', [0]);
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(0, 9);
        }
        (new Filesystem())->remove($this->directory);
    }

    public function testConcurrentProcessesDoNotLoseUpdates(): void
    {
        $workers = array_map(fn () => $this->worker('increment'), range(1, 4));
        foreach ($workers as $worker) {
            $worker->start();
        }
        foreach ($workers as $worker) {
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        }
        self::assertSame(32, $this->value());
    }

    public function testRollbackClosesEvenARetainedSession(): void
    {
        $retained = null;
        try {
            $this->coordinator->write($this->path, function (CoordinatedSession $session) use (&$retained): void {
                $retained = $session;
                $session->execute('UPDATE counter SET value = 123');
                throw new \RuntimeException('abort');
            });
            self::fail('Expected callback exception.');
        } catch (\RuntimeException $error) {
            self::assertSame('abort', $error->getMessage());
        }
        self::assertSame(0, $this->value());
        $worker = $this->worker('increment');
        $worker->mustRun();
        self::assertSame(8, $this->value());
        $this->expectException(\LogicException::class);
        $retained->fetchOne('SELECT 1');
    }

    public function testReadOnlyAndNestedOperationsFailWithoutLeavingLocks(): void
    {
        try {
            $this->coordinator->read($this->path, fn (CoordinatedSession $session) => $session->execute('DELETE FROM counter'));
            self::fail('Read session wrote data.');
        } catch (\PDOException) {
            self::assertSame(0, $this->value());
        }
        try {
            $this->coordinator->write($this->path, fn () => (new ConnectionCoordinator())->read($this->path, fn () => null));
            self::fail('Nested operation accepted.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('Nested', $error->getMessage());
        }
        self::assertSame(0, $this->value());
    }

    public function testSymlinkUsesTheSameLockAndKilledWorkerReleasesIt(): void
    {
        $alias = $this->directory.'/alias.duckdb';
        symlink($this->path, $alias);
        $worker = $this->worker('hold');
        $worker->start();
        self::assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'LOCKED')));
        foreach ([$alias, $this->path] as $path) {
            try {
                $this->coordinator->read($path, fn () => null, blocking: false);
                self::fail('Reader bypassed writer lock.');
            } catch (LockConflictedException) {
                self::assertTrue(true);
            }
        }
        $worker->signal(9);
        $worker->wait();
        // Writable reopen performs WAL recovery if the killed process left a WAL.
        $this->coordinator->write($this->path, fn () => null);
        self::assertSame(0, $this->value());
    }

    public function testCommittedWalSurvivesCrashAndUncommittedChangesDoNot(): void
    {
        $worker = $this->worker('wal');
        $worker->start();
        self::assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'LOCKED')));
        self::assertFileExists($this->path.'.wal');
        $worker->signal(9);
        $worker->wait();
        $this->coordinator->write($this->path, fn () => null);
        self::assertSame(7, $this->value());
    }

    public function testReadersShareLockAcrossProcesses(): void
    {
        $this->coordinator->read($this->path, function (): void {
            $reader = $this->worker('read');
            $reader->mustRun();
            self::assertSame('0', $reader->getOutput());
        });
    }

    public function testBundleRegistersCoordinatorWithoutOpeningADatabase(): void
    {
        $kernel = new CoordinatorKernel($this->directory);
        try {
            $kernel->boot();
            $coordinator = $kernel->getContainer()->get('test.coordinator');
            self::assertInstanceOf(ConnectionCoordinator::class, $coordinator);
            self::assertSame([['value' => 0]], $coordinator->read($this->path,
                fn (CoordinatedSession $session) => $session->fetchAll('SELECT value FROM counter WHERE value = ?', [0])));
        } finally {
            $kernel->shutdown();
        }
    }

    private function value(): int
    {
        return (int) $this->coordinator->read($this->path, fn (CoordinatedSession $session) => $session->fetchOne('SELECT value FROM counter'));
    }

    private function worker(string $mode): Process
    {
        return $this->processes[] = new Process([PHP_BINARY, __DIR__.'/Fixtures/coordinated-worker.php', $this->path, $mode], timeout: 15);
    }
}

final class CoordinatorKernel extends \Symfony\Component\HttpKernel\Kernel
{
    use \Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;

    public function __construct(private readonly string $directory)
    {
        parent::__construct('test', false);
    }

    public function getProjectDir(): string
    {
        return $this->directory;
    }

    public function getCacheDir(): string
    {
        return $this->directory.'/cache';
    }

    public function getLogDir(): string
    {
        return $this->directory.'/log';
    }

    public function registerBundles(): iterable
    {
        yield new \Symfony\Bundle\FrameworkBundle\FrameworkBundle();
        yield new \Survos\DuckDbBundle\SurvosDuckDbBundle();
    }

    protected function configureContainer(\Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'test']);
        $container->extension('survos_duck_db', ['profiling' => false]);
        $container->services()->alias('test.coordinator', ConnectionCoordinator::class)->public();
    }
}
