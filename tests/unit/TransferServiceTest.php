<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Test\Unit;

use OCA\Files\Service\OwnershipTransferService;
use OCA\Guests\AuditLog\Operation;
use OCA\Guests\BackgroundJob\TransferJob;
use OCA\Guests\Db\Transfer;
use OCA\Guests\Db\TransferMapper;
use OCA\Guests\TransferService;
use OCP\AppFramework\QueryException;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Notification\IManager as INotificationManager;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TransferServiceTest extends TestCase {
	private ContainerInterface&MockObject $container;
	private IShareManager&MockObject $shareManager;
	private IJobList&MockObject $jobList;
	private TransferMapper&MockObject $transferMapper;
	private IEventDispatcher&MockObject $eventDispatcher;
	private TransferService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->container = $this->createMock(ContainerInterface::class);
		$this->shareManager = $this->createMock(IShareManager::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->transferMapper = $this->createMock(TransferMapper::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);

		$this->service = new TransferService(
			$this->container,
			$this->shareManager,
			$this->createMock(INotificationManager::class),
			$this->jobList,
			$this->transferMapper,
			$this->createMock(LoggerInterface::class),
			$this->eventDispatcher,
		);
	}

	private function createUser(string $uid): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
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

	public function testAddTransferJobLogsAuditEvent(): void {
		$this->transferMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Transfer $transfer): Transfer {
				$transfer->setId(42);
				return $transfer;
			});
		$this->jobList->expects($this->once())
			->method('add')
			->with(TransferJob::class, ['id' => 42]);
		$this->expectAuditEvent(
			Operation::TransferRequested,
			'Transfer of guest %s to user %s was requested',
			['guestUserId' => 'guest@example.tld', 'targetUserId' => 'alice'],
		);

		$this->service->addTransferJob($this->createUser('admin'), $this->createUser('guest@example.tld'), 'alice');
	}

	public function testTransferLogsAuditEvent(): void {
		$guest = $this->createUser('guest@example.tld');
		$target = $this->createUser('alice');
		$target->method('getEMailAddress')->willReturn('alice@example.tld');

		$ownershipTransferService = $this->createMock(OwnershipTransferService::class);
		$ownershipTransferService->expects($this->once())
			->method('transfer')
			->with($guest, $target, '/', null, true, true);
		$this->container->method('get')
			->with(OwnershipTransferService::class)
			->willReturn($ownershipTransferService);
		$this->shareManager->method('getSharedWith')->willReturn([]);
		$this->expectAuditEvent(
			Operation::GuestDataTransferred,
			'Data of guest %s was transferred to user %s',
			['guestUserId' => 'guest@example.tld', 'targetUserId' => 'alice'],
		);

		$this->service->transfer($guest, $target);
	}

	public function testFailedTransferLogsNothing(): void {
		$this->container->method('get')
			->willThrowException(new QueryException('not available'));
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->expectException(QueryException::class);
		$this->service->transfer($this->createUser('guest@example.tld'), $this->createUser('alice'));
	}
}
