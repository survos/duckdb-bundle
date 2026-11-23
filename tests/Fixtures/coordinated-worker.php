<?php

declare(strict_types=1);

$loader = require getenv('DUCKDB_TEST_AUTOLOAD') ?: dirname(__DIR__, 2).'/vendor/autoload.php';
$loader->addPsr4('Survos\\DuckDbBundle\\', dirname(__DIR__, 2).'/src', prepend: true);

use Survos\DuckDbBundle\ConnectionCoordinator;
use Survos\DuckDbBundle\CoordinatedSession;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

[$script, $path, $mode] = $argv;
$coordinator = new ConnectionCoordinator();
if ('increment' === $mode) {
    for ($i = 0; $i < 8; ++$i) {
        $coordinator->write($path, function (CoordinatedSession $session): void {
            $value = $session->fetchOne('SELECT value FROM counter');
            usleep(2000);
            $session->execute('UPDATE counter SET value = ?', [$value + 1]);
        });
    }
} elseif ('read' === $mode) {
    echo $coordinator->read($path, fn (CoordinatedSession $session) => $session->fetchOne('SELECT value FROM counter'));
} elseif ('hold' === $mode) {
    $coordinator->write($path, function (CoordinatedSession $session): void {
        $session->execute('UPDATE counter SET value = 99');
        echo "LOCKED\n";
        flush();
        sleep(30);
    });
} elseif ('wal' === $mode) {
    // Emulate death after a durable commit but before PDO can checkpoint/close.
    $canonical = realpath($path);
    $lock = (new LockFactory(new FlockStore(dirname($canonical))))->createLock('duckdb:'.$canonical, ttl: null);
    $lock->acquire(true);
    $pdo = new PDO('duckdb:'.$canonical);
    $pdo->exec('BEGIN; UPDATE counter SET value = 7; COMMIT; BEGIN; UPDATE counter SET value = 99');
    echo "LOCKED\n";
    flush();
    sleep(30);
} else {
    throw new InvalidArgumentException('Unknown worker mode.');
}
