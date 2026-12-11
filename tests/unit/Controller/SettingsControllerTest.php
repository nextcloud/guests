<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Test\Unit\Controller;

use OCA\Guests\AppWhitelist;
use OCA\Guests\AuditLog\Operation;
use OCA\Guests\Config;
use OCA\Guests\Controller\SettingsController;
use OCP\AppFramework\Services\IAppConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class SettingsControllerTest extends TestCase {
	private IRequest&MockObject $request;
	private Config&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private AppWhitelist&MockObject $appWhitelist;
	private IEventDispatcher&MockObject $eventDispatcher;
	private SettingsController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->config = $this->createMock(Config::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appWhitelist = $this->createMock(AppWhitelist::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);

		$this->controller = new SettingsController(
			$this->request,
			$this->config,
			$this->appConfig,
			$this->appWhitelist,
			$this->eventDispatcher,
		);
	}

	private function setConfigWithQuota(string $quota): void {
		$this->controller->setConfig(false, [], false, true, false, [], $quota);
	}

	public function testSetConfigStoresValidQuota(): void {
		$this->config->expects($this->once())
			->method('setGuestQuota')
			->with('500 MB');

		$this->setConfigWithQuota('500 MB');
	}

	public function testSetConfigStoresDefaultSentinel(): void {
		$this->config->expects($this->once())
			->method('setGuestQuota')
			->with('default');

		$this->setConfigWithQuota('default');
	}

	public function testSetConfigStoresUnlimited(): void {
		$this->config->expects($this->once())
			->method('setGuestQuota')
			->with('none');

		$this->setConfigWithQuota('none');
	}

	public function testSetConfigIgnoresQuotaWithoutUnit(): void {
		$this->config->expects($this->never())
			->method('setGuestQuota');

		$this->setConfigWithQuota('500');
	}

	public function testSetConfigIgnoresGarbageQuota(): void {
		$this->config->expects($this->never())
			->method('setGuestQuota');

		$this->setConfigWithQuota('not a size');
	}

	private function expectAuditEvent(Operation $operation, string $message, array $parameters): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (object $event) use ($operation, $message, $parameters): void {
				$this->assertInstanceOf(CriticalActionPerformedEvent::class, $event);
				$this->assertSame($operation->value, $event->getOperation());
				$this->assertSame($message, $event->getLogMessage());
				$this->assertSame($parameters, $event->getParameters());
			});
	}

	public function testSetConfigLogsAuditEvent(): void {
		$this->expectAuditEvent(
			Operation::SettingsUpdated,
			'Guest settings were updated: app whitelist enabled %s, whitelisted apps %s, external storage allowed %s, other users hidden %s, guest creation restricted to groups %s, guest quota %s, hashed email as user ID %s',
			[
				'useWhitelist' => 1,
				'whitelist' => 'files,spreed',
				'allowExternalStorage' => 0,
				'hideUsers' => 1,
				'createRestrictedToGroup' => 'staff,admin',
				'guestQuota' => '',
				'useHashedEmailAsUserID' => 0,
			],
		);

		$this->controller->setConfig(true, [' files ', 'spreed'], false, false, true, ['staff', 'admin'], 'not a size');
	}

	public function testResetWhitelistLogsAuditEvent(): void {
		$this->appConfig->expects($this->once())
			->method('deleteAppValue');
		$this->expectAuditEvent(Operation::AppWhitelistReset, 'The guest app whitelist was reset to the default', []);

		$this->controller->resetWhitelist();
	}
}
