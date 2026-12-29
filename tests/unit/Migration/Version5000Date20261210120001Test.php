<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Tests\Migration;

use NCU\User\Directory\IUserDirectory;
use OC\Repair\Events\RepairWarningEvent;
use OCA\Guests\Migration\Version5000Date20261210120000;
use OCA\Guests\Migration\Version5000Date20261210120001;
use OCA\Guests\UserBackend;
use OCP\Config\IUserConfig;
use OCP\DB\ISchemaWrapper;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use Test\TestCase;

/**
 * @group DB
 */
class Version5000Date20261210120001Test extends TestCase {
	private const OTHER_BACKEND = 'guests_migration_test_backend';

	private static bool $createdTable = false;

	private IDBConnection $db;
	private IUserDirectory $directory;
	/** @var list<string> */
	private array $uids = [];

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$createdTable = Version5000Date20261210120000Test::createGuestsUsersTable();
	}

	public static function tearDownAfterClass(): void {
		if (self::$createdTable) {
			Version5000Date20261210120000Test::dropGuestsUsersTable();
		}
		parent::tearDownAfterClass();
	}

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->directory = Server::get(IUserDirectory::class);
	}

	protected function tearDown(): void {
		foreach ($this->uids as $uid) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('guests_users')
				->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
				->executeStatement();
			foreach ([UserBackend::BACKEND_ID, self::OTHER_BACKEND] as $backendId) {
				$entry = $this->directory->getByExternalId($backendId, $uid);
				if ($entry !== null) {
					$this->directory->unassign($entry->getBackendId(), $entry);
				}
			}
		}
		parent::tearDown();
	}

	private function insertGuest(string $uid): void {
		$this->uids[] = $uid;
		$qb = $this->db->getQueryBuilder();
		$qb->insert('guests_users')
			->setValue('uid', $qb->createNamedParameter($uid))
			->setValue('uid_lower', $qb->createNamedParameter(mb_strtolower($uid)))
			->setValue('password', $qb->createNamedParameter('3|hash'))
			->executeStatement();
	}

	private function runCopyMigration(): void {
		$migration = new Version5000Date20261210120000($this->db, $this->directory, Server::get(IUserConfig::class), $this->createMock(IEventDispatcher::class));
		$migration->postSchemaChange($this->createMock(IOutput::class), fn () => $this->createMock(ISchemaWrapper::class), []);
	}

	public function testDropsTableWhenAllGuestsAreAccountedFor(): void {
		$this->insertGuest('guestmig_copied');
		$this->insertGuest('guestmig_other');
		$this->directory->assign(self::OTHER_BACKEND, 'guestmig_other', 'guestmig_other');
		$this->runCopyMigration();

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('guests_users')->willReturn(true);
		$schema->expects($this->once())->method('dropTable')->with('guests_users');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('warning');
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->never())->method('dispatchTyped');

		$migration = new Version5000Date20261210120001($this->db, $this->directory, $eventDispatcher);
		$this->assertSame($schema, $migration->changeSchema($output, fn () => $schema, []));
	}

	public function testKeepsTableWithUncopiedGuests(): void {
		$this->insertGuest('guestmig_uncopied');

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('guests_users')->willReturn(true);
		$schema->expects($this->never())->method('dropTable');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('guests_users table is kept'));
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->once())->method('dispatchTyped')
			->with($this->callback(fn (RepairWarningEvent $event): bool => str_contains($event->getMessage(), 'guests_users table is kept')));

		$migration = new Version5000Date20261210120001($this->db, $this->directory, $eventDispatcher);
		$this->assertNull($migration->changeSchema($output, fn () => $schema, []));
	}

	public function testKeepsTableWhenAGuestOnlyMatchesAnotherUserByCase(): void {
		$this->insertGuest('Guestmig_case');
		$this->uids[] = 'guestmig_case';
		$this->directory->assign(self::OTHER_BACKEND, 'guestmig_case', 'guestmig_case');

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('guests_users')->willReturn(true);
		$schema->expects($this->never())->method('dropTable');

		$migration = new Version5000Date20261210120001($this->db, $this->directory, $this->createMock(IEventDispatcher::class));
		$this->assertNull($migration->changeSchema($this->createMock(IOutput::class), fn () => $schema, []));
	}

	public function testDropsTableFromSchemaWhenDatabaseNoLongerHasIt(): void {
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('tableExists')->with('guests_users')->willReturn(false);
		$connection->expects($this->never())->method('getQueryBuilder');
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('guests_users')->willReturn(true);
		$schema->expects($this->once())->method('dropTable')->with('guests_users');

		$migration = new Version5000Date20261210120001($connection, $this->directory, $this->createMock(IEventDispatcher::class));
		$this->assertSame($schema, $migration->changeSchema($this->createMock(IOutput::class), fn () => $schema, []));
	}

	public function testDoesNothingWithoutTable(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('guests_users')->willReturn(false);
		$schema->expects($this->never())->method('dropTable');

		$migration = new Version5000Date20261210120001($this->db, $this->directory, $this->createMock(IEventDispatcher::class));
		$this->assertNull($migration->changeSchema($this->createMock(IOutput::class), fn () => $schema, []));
	}
}
