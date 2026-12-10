<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Guests;

use InvalidArgumentException;
use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OCP\AppFramework\Db\TTransactional;
use OCP\Cache\CappedMemoryCache;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Security\Events\ValidatePasswordPolicyEvent;
use OCP\Security\IHasher;
use OCP\User\Backend\ABackend;
use OCP\User\Backend\ICheckPasswordBackend;
use OCP\User\Backend\ICountUsersBackend;
use OCP\User\Backend\IGetDisplayNameBackend;
use OCP\User\Backend\IGetHomeBackend;
use OCP\User\Backend\IGetRealUIDBackend;
use OCP\User\Backend\IPasswordHashBackend;
use OCP\User\Backend\ISetDisplayNameBackend;
use OCP\User\Backend\ISetPasswordBackend;

/**
 * Guest accounts, stored in the user directory with the user id as external id
 *
 * Guests are found by user id or by email address, and log in with their
 * directory identifier or their email address.
 */
class UserBackend extends ABackend implements
	ISetPasswordBackend,
	ISetDisplayNameBackend,
	IGetDisplayNameBackend,
	ICheckPasswordBackend,
	IGetHomeBackend,
	ICountUsersBackend,
	IGetRealUIDBackend,
	IPasswordHashBackend {
	use TTransactional;

	public const BACKEND_ID = 'guests';

	/** @var CappedMemoryCache<string|false> user ids of guests by email address */
	private CappedMemoryCache $uidByEmail;

	private bool $allowListing = true;

	public function __construct(
		private readonly IEventDispatcher $eventDispatcher,
		private readonly IUserDirectory $directory,
		private readonly IDBConnection $connection,
		private readonly Config $config,
		private readonly IHasher $hasher,
	) {
		$this->uidByEmail = new CappedMemoryCache();
	}

	public function setAllowListing(bool $allow): void {
		$this->allowListing = $allow;
	}

	/**
	 * Creates a new user. Basic checking of username is done in OC_User
	 * itself, not in its subclasses.
	 */
	public function createUser(string $uid, string $password): bool {
		if ($this->directory->getByLegacyUid($uid) !== null || $this->directory->getByIdentifier($uid) !== null) {
			return false;
		}

		$this->eventDispatcher->dispatchTyped(new ValidatePasswordPolicyEvent($password));
		$hash = $this->hasher->hash($password);

		try {
			$this->atomic(function () use ($uid, $hash): void {
				$this->directory->setPasswordHash(self::BACKEND_ID, $this->directory->assign(self::BACKEND_ID, $uid, $uid), $hash);
			}, $this->connection);
		} catch (AlreadyAssignedException) {
			return false;
		}

		$this->uidByEmail->clear();
		return true;
	}

	/**
	 * Deletes a user
	 *
	 * @param string $uid The username of the user to delete
	 */
	#[\Override]
	public function deleteUser($uid): bool {
		$entry = $this->getEntry((string)$uid);
		if ($entry === null) {
			return false;
		}

		$this->directory->unassign($entry);
		$this->uidByEmail->clear();
		return true;
	}

	/**
	 * Change the password of a user
	 */
	#[\Override]
	public function setPassword(string $uid, string $password): bool {
		$entry = $this->getEntry($uid);
		if ($entry === null) {
			return false;
		}

		$this->eventDispatcher->dispatchTyped(new ValidatePasswordPolicyEvent($password));
		$this->directory->setPasswordHash(self::BACKEND_ID, $entry, $this->hasher->hash($password));
		return true;
	}

	#[\Override]
	public function getPasswordHash(string $userId): ?string {
		$entry = $this->getEntry($userId);
		return $entry === null ? null : $this->directory->getPasswordHash(self::BACKEND_ID, $entry);
	}

	#[\Override]
	public function setPasswordHash(string $userId, string $passwordHash): bool {
		if (!$this->hasher->validate($passwordHash)) {
			throw new InvalidArgumentException();
		}

		$entry = $this->getEntry($userId);
		if ($entry === null) {
			return false;
		}

		$this->directory->setPasswordHash(self::BACKEND_ID, $entry, $passwordHash);
		return true;
	}

	/**
	 * Change the display name of a user
	 */
	#[\Override]
	public function setDisplayName(string $uid, string $displayName): bool {
		$entry = $this->getEntry($uid);
		if ($entry === null) {
			return false;
		}

		$this->directory->setDisplayName($entry, $displayName);
		return true;
	}

	/**
	 * Get display name of the user
	 *
	 * @param string $uid user ID or email address of the user
	 */
	#[\Override]
	public function getDisplayName($uid): string {
		$uid = (string)$uid;
		$displayName = $this->findEntry($uid)?->getDisplayName();
		return ($displayName === null || $displayName === '') ? $uid : $displayName;
	}

	/**
	 * Get a list of all display names and user ids.
	 *
	 * @param string $search
	 * @param int|null $limit
	 * @param int|null $offset
	 * @return array<string, string> an array of all displayNames (value) and the corresponding uids (key)
	 */
	#[\Override]
	public function getDisplayNames($search = '', $limit = null, $offset = null): array {
		if (!$this->allowListing) {
			return [];
		}

		$displayNames = [];
		foreach ($this->directory->search(self::BACKEND_ID, (string)$search, $limit, $offset) as $entry) {
			$displayNames[$entry->getLegacyUid()] = (string)$entry->getDisplayName();
		}
		return $displayNames;
	}

	/**
	 * Check if the password is correct without logging in the user
	 * returns the user id or false
	 *
	 * @return string|false
	 */
	#[\Override]
	public function checkPassword(string $loginName, string $password) {
		$entry = $this->findEntryByLoginName($loginName);
		if ($entry === null) {
			return false;
		}

		$storedHash = $this->directory->getPasswordHash(self::BACKEND_ID, $entry);
		if ($storedHash === null) {
			return false;
		}

		$newHash = '';
		if (!$this->hasher->verify($password, $storedHash, $newHash)) {
			return false;
		}
		if ($newHash !== '') {
			$this->directory->setPasswordHash(self::BACKEND_ID, $entry, $newHash);
		}
		return $entry->getLegacyUid();
	}

	/**
	 * Directory entry of the guest with the user id $uid, compared case-insensitively
	 */
	private function getEntry(string $uid): ?IDirectoryEntry {
		if (!$this->potentialGuestUserId($uid)) {
			return null;
		}

		return $this->ownEntry($this->directory->getByLegacyUid($uid));
	}

	/**
	 * Directory entry of the guest with the user id or email address $uid
	 */
	private function findEntry(string $uid): ?IDirectoryEntry {
		return $this->getEntry($uid) ?? $this->getEntryByEmail($uid);
	}

	private function findEntryByLoginName(string $loginName): ?IDirectoryEntry {
		if (!$this->potentialGuestUserId($loginName)) {
			return null;
		}

		return $this->ownEntry($this->directory->getByIdentifier($loginName)) ?? $this->getEntryByEmail($loginName);
	}

	private function getEntryByEmail(string $email): ?IDirectoryEntry {
		if (!str_contains($email, '@')) {
			return null;
		}

		$key = mb_strtolower($email);
		if (!$this->uidByEmail->hasKey($key)) {
			$this->uidByEmail[$key] = ($this->directory->getByEmail(self::BACKEND_ID, $email)[0] ?? null)?->getLegacyUid() ?? false;
		}
		$uid = $this->uidByEmail[$key];
		return $uid === false ? null : $this->getEntry($uid);
	}

	private function ownEntry(?IDirectoryEntry $entry): ?IDirectoryEntry {
		return $entry?->getBackendId() === self::BACKEND_ID ? $entry : null;
	}

	/**
	 * Get a list of all users
	 *
	 * @param string $search
	 * @param null|int $limit
	 * @param null|int $offset
	 * @return list<string> an array of all uids
	 */
	#[\Override]
	public function getUsers($search = '', $limit = null, $offset = null): array {
		$users = $this->getDisplayNames($search, $limit, $offset);
		$userIds = array_map('strval', array_keys($users));
		sort($userIds, SORT_STRING | SORT_FLAG_CASE);
		return $userIds;
	}

	/**
	 * Check if a user exists
	 *
	 * @param string $uid the user id or email address of the guest
	 */
	#[\Override]
	public function userExists($uid): bool {
		return $this->findEntry((string)$uid) !== null;
	}

	/**
	 * Get the user's home directory
	 *
	 * @return string|false
	 */
	#[\Override]
	public function getHome(string $uid) {
		$entry = $this->getEntry($uid);
		if ($entry === null) {
			return false;
		}

		return $entry->getHome() ?? $this->config->getHome($entry->getLegacyUid());
	}

	#[\Override]
	public function hasUserListings(): bool {
		return true;
	}

	/**
	 * Counts the users in the database
	 *
	 * @return int|false
	 */
	#[\Override]
	public function countUsers() {
		return $this->directory->count(self::BACKEND_ID);
	}

	/**
	 * Returns the username for the given login name in the correct casing
	 *
	 * @param string $loginName
	 * @return string|false
	 */
	public function loginName2UserName($loginName) {
		return $this->findEntryByLoginName((string)$loginName)?->getLegacyUid() ?? false;
	}

	/**
	 * Backend name to be shown in user management
	 *
	 * @return string the name of the backend to be shown
	 */
	#[\Override]
	public function getBackendName(): string {
		return 'Guests';
	}

	#[\Override]
	public function getRealUID(string $uid): string {
		$entry = $this->findEntry($uid);
		if ($entry === null) {
			throw new \RuntimeException($uid . ' does not exist');
		}

		return $entry->getLegacyUid();
	}

	/**
	 * Guard against empty IDs only. Any non-empty ID may belong to a guest and is
	 * resolved against the user directory.
	 */
	protected function potentialGuestUserId(string $userId): bool {
		return $userId !== '';
	}
}
