<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Test\Unit\Service;

use NCU\User\Directory\IUserDirectory;
use OCA\Guests\AppInfo\Application;
use OCA\Guests\AuditLog\Operation;
use OCA\Guests\ConfigLexicon;
use OCA\Guests\Service\ConversionService;
use OCA\Guests\UserBackend;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * @group DB
 */
class ConversionServiceTest extends TestCase {
	private const HASH = '3|$argon2id$v=19$dummyhash';

	private IUserDirectory $directory;
	private IUserConfig $userConfig;
	private IEventDispatcher&MockObject $eventDispatcher;
	private ConversionService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->directory = Server::get(IUserDirectory::class);
		$this->userConfig = Server::get(IUserConfig::class);
		$this->cleanup();
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->service = new ConversionService($this->directory, $this->userConfig, $this->eventDispatcher);
	}

	protected function tearDown(): void {
		$this->cleanup();
		parent::tearDown();
	}

	private function cleanup(): void {
		$entry = $this->directory->getByUid('karl');
		if ($entry !== null) {
			$this->directory->unassign($entry->getBackendId(), $entry);
		}
		foreach ([ConfigLexicon::USER_CREATED_BY, 'email'] as $key) {
			$this->userConfig->deleteUserConfig('karl', Application::APP_ID, $key);
		}
	}

	private function createUser(string $email = 'karl.doe@example.tld'): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('karl');
		$user->method('getSystemEMailAddress')->willReturn($email === '' ? null : $email);
		return $user;
	}

	public function testConvertToGuest(): void {
		$entry = $this->directory->assign('database', 'karl', 'karl', 'Karl Doe');
		$this->directory->setPasswordHash('database', $entry, self::HASH);
		$createdBy = $this->createMock(IUser::class);
		$createdBy->method('getUID')->willReturn('admin');

		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (object $event): void {
				$this->assertInstanceOf(CriticalActionPerformedEvent::class, $event);
				$this->assertSame(Operation::ConvertedToGuest->value, $event->getOperation());
				$this->assertSame('Account %s was converted to a guest account by %s', $event->getLogMessage());
				$this->assertSame(['userId' => 'karl', 'createdBy' => 'admin'], $event->getParameters());
			});

		$this->service->convertToGuest($this->createUser(), $createdBy);

		// The account moved from the database backend to the guests backend,
		// keeping its user ID, display name and password hash.
		$this->assertNull($this->directory->getByExternalId('database', 'karl'));
		$guest = $this->directory->getByExternalId(UserBackend::BACKEND_ID, 'karl');
		$this->assertNotNull($guest);
		$this->assertSame($entry->getId(), $guest->getId());
		$this->assertSame('karl', $guest->getUid());
		$this->assertSame('Karl Doe', $guest->getDisplayName());
		$this->assertSame(self::HASH, $guest->getPasswordHash());
		$this->assertSame('admin', $this->userConfig->getValueString('karl', Application::APP_ID, ConfigLexicon::USER_CREATED_BY));
		$this->assertSame('karl.doe@example.tld', $this->userConfig->getValueString('karl', Application::APP_ID, 'email'));
	}

	public function testKeepsGuestEmailPreference(): void {
		$this->directory->assign('database', 'karl', 'karl');
		$this->userConfig->setValueString('karl', Application::APP_ID, 'email', 'invited@example.tld');

		$this->service->moveToGuestBackend($this->createUser());

		$this->assertSame('invited@example.tld', $this->userConfig->getValueString('karl', Application::APP_ID, 'email'));
	}

	public function testRefusesUserOfAnotherBackend(): void {
		$this->directory->assign('guests_conversion_test_backend', 'karl', 'karl');

		$this->expectException(\RuntimeException::class);
		$this->service->moveToGuestBackend($this->createUser(''));
	}
}
