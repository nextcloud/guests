<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Service;

use NCU\User\Directory\IUserDirectory;
use OCA\Guests\AppInfo\Application;
use OCA\Guests\AuditLog\Operation;
use OCA\Guests\ConfigLexicon;
use OCA\Guests\UserBackend;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;

/**
 * Converts a regular account into a guest account by moving it from the core
 * "Database" user backend into the guests backend.
 *
 * The user ID is preserved, so all existing account data, home storage and
 * mounts stay valid, and the password hash stays on the account. The caller
 * is responsible for checking eligibility (database backend, never logged in,
 * not already a guest).
 */
class ConversionService {
	private const DATABASE_BACKEND_ID = 'database';

	public function __construct(
		private readonly IUserDirectory $directory,
		private readonly IUserConfig $userConfig,
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	public function convertToGuest(IUser $user, IUser $createdBy): void {
		$this->moveToGuestBackend($user);
		$this->userConfig->setValueString($user->getUID(), Application::APP_ID, ConfigLexicon::USER_CREATED_BY, $createdBy->getUID());

		$this->eventDispatcher->dispatchTyped(Operation::ConvertedToGuest->event(
			'Account %s was converted to a guest account by %s',
			['userId' => $user->getUID(), 'createdBy' => $createdBy->getUID()],
		));
	}

	/**
	 * Move an account of the "Database" user backend to the guests backend
	 *
	 * Its current email address becomes the guest's email address, which guests cannot change.
	 *
	 * @throws \RuntimeException if the account is not in the "Database" user backend
	 */
	public function moveToGuestBackend(IUser $user): void {
		$uid = $user->getUID();
		$entry = $this->directory->getByUid($uid);
		if ($entry === null || $entry->getBackendId() !== self::DATABASE_BACKEND_ID) {
			throw new \RuntimeException('"' . $uid . '" is not an account of the Database user backend');
		}

		$this->directory->reassign(self::DATABASE_BACKEND_ID, $entry, UserBackend::BACKEND_ID, $entry->getUid(), keepPasswordHash: true);

		$email = $user->getSystemEMailAddress() ?? '';
		if ($email !== '' && !$this->userConfig->hasKey($entry->getUid(), Application::APP_ID, 'email')) {
			$this->userConfig->setValueString($entry->getUid(), Application::APP_ID, 'email', $email);
		}
	}
}
