<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Tests\Migration;

use NCU\User\Directory\IUserDirectory;
use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OC\Migration\NullOutput;
use OC\Repair\Events\RepairWarningEvent;
use OCA\Guests\AppInfo\Application;
use OCA\Guests\Migration\Version1Date20180615130406;
use OCA\Guests\Migration\Version4008Date20260609101600;
use OCA\Guests\Migration\Version5000Date20261210120000;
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
class Version5000Date20261210120000Test extends TestCase {
	private const OTHER_BACKEND = 'guests_migration_test_backend';

	private static bool $createdTable = false;

	private IDBConnection $db;
	private IUserDirectory $directory;
	private IUserConfig $userConfig;
	/** @var list<string> */
	private array $uids = [];

	/**
	 * Create guests_users as the app's earlier migrations did, as installing the app drops it
	 */
	public static function createGuestsUsersTable(): bool {
		$connection = Server::get(Connection::class);
		if ($connection->tableExists('guests_users')) {
			return false;
		}
		$schema = new SchemaWrapper($connection);
		$output = new NullOutput();
		(new Version1Date20180615130406())->changeSchema($output, fn () => $schema, []);
		(new Version4008Date20260609101600(Server::get(IDBConnection::class)))->changeSchema($output, fn () => $schema, []);
		$connection->migrateToSchema($schema->getWrappedSchema());
		return true;
	}

	public static function dropGuestsUsersTable(): void {
		Server::get(IDBConnection::class)->dropTable('guests_users');
	}

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$createdTable = self::createGuestsUsersTable();
	}

	public static function tearDownAfterClass(): void {
		if (self::$createdTable) {
			self::dropGuestsUsersTable();
		}
		parent::tearDownAfterClass();
	}

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->directory = Server::get(IUserDirectory::class);
		$this->userConfig = Server::get(IUserConfig::class);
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
					$this->directory->unassign($entry);
				}
			}
			$this->userConfig->deleteUserConfig($uid, Application::APP_ID, 'email');
		}
		parent::tearDown();
	}

	private function insertGuest(string $uid, string $displayName = '', string $password = '', string $email = ''): void {
		$this->uids[] = $uid;
		$qb = $this->db->getQueryBuilder();
		$qb->insert('guests_users')
			->setValue('uid', $qb->createNamedParameter($uid))
			->setValue('uid_lower', $qb->createNamedParameter(mb_strtolower($uid)))
			->setValue('displayname', $qb->createNamedParameter($displayName))
			->setValue('password', $qb->createNamedParameter($password))
			->setValue('email', $qb->createNamedParameter($email))
			->executeStatement();
	}

	/**
	 * @return array{info: list<string>, warning: list<string>, event: list<string>}
	 */
	private function runMigration(?IDBConnection $connection = null): array {
		$messages = ['info' => [], 'warning' => [], 'event' => []];
		$output = $this->createMock(IOutput::class);
		$output->method('info')->willReturnCallback(function (string $message) use (&$messages): void {
			$messages['info'][] = $message;
		});
		$output->method('warning')->willReturnCallback(function (string $message) use (&$messages): void {
			$messages['warning'][] = $message;
		});

		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')->willReturnCallback(function (RepairWarningEvent $event) use (&$messages): void {
			$messages['event'][] = $event->getMessage();
		});

		$migration = new Version5000Date20261210120000($connection ?? $this->db, $this->directory, $this->userConfig, $eventDispatcher);
		$migration->postSchemaChange($output, fn () => $this->createMock(ISchemaWrapper::class), []);

		$own = fn (string $message): bool => stripos($message, '"guestmig_') !== false;
		return [
			'info' => array_values(array_filter($messages['info'], $own)),
			'warning' => array_values(array_filter($messages['warning'], $own)),
			'event' => array_values(array_filter($messages['event'], $own)),
		];
	}

	public function testCopiesGuests(): void {
		$this->insertGuest('guestmig_alice@example.tld', 'Alice', '3|hash-alice', 'guestmig_alice@example.tld');
		$this->insertGuest('guestmig_bob');

		$messages = $this->runMigration();

		$this->assertSame(['info' => [], 'warning' => [], 'event' => []], $messages);
		$alice = $this->directory->getByExternalId(UserBackend::BACKEND_ID, 'guestmig_alice@example.tld');
		$this->assertNotNull($alice);
		$this->assertSame('guestmig_alice@example.tld', $alice->getLegacyUid());
		$this->assertSame('guestmig_alice@example.tld', $alice->getIdentifier());
		$this->assertSame('Alice', $alice->getDisplayName());
		$this->assertNull($alice->getHome());
		$this->assertSame('3|hash-alice', $this->directory->getPasswordHash(UserBackend::BACKEND_ID, $alice));
		$bob = $this->directory->getByExternalId(UserBackend::BACKEND_ID, 'guestmig_bob');
		$this->assertNotNull($bob);
		$this->assertNull($bob->getDisplayName());
		$this->assertNull($this->directory->getPasswordHash(UserBackend::BACKEND_ID, $bob));
	}

	public function testKeepsInvitationEmailInPreference(): void {
		$uid = hash('sha256', 'guestmig_hashed@example.tld');
		$this->insertGuest($uid, email: 'guestmig_hashed@example.tld');
		$this->insertGuest('guestmig_set', email: 'guestmig_invited@example.tld');
		$this->userConfig->setValueString('guestmig_set', Application::APP_ID, 'email', 'guestmig_changed@example.tld');
		$this->insertGuest('guestmig_same@example.tld', email: 'guestmig_same@example.tld');
		$this->insertGuest('Guestmig_Case@example.tld', email: 'Guestmig_Case@example.tld');

		$this->runMigration();

		$this->assertSame('guestmig_hashed@example.tld', $this->userConfig->getValueString($uid, Application::APP_ID, 'email'));
		$this->assertSame('guestmig_changed@example.tld', $this->userConfig->getValueString('guestmig_set', Application::APP_ID, 'email'));
		$this->assertFalse($this->userConfig->hasKey('guestmig_same@example.tld', Application::APP_ID, 'email'));
		$this->assertFalse($this->userConfig->hasKey('Guestmig_Case@example.tld', Application::APP_ID, 'email'));
	}

	public function testRerunIsSilent(): void {
		$this->insertGuest('guestmig_rerun', 'Rerun');
		$this->runMigration();

		$this->assertSame(['info' => [], 'warning' => [], 'event' => []], $this->runMigration());
		$this->assertNotNull($this->directory->getByExternalId(UserBackend::BACKEND_ID, 'guestmig_rerun'));
	}

	public function testSkipsUserOfAnotherBackendWithInfo(): void {
		$this->insertGuest('guestmig_other', 'Other');
		$this->directory->assign(self::OTHER_BACKEND, 'guestmig_other', 'guestmig_other');

		$messages = $this->runMigration();

		$this->assertSame([], $messages['warning']);
		$this->assertSame([], $messages['event']);
		$this->assertCount(1, $messages['info']);
		$this->assertStringContainsString(self::OTHER_BACKEND, $messages['info'][0]);
		$this->assertNull($this->directory->getByExternalId(UserBackend::BACKEND_ID, 'guestmig_other'));
	}

	public function testRenamesUidThatIsAnotherUsersIdentifier(): void {
		$this->insertGuest('guestmig_login');
		$this->uids[] = 'guestmig_holder';
		$this->directory->assign(self::OTHER_BACKEND, 'guestmig_holder', 'guestmig_holder', identifier: 'guestmig_login');

		$messages = $this->runMigration();

		$warning = 'Guest "guestmig_login" now logs in as "guestmig_login_1": another user already uses this name, or one only differing by case';
		$this->assertSame(['info' => [], 'warning' => [$warning], 'event' => [$warning]], $messages);
	}

	public function testRenamesUidOnlyDifferingByCaseFromStoredUser(): void {
		$this->insertGuest('Guestmig_case', password: '3|hash');
		$this->uids[] = 'guestmig_case';
		$this->directory->assign(self::OTHER_BACKEND, 'guestmig_case', 'guestmig_case');

		$messages = $this->runMigration();

		$warning = 'Guest "Guestmig_case" now logs in as "Guestmig_case_1": another user already uses this name, or one only differing by case';
		$this->assertSame(['info' => [], 'warning' => [$warning], 'event' => [$warning]], $messages);
		$entry = $this->directory->getByExternalId(UserBackend::BACKEND_ID, 'Guestmig_case');
		$this->assertSame('Guestmig_case_1', $entry?->getIdentifier());
		$this->assertSame('3|hash', $entry === null ? null : $this->directory->getPasswordHash(UserBackend::BACKEND_ID, $entry));
	}

	public function testSkipsWhenTableIsGone(): void {
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('tableExists')->with('guests_users')->willReturn(false);
		$connection->expects($this->never())->method('getQueryBuilder');

		$this->assertSame(['info' => [], 'warning' => [], 'event' => []], $this->runMigration($connection));
	}
}
