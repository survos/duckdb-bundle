<?php

declare(strict_types=1);

namespace Survos\DuckDbBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\DuckDbBundle\ConnectionFactory;
use Survos\DuckDbBundle\Debug\QueryRecorder;
use Survos\DuckDbBundle\PostgresConfiguration;

final class ExtensionsTest extends TestCase
{
    public function testInstallationIsDisabledEvenWhenCallerEnablesIt(): void
    {
        $db = (new ConnectionFactory())->pdo('duckdb::memory:', 'test', [\PDO::DUCKDB_ATTR_CONFIG => ['autoinstall_known_extensions' => 'true']]);
        self::assertFalse((bool) $db->query("SELECT current_setting('autoinstall_known_extensions')")->fetchColumn());
    }

    public function testRejectsExtensionSqlInjectionBeforeConnecting(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ConnectionFactory(extensions: ['postgres; SELECT 1']);
    }

    public function testMissingExtensionReportsProvisioning(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Install it during provisioning');
        (new ConnectionFactory(extensions: ['nonexistent_test_extension']))->pdo('duckdb::memory:', 'test');
    }

    public function testInstalledPostgresLoadsAndSecretIsRedacted(): void
    {
        $probe = new \PDO('duckdb::memory:');
        if (!$probe->query("SELECT installed FROM duckdb_extensions() WHERE extension_name='postgres_scanner'")->fetchColumn()) {
            self::markTestSkipped('Provision postgres with the PHP runtime to test loading.');
        }
        $recorder = new QueryRecorder();
        $db = (new ConnectionFactory($recorder, extensions: ['postgres', 'postgres']))->pdo('duckdb::memory:', 'test');
        self::assertTrue((bool) $db->query("SELECT loaded FROM duckdb_extensions() WHERE extension_name='postgres_scanner'")->fetchColumn());
        $config = new PostgresConfiguration('postgresql://demo:never-show-this@127.0.0.1:1/missing?connect_timeout=1&serverVersion=18&charset=utf8');
        try {
            $config->attach($db);
            self::fail('Port 1 should refuse connections.');
        } catch (\RuntimeException $error) {
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('never-show-this', $error->getMessage());
            self::assertStringContainsString('127.0.0.1:1', $error->getMessage());
            self::assertStringContainsString('"missing"', $error->getMessage());
        }
        self::assertStringNotContainsString('never-show-this', json_encode($recorder->snapshot()));
        self::assertStringNotContainsString('never-show-this', print_r($config, true));
        self::assertContains('[secret statement redacted]', array_column($recorder->snapshot()['queries'], 'sql'));
        self::assertContains("ATTACH '' AS \"app\" (TYPE postgres, READ_ONLY, SECRET postgres_app)", array_column($recorder->snapshot()['queries'], 'sql'));
        $attachment = $recorder->snapshot()['connections'][0]['attachments']['app'];
        self::assertSame('127.0.0.1', $attachment['host']);
        self::assertSame(1, $attachment['port']);
        self::assertSame('missing', $attachment['database']);
        self::assertSame('failed', $attachment['status']);
        self::assertSame(1, count(array_filter($recorder->snapshot()['queries'], static fn (array $q) => 'LOAD postgres' === $q['sql'])));
    }

    public function testRejectsAttachmentAliasInjection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new PostgresConfiguration('postgresql://localhost/test'))->attach(new \PDO('duckdb::memory:'), 'app; SELECT 1');
    }
}
