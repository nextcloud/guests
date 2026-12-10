<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Test\Unit;

use NCU\User\Directory\IUserDirectory;
use OC\User\User;
use OCA\Guests\Config;
use OCA\Guests\UserBackend;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Security\IHasher;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * @group DB
 */
class UserBackendTest extends TestCase {
	private const OTHER_BACKEND = 'guests_backend_test_other';

	private Config&MockObject $config;
	private IUserDirectory $directory;
	private IUserConfig $userConfig;
	private UserBackend $backend;
	/** @var list<string> */
	private array $emailUids = [];

	private function clearGuests(): void {
		$this->directory->unassignAll(UserBackend::BACKEND_ID);
		$this->directory->unassignAll(self::OTHER_BACKEND);
		foreach ($this->emailUids as $uid) {
			$this->userConfig->deleteUserConfig($uid, 'settings', 'email');
		}
	}

	protected function setUp(): void {
		parent::setUp();

		$this->directory = Server::get(IUserDirectory::class);
		$this->userConfig = Server::get(IUserConfig::class);
		$this->clearGuests();

		$this->config = $this->createMock(Config::class);

		$this->backend = new UserBackend(
			$this->createMock(IEventDispatcher::class),
			$this->directory,
			Server::get(IDBConnection::class),
			$this->config,
			Server::get(IHasher::class)
		);
	}

	protected function tearDown(): void {
		$this->clearGuests();

		parent::tearDown();
	}

	private function setEmail(string $uid, string $email): void {
		$this->emailUids[] = $uid;
		(new User($uid, $this->backend, $this->createMock(IEventDispatcher::class)))->setSystemEMailAddress($email);
	}

	public function testCreate(): void {
		$this->assertTrue($this->backend->createUser('foo@example.tld', 'bar'));
		$this->assertTrue($this->backend->userExists('foo@example.tld'));

		$this->assertEquals(['foo@example.tld'], $this->backend->getUsers());
		$this->assertSame(1, $this->backend->countUsers());
		$this->assertSame('foo@example.tld', $this->backend->checkPassword('foo@example.tld', 'bar'));
		$this->assertFalse($this->backend->checkPassword('foo@example.tld', 'wrong'));
	}

	public function testNoListing(): void {
		$this->backend->createUser('foo@example.tld', 'bar');
		$this->assertTrue($this->backend->userExists('foo@example.tld'));

		$this->assertEquals(['foo@example.tld'], $this->backend->getUsers());

		$this->backend->setAllowListing(false);

		$this->assertEquals([], $this->backend->getUsers());
	}

	public function testHashedUid(): void {
		$email = 'foo@example.tld';
		$uid = hash('sha256', $email);
		$this->backend->createUser($uid, 'bar');
		$this->setEmail($uid, $email);
		$this->backend->setDisplayName($uid, 'foo');
		$this->assertTrue($this->backend->userExists($email));
		$this->assertSame($uid, $this->backend->getRealUID($email));

		$this->assertEquals($uid, $this->backend->checkPassword($email, 'bar'));
		$this->assertEquals($uid, $this->backend->checkPassword('FOO@example.tld', 'bar'));

		$this->assertEquals('foo', $this->backend->getDisplayName($uid));
		$this->assertEquals('foo', $this->backend->getDisplayName($email));
		$this->assertEquals(['foo'], array_values($this->backend->getDisplayNames($uid)));
		$this->assertEquals(['foo'], array_values($this->backend->getDisplayNames($email)));
		$this->assertEquals(['foo'], array_values($this->backend->getDisplayNames(substr($email, 0, 10))));
	}

	public function testCustomLoginNameUid(): void {
		// A free-form UID (neither an email nor a sha256 hash) must be recognised.
		$uid = 'karl';
		$email = 'karl.doe@example.tld';
		$this->backend->createUser($uid, 'bar');
		$this->setEmail($uid, $email);
		$this->backend->setDisplayName($uid, 'Karl Doe');

		$this->assertTrue($this->backend->userExists($uid));
		$this->assertEquals($uid, $this->backend->getRealUID($uid));
		$this->assertEquals($uid, $this->backend->checkPassword($uid, 'bar'));
		$this->assertEquals($uid, $this->backend->checkPassword($email, 'bar'));
		$this->assertEquals($uid, $this->backend->loginName2UserName($email));
		$this->assertEquals('Karl Doe', $this->backend->getDisplayName($uid));
	}

	public function testUidIsCaseInsensitive(): void {
		$this->backend->createUser('Foo@example.tld', 'bar');

		$this->assertTrue($this->backend->userExists('foo@example.tld'));
		$this->assertSame('Foo@example.tld', $this->backend->getRealUID('FOO@EXAMPLE.TLD'));
		$this->assertSame('Foo@example.tld', $this->backend->loginName2UserName('foo@example.tld'));
		$this->assertSame('Foo@example.tld', $this->backend->checkPassword('foo@example.tld', 'bar'));
		$this->assertFalse($this->backend->createUser('foo@EXAMPLE.tld', 'bar'));
	}

	public function testDoesNotSeeUsersOfOtherBackends(): void {
		$this->directory->assign(self::OTHER_BACKEND, 'other@example.tld', 'other@example.tld');

		$this->assertFalse($this->backend->userExists('other@example.tld'));
		$this->assertFalse($this->backend->checkPassword('other@example.tld', 'bar'));
		$this->assertFalse($this->backend->getHome('other@example.tld'));
		$this->assertSame([], $this->backend->getUsers());
		$this->expectException(\RuntimeException::class);
		$this->backend->getRealUID('other@example.tld');
	}

	public function testCreateRefusesUidOfAnotherBackend(): void {
		$this->directory->assign(self::OTHER_BACKEND, 'karl', 'karl', loginName: 'karl.login');

		$this->assertFalse($this->backend->createUser('Karl', 'bar'));
		$this->assertFalse($this->backend->createUser('KARL.LOGIN', 'bar'));
		$this->assertSame(0, $this->backend->countUsers());
	}

	public function testRenamedGuestLogsInWithLoginName(): void {
		$hash = Server::get(IHasher::class)->hash('bar');
		$guest = $this->directory->assign(UserBackend::BACKEND_ID, 'Karl', 'Karl', passwordHash: $hash);
		$this->directory->setLoginName(UserBackend::BACKEND_ID, $guest, 'karl.login');

		$this->assertTrue($this->backend->userExists('Karl'));
		$this->assertFalse($this->backend->checkPassword('Karl', 'bar'));
		$this->assertSame('Karl', $this->backend->checkPassword('Karl.Login', 'bar'));
		$this->assertSame('Karl', $this->backend->loginName2UserName('karl.login'));
	}

	public function testDeleteUser(): void {
		$this->backend->createUser('foo@example.tld', 'bar');

		$this->assertTrue($this->backend->deleteUser('foo@example.tld'));
		$this->assertFalse($this->backend->userExists('foo@example.tld'));
		$this->assertFalse($this->backend->deleteUser('foo@example.tld'));
		$this->assertTrue($this->backend->createUser('foo@example.tld', 'bar'));
	}

	public function testGetHome(): void {
		$this->config->method('getHome')->with('foo@example.tld')->willReturn('/data/foo@example.tld');
		$this->backend->createUser('foo@example.tld', 'bar');

		$this->assertSame('/data/foo@example.tld', $this->backend->getHome('FOO@example.tld'));
	}

	public function testPasswordHash(): void {
		$this->backend->createUser('foo@example.tld', 'bar');
		$hash = Server::get(IHasher::class)->hash('baz');

		$this->assertTrue($this->backend->setPasswordHash('foo@example.tld', $hash));
		$this->assertSame($hash, $this->backend->getPasswordHash('foo@example.tld'));
		$this->assertSame('foo@example.tld', $this->backend->checkPassword('foo@example.tld', 'baz'));
		$this->assertNull($this->backend->getPasswordHash('missing@example.tld'));
		$this->assertFalse($this->backend->setPasswordHash('missing@example.tld', $hash));

		$this->assertTrue($this->backend->setPassword('foo@example.tld', 'qux'));
		$this->assertSame('foo@example.tld', $this->backend->checkPassword('foo@example.tld', 'qux'));
	}

	/**
	 * An outdated hash has to be upgraded no matter whether the guest logged
	 * in with the user id or with the email address.
	 */
	public function testOutdatedPasswordHashIsUpgradedOnEmailLogin(): void {
		$email = 'foo@example.tld';
		$uid = hash('sha256', $email);
		$this->backend->createUser($uid, 'bar');
		$this->setEmail($uid, $email);

		// An unprefixed bcrypt hash is a legacy hash, so verifying it always
		// hands back a replacement hash.
		$legacyHash = password_hash('bar', PASSWORD_BCRYPT);
		$entry = $this->directory->getByExternalId(UserBackend::BACKEND_ID, $uid);
		$this->assertNotNull($entry);
		$this->directory->setPasswordHash(UserBackend::BACKEND_ID, $entry, $legacyHash);

		$this->assertEquals($uid, $this->backend->checkPassword($email, 'bar'));

		$this->assertNotEquals($legacyHash, $this->backend->getPasswordHash($uid));
	}

	/**
	 * Searching orders by display name first, which also decides which
	 * guests a limited search returns.
	 */
	public function testSearchIsOrderedByDisplayName(): void {
		$this->backend->createUser('aaa@example.tld', 'bar');
		$this->backend->setDisplayName('aaa@example.tld', 'Zoe');
		$this->backend->createUser('zzz@example.tld', 'bar');
		$this->backend->setDisplayName('zzz@example.tld', 'Alice');

		$this->assertEquals(['Alice', 'Zoe'], array_values($this->backend->getDisplayNames('example.tld')));
		$this->assertEquals(['Alice'], array_values($this->backend->getDisplayNames('example.tld', 1)));
	}
}
