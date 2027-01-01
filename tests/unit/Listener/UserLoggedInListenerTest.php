<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Test\Unit\Listener;

use OCA\Guests\Listener\UserLoggedInListener;
use OCA\Guests\RestrictionManager;
use OCP\IUser;
use OCP\User\Events\UserLoggedInEvent;
use Test\TestCase;

class UserLoggedInListenerTest extends TestCase {
	public function testAllRestrictionsAreSetUpForTheUserOfTheEvent(): void {
		$user = $this->createMock(IUser::class);
		$restrictionManager = $this->createMock(RestrictionManager::class);
		$restrictionManager->expects($this->once())->method('verifyAccess')->with($user);
		$restrictionManager->expects($this->once())->method('setupRestrictions')->with($user);
		$restrictionManager->expects($this->once())->method('lateSetupRestrictions')->with($user);

		$listener = new UserLoggedInListener($restrictionManager);
		$listener->handle(new UserLoggedInEvent($user, 'guest', null, false));
	}
}
