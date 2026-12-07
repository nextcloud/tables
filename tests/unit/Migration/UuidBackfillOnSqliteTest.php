<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OC\DB\ConnectionFactory;
use OC\DB\SchemaWrapper;
use OC\Migration\NullOutput;
use OC\SystemConfig;
use OCA\Tables\Migration\Version2020Date20260513185340;
use OCA\Tables\Migration\Version2200Date20260819000000;
use OCA\Tables\Migration\Version2202Date20260825184226;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The uuid backfills against an SQLite database, where a select cursor stays open while the loop writes.
 * Triggers count the uuid writes and abort past a limit, so a backfill that does not terminate fails instead of hanging.
 */
class UuidBackfillOnSqliteTest extends TestCase {
	private const MAX_WRITES = 100;
	private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

	private string $path;
	private Connection $connection;
	private ConnectionAdapter $db;
	private string $prefix;

	protected function setUp(): void {
		parent::setUp();
		$this->path = tempnam(sys_get_temp_dir(), 'tables-uuid-backfill-');
		$factory = new ConnectionFactory(Server::get(SystemConfig::class));
		$this->connection = $factory->getConnection('sqlite3', ['path' => $this->path, 'user' => '', 'password' => '']);
		$this->db = new ConnectionAdapter($this->connection);
		$this->prefix = $this->connection->getPrefix();
		$this->createSchema();
	}

	protected function tearDown(): void {
		$this->connection->close();
		foreach (['', '-wal', '-shm'] as $suffix) {
			if (file_exists($this->path . $suffix)) {
				unlink($this->path . $suffix);
			}
		}
		parent::tearDown();
	}

	public function testViewsAndColumnsEachGetOneDistinctUuid(): void {
		$this->exec("INSERT INTO {$this->prefix}tables_views (table_id, title) VALUES (1, 'Open'), (1, 'Closed'), (1, 'Mine'), (2, 'All')");
		$this->exec("INSERT INTO {$this->prefix}tables_columns (table_id, title, selection_options) VALUES (1, 'Name', NULL), (1, 'Status', '[{\"id\":1,\"label\":\"Open\"},{\"id\":2,\"label\":\"Closed\"}]'), (2, 'Amount', '')");

		$this->migrate(new Version2020Date20260513185340($this->db));

		$this->assertUuidsSetOnce('tables_views', 4);
		$this->assertUuidsSetOnce('tables_columns', 3);
		$options = json_decode((string)$this->connection->executeQuery("SELECT selection_options FROM {$this->prefix}tables_columns WHERE title = 'Status'")->fetchOne(), true);
		$this->assertCount(2, $options);
		foreach ($options as $option) {
			$this->assertMatchesRegularExpression(self::UUID_PATTERN, $option['uuid']);
		}
	}

	public function testTablesEachGetOneDistinctUuid(): void {
		$this->exec("INSERT INTO {$this->prefix}tables_tables (title) VALUES ('Requests'), ('Projects'), ('Contacts')");

		$this->migrate(new Version2200Date20260819000000($this->db));

		$this->assertUuidsSetOnce('tables_tables', 3);
	}

	public function testSelectionOptionsWithoutUuidGetOne(): void {
		$this->exec("INSERT INTO {$this->prefix}tables_columns (table_id, title, selection_options, uuid) VALUES (1, 'Status', '[{\"id\":1,\"label\":\"Open\"}]', '0190a8d0-0000-7000-8000-000000000001'), (1, 'Kind', '[{\"id\":1,\"label\":\"Bug\",\"uuid\":\"0190a8d0-0000-7000-8000-000000000002\"}]', '0190a8d0-0000-7000-8000-000000000003')");

		$this->migrate(new Version2202Date20260825184226($this->db));

		$rows = $this->connection->executeQuery("SELECT title, selection_options FROM {$this->prefix}tables_columns ORDER BY id")->fetchAllKeyValue();
		$this->assertMatchesRegularExpression(self::UUID_PATTERN, json_decode($rows['Status'], true)[0]['uuid']);
		$this->assertSame('0190a8d0-0000-7000-8000-000000000002', json_decode($rows['Kind'], true)[0]['uuid']);
	}

	private function migrate(Version2020Date20260513185340|Version2200Date20260819000000|Version2202Date20260825184226 $migration): void {
		$migration->postSchemaChange(new NullOutput(), fn () => new SchemaWrapper($this->connection), []);
	}

	private function assertUuidsSetOnce(string $table, int $expectedRows): void {
		$uuids = $this->connection->executeQuery("SELECT uuid FROM {$this->prefix}{$table}")->fetchFirstColumn();
		$this->assertCount($expectedRows, $uuids);
		foreach ($uuids as $uuid) {
			$this->assertMatchesRegularExpression(self::UUID_PATTERN, (string)$uuid);
		}
		$this->assertCount($expectedRows, array_unique($uuids));
		$writes = $this->connection->executeQuery("SELECT writes FROM {$this->prefix}test_uuid_writes WHERE table_name = ?", [$table])->fetchOne();
		$this->assertSame($expectedRows, (int)$writes, "every row of $table gets its uuid written exactly once");
	}

	private function createSchema(): void {
		$p = $this->prefix;
		$this->exec("CREATE TABLE {$p}tables_tables (id INTEGER PRIMARY KEY AUTOINCREMENT, title VARCHAR(200) NOT NULL, uuid VARCHAR(36) DEFAULT NULL)");
		$this->exec("CREATE UNIQUE INDEX tables_tables_uuid_uniq ON {$p}tables_tables (uuid)");
		$this->exec("CREATE TABLE {$p}tables_views (id INTEGER PRIMARY KEY AUTOINCREMENT, table_id INTEGER NOT NULL, title VARCHAR(200) NOT NULL, uuid VARCHAR(36) DEFAULT NULL)");
		$this->exec("CREATE UNIQUE INDEX tables_views_uuid_uniq ON {$p}tables_views (table_id, uuid)");
		$this->exec("CREATE TABLE {$p}tables_columns (id INTEGER PRIMARY KEY AUTOINCREMENT, table_id INTEGER NOT NULL, title VARCHAR(200) NOT NULL, selection_options CLOB DEFAULT NULL, uuid VARCHAR(36) DEFAULT NULL)");
		$this->exec("CREATE UNIQUE INDEX tables_col_uuid_uniq ON {$p}tables_columns (table_id, uuid)");

		$this->exec("CREATE TABLE {$p}test_uuid_writes (table_name VARCHAR(64) PRIMARY KEY, writes INTEGER NOT NULL)");
		foreach (['tables_tables', 'tables_views', 'tables_columns'] as $table) {
			$this->exec("INSERT INTO {$p}test_uuid_writes (table_name, writes) VALUES ('$table', 0)");
			$this->exec("CREATE TRIGGER {$table}_count_uuid_writes AFTER UPDATE OF uuid ON {$p}{$table} BEGIN "
				. "UPDATE {$p}test_uuid_writes SET writes = writes + 1 WHERE table_name = '$table'; "
				. "SELECT RAISE(ABORT, 'uuid backfill of $table does not terminate') WHERE (SELECT writes FROM {$p}test_uuid_writes WHERE table_name = '$table') > " . self::MAX_WRITES . '; '
				. 'END');
		}
	}

	private function exec(string $sql): void {
		$this->connection->executeStatement($sql);
	}
}
