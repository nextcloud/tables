<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OC\DB\ConnectionAdapter;
use OC\DB\ConnectionFactory;
use OC\SystemConfig;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CalculatedTextConcurrencyTest extends TestCase {
	public function testSecondConnectionCannotWriteUntilFirstReleasesLock(): void {
		$file = tempnam(sys_get_temp_dir(), 'tables-lock-');
		$this->assertNotFalse($file);
		$config = $this->createMock(SystemConfig::class);
		$config->method('getValue')->willReturnCallback(static fn ($key, $default = null) => $key === 'dbtype' ? 'sqlite' : $default);
		$factory = new ConnectionFactory($config);
		$params = ['path' => $file, 'tablePrefix' => 'oc_'];
		$a = $factory->getConnection('sqlite', $params);
		$b = $factory->getConnection('sqlite', $params);
		try {
			$a->executeStatement('CREATE TABLE oc_tables_tables (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
			$a->executeStatement("INSERT INTO oc_tables_tables VALUES (1, 'original')");
			$b->executeStatement('PRAGMA busy_timeout = 100');
			$first = $this->mapper(new ConnectionAdapter($a));
			$second = $this->mapper(new ConnectionAdapter($b));
			$entered = false;
			$first->withTemplateWriteTransaction(1, function () use ($a, $second, &$entered): void {
				$a->executeStatement("UPDATE oc_tables_tables SET title = 'first' WHERE id = 1");
				try {
					$second->withTemplateWriteTransaction(1, function () use (&$entered): void {
						$entered = true;
					});
					$this->fail('Concurrent writer acquired an already held lock');
				} catch (\OCP\DB\Exception|\Doctrine\DBAL\Exception $e) {
					$this->assertMatchesRegularExpression('/locked|busy/i', $e->getMessage());
				}
				$this->assertFalse($entered);
			});
			$second->withTemplateWriteTransaction(1, function () use ($b, &$entered): void {
				$entered = true;
				$this->assertSame('first', $b->executeQuery('SELECT title FROM oc_tables_tables WHERE id = 1')->fetchOne());
				$b->executeStatement("UPDATE oc_tables_tables SET title = 'second' WHERE id = 1");
			});
			$this->assertTrue($entered);
			$this->assertSame('second', $a->executeQuery('SELECT title FROM oc_tables_tables WHERE id = 1')->fetchOne());
		} finally {
			$a->close();
			$b->close();
			unlink($file);
		}
	}

	/** @dataProvider serverDatabaseProvider */
	public function testServerDatabaseLock(string $type, string $timeout): void {
		if (getenv('TABLES_LOCK_TEST_DB') !== $type) {
			$this->markTestSkipped('Requires the matching CI database service');
		}
		$config = $this->createMock(SystemConfig::class);
		$config->method('getValue')->willReturnCallback(static fn ($key, $default = null) => $key === 'dbtype' ? $type : $default);
		$factory = new ConnectionFactory($config);
		$prefix = 'locktest_' . bin2hex(random_bytes(5)) . '_';
		$params = ['host' => '127.0.0.1', 'port' => 4444, 'dbname' => 'nextcloud', 'user' => 'root', 'password' => 'rootpassword', 'tablePrefix' => $prefix];
		$a = $factory->getConnection($type, $params);
		$b = $factory->getConnection($type, $params);
		$table = $prefix . 'tables_tables';
		try {
			$a->executeStatement('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY, title VARCHAR(100) NOT NULL)' . ($type === 'mysql' ? ' ENGINE=InnoDB' : ''));
			$a->executeStatement("INSERT INTO $table VALUES (1, 'original')");
			$b->executeStatement($timeout);
			$first = $this->mapper(new ConnectionAdapter($a));
			$second = $this->mapper(new ConnectionAdapter($b));
			$entered = false;
			$first->withTemplateWriteTransaction(1, function () use ($a, $table, $second, &$entered): void {
				$a->executeStatement("UPDATE $table SET title = 'first' WHERE id = 1");
				try {
					$second->withTemplateWriteTransaction(1, function () use (&$entered): void {
						$entered = true;
					});
					$this->fail('Second writer acquired a held row lock');
				} catch (\OCP\DB\Exception|\Doctrine\DBAL\Exception $e) {
					$this->assertMatchesRegularExpression('/lock|timeout/i', $e->getMessage());
				}
				$this->assertFalse($entered);
			});
			$second->withTemplateWriteTransaction(1, function () use ($b, $table): void {
				$this->assertSame('first', $b->executeQuery("SELECT title FROM $table WHERE id = 1")->fetchOne());
				$b->executeStatement("UPDATE $table SET title = 'second' WHERE id = 1");
			});
			$this->assertSame('second', $a->executeQuery("SELECT title FROM $table WHERE id = 1")->fetchOne());
		} finally {
			$b->close();
			$a->executeStatement('DROP TABLE IF EXISTS ' . $table);
			$a->close();
		}
	}

	public static function serverDatabaseProvider(): array {
		return [
			'MariaDB' => ['mysql', 'SET SESSION innodb_lock_wait_timeout = 1'],
			'PostgreSQL' => ['pgsql', "SET lock_timeout = '250ms'"],
		];
	}

	private function mapper(ConnectionAdapter $db): Row2Mapper {
		$logger = $this->createMock(LoggerInterface::class);
		$user = $this->createMock(UserHelper::class);
		return new Row2Mapper('test_user', $db, $logger, $user,
			new RowSleeveMapper($db, $logger),
			new ColumnsHelper($user, $this->createMock(CircleHelper::class)),
			new ColumnMapper($db, $logger));
	}
}
