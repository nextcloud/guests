<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Test\Unit\AuditLog;

use OCA\Guests\AuditLog\Operation;
use Test\TestCase;

class OperationTest extends TestCase {
	public function testOperationIdsMatchFormat(): void {
		foreach (Operation::cases() as $operation) {
			$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
		}
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::TransferRequested->event('Transfer of guest %s to user %s was requested', ['guestUserId' => 'guest@example.tld', 'targetUserId' => 'alice']);

		$this->assertSame('Transfer of guest %s to user %s was requested', $event->getLogMessage());
		$this->assertSame(['guestUserId' => 'guest@example.tld', 'targetUserId' => 'alice'], $event->getParameters());
		$this->assertSame('guests.transfer.requested', $event->getOperation());
	}

	public function testNullParameterBecomesEmptyString(): void {
		$event = Operation::GuestDataTransferred->event('Data of guest %s was transferred to user %s', ['guestUserId' => 'guest@example.tld', 'targetUserId' => null]);

		$this->assertSame(['guestUserId' => 'guest@example.tld', 'targetUserId' => ''], $event->getParameters());
	}
}
