<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests\Migration;

use Closure;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use NCU\User\Directory\NewDirectoryEntry;
use OC\Repair\Events\RepairWarningEvent;
use OCA\Guests\AppInfo\Application;
use OCA\Guests\UserBackend;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Copies the guests, with their password hashes, into the user directory
 *
 * The email address a guest was invited with is kept in the guests/email
 * preference, unless that preference is already set.
 */
class Version5000Date20261210120000 extends SimpleMigrationStep {
	private const BATCH_SIZE = 1000;

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IUserDirectory $directory,
		private readonly IUserConfig $userConfig,
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		if (!$this->connection->tableExists('guests_users')) {
			return;
		}

		$lastUid = null;
		do {
			$select = $this->connection->getQueryBuilder();
			$select->select('uid', 'displayname', 'password', 'email')
				->from('guests_users')
				->orderBy('uid', 'ASC')
				->setMaxResults(self::BATCH_SIZE);
			if ($lastUid !== null) {
				$select->where($select->expr()->gt('uid', $select->createNamedParameter($lastUid)));
			}
			$result = $select->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();

			$entries = [];
			$emails = [];
			foreach ($rows as $row) {
				$uid = (string)$row['uid'];
				$lastUid = $uid;
				if ($uid === '') {
					continue;
				}
				$displayName = (string)$row['displayname'];
				$password = (string)$row['password'];
				$entries[] = new NewDirectoryEntry(
					externalId: $uid,
					legacyUid: $uid,
					displayName: $displayName === '' ? null : $displayName,
					passwordHash: $password === '' ? null : $password,
				);
				$emails[$uid] = (string)$row['email'];
			}

			if ($entries === []) {
				continue;
			}
			$result = $this->directory->import(UserBackend::BACKEND_ID, $entries);
			foreach (array_keys($result->getImported()) as $uid) {
				$this->keepInvitationEmail((string)$uid, $emails[$uid] ?? '');
			}
			foreach ($result->getRenamed() as $uid => $entry) {
				$this->warn($output, 'Guest "' . $uid . '" now logs in as "' . $entry->getIdentifier() . '": another user already uses this name, or one only differing by case');
			}
			foreach ($result->getConflicts() as $uid => $owner) {
				$this->reportConflict($output, (string)$uid, $owner);
			}
		} while (count($rows) === self::BATCH_SIZE);
	}

	/**
	 * The guests/email preference defaults to the lowercased user id
	 */
	private function keepInvitationEmail(string $uid, string $email): void {
		if ($email === '' || mb_strtolower($email) === mb_strtolower($uid) || $this->userConfig->hasKey($uid, Application::APP_ID, 'email')) {
			return;
		}
		$this->userConfig->setValueString($uid, Application::APP_ID, 'email', $email);
	}

	/**
	 * @param IDirectoryEntry|null $owner the entry holding the user id, or null when another row of the batch does
	 */
	private function reportConflict(IOutput $output, string $uid, ?IDirectoryEntry $owner): void {
		if ($owner !== null && $owner->getBackendId() === UserBackend::BACKEND_ID && $owner->getExternalId() === $uid) {
			return;
		}
		if ($owner !== null && $owner->getLegacyUid() === $uid) {
			$output->info('Guest "' . $uid . '" is also an account of the ' . $owner->getBackendId() . ' user backend, which keeps the user id; the guest password is no longer used');
			return;
		}
		$this->warn($output, 'Guest "' . $uid . '" was not copied: its user id or external id is already used by another user');
	}

	private function warn(IOutput $output, string $message): void {
		$output->warning($message);
		$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($message));
	}
}
