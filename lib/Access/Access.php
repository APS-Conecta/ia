<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Access;

use OC\Settings\AuthorizedGroupMapper;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\Escriba\Recordings;
use OCA\Ia\Reading\TextReader;
use OCA\Ia\Refused;
use OCA\Ia\Settings\Admin;
use OCA\Ia\Settings\Settings;
use OCP\Calendar\ICalendar;
use OCP\Calendar\ICalendarIsPublic;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Settings\IManager as ISettingsManager;

/**
 * What a person can open and who they are, checked live, never remembered (ia ADR 0001): a file
 * is theirs to read only while their own Files reach it, through a share or a Team folder
 * included; a calendar only while it is among their calendars; they are an Editor only while one
 * of their groups is an Editor group.
 *
 * The «Recursos Humanos» folder is the one exception: «IA» opens it, or anything in it, for nobody,
 * however they reach it, a share included (recursos-humanos ADR 0004).
 */
class Access {
	/** The «Recursos Humanos» folder's mount, as it lands in each member's Files (gestion-aio#174). */
	private const RECURSOS_HUMANOS_MOUNT = '#^/[^/]+/files/Unidades/Recursos Humanos/$#';
	private const RECURSOS_HUMANOS_REFUSED = '«IA» no lee la carpeta Recursos Humanos ni nada de lo que contiene.';
	/** Files taken from the database at a time (everyones). */
	private const PAGE = 1000;

	public function __construct(
		private IRootFolder $root,
		private IGroupManager $groups,
		private IUserManager $users,
		private Settings $settings,
		private ICalendarManager $calendars,
		private ISettingsManager $adminSettings,
		private IUserMountCache $mounts,
		private AuthorizedGroupMapper $delegations,
		private IMountManager $mountPoints,
		private IFileAccess $files,
	) {
	}

	/** @return list<string> the ids of the groups that administer «IA»: Nextcloud's admins and those Settings\Admin is delegated to */
	public function administrators(): array {
		// OCP answers this for one account only (ISettingsManager), never for the groups.
		$delegated = array_map(static fn ($group): string => $group->getGroupId(), $this->delegations->findExistingGroupsForClass(Admin::class));
		return array_values(array_unique(['admin', ...$delegated]));
	}

	/** Whether $userId administers «IA»: an admin, or a member of a group Settings\Admin is delegated to. */
	public function admin(string $userId): bool {
		return $this->opensAdministration($userId, Application::APP_ID);
	}

	/** Whether $userId may open the section $section of Nextcloud's administration, as Nextcloud itself decides it. */
	public function opensAdministration(string $userId, string $section): bool {
		$user = $this->users->get($userId);
		return $user !== null && $this->adminSettings->getAllowedAdminSettings($section, $user) !== [];
	}

	/** @return list<IUser> the group's members who can sign in now */
	public function members(string $groupId): array {
		return array_values(array_filter($this->groups->get($groupId)?->getUsers() ?? [], static fn (IUser $user): bool => $user->isEnabled()));
	}

	/**
	 * The folder or file $fileId as $userId can open it now, of the $type asked for ('folder' or
	 * 'file'), or null; a deleted account opens nothing, and nobody the «Recursos Humanos» folder.
	 */
	public function node(string $userId, int $fileId, string $type): ?Node {
		$node = $this->reached($userId, $fileId, $type);
		return $node === null || $this->inRecursosHumanos($node) ? null : $node;
	}

	/**
	 * The folder or file $fileId that $userId chooses for «IA» to read, as node() opens it.
	 *
	 * @throws Refused when it is the «Recursos Humanos» folder or in it, which they can open
	 */
	public function chosen(string $userId, int $fileId, string $type): ?Node {
		$node = $this->reached($userId, $fileId, $type);
		if ($node !== null && $this->inRecursosHumanos($node)) {
			throw new Refused(self::RECURSOS_HUMANOS_REFUSED);
		}
		return $node;
	}

	/**
	 * A Source's or an Automatic action folder's documents: a document Source itself, whatever its
	 * format; under a folder, at any depth, those of the formats «IA» reads.
	 *
	 * @return list<File>
	 */
	public function documents(?Node $node): array {
		return $node === null || $this->inRecursosHumanos($node) ? [] : ($node instanceof File ? [$node] : $this->under($node));
	}

	/**
	 * The files «IA» reads at $node: the file itself, or those under a folder at any depth; none in
	 * the «Recursos Humanos» folder, which a folder above it holds as one of its mounts.
	 *
	 * @return list<File>
	 */
	public function files(Node $node): array {
		return $this->inRecursosHumanos($node) ? [] : $this->under($node);
	}

	/** @return list<File> */
	private function under(Node $node): array {
		if ($node instanceof File) {
			return TextReader::reads($node->getName()) ? [$node] : [];
		}
		$found = [];
		foreach ($node instanceof Folder ? $node->getDirectoryListing() : [] as $child) {
			// Only a mount's root can bring the «Recursos Humanos» folder in: a folder or a share.
			$mounted = $child->getMountPoint()->getMountPoint() === $child->getPath() . '/';
			if (!$mounted || !$this->inRecursosHumanos($child)) {
				array_push($found, ...$this->under($child));
			}
		}
		return $found;
	}

	/** Whether $node is the «Recursos Humanos» folder or in it: some member's Files mount it there. */
	private function inRecursosHumanos(Node $node): bool {
		foreach ($this->mounts->getMountsForFileId($node->getId()) as $mount) {
			if (preg_match(self::RECURSOS_HUMANOS_MOUNT, $mount->getMountPoint()) === 1) {
				return true;
			}
		}
		return false;
	}

	/** The folder or file $fileId of the $type asked for, as $userId's Files reach it now, or null. */
	private function reached(string $userId, int $fileId, string $type): ?Node {
		if (!$this->users->userExists($userId)) {
			return null;
		}
		try {
			$node = $this->root->getUserFolder($userId)->getFirstNodeById($fileId);
		} catch (NotPermittedException) {
			return null;
		}
		$fits = $type === 'folder' ? $node instanceof Folder : $node instanceof File;
		return $fits && $node->isReadable() ? $node : null;
	}

	/** Whether $userId can open the folder, document or calendar $id now. */
	public function opens(string $userId, string $type, string $id): bool {
		return $type === 'calendar' ? $this->calendar($userId, $id) !== null : $this->node($userId, (int)$id, $type) !== null;
	}

	/** @return list<string> the names of the group's active members who can't open the folder, document or calendar $id now */
	public function lockedOut(string $groupId, string $type, string $id): array {
		$out = array_filter($this->members($groupId), fn (IUser $user): bool => !$this->opens($user->getUID(), $type, $id));
		return array_values(array_map(static fn (IUser $user): string => $user->getDisplayName(), $out));
	}

	/** Whether the file $fileId is still in someone's Files: one in a trash bin is gone. */
	public function exists(int $fileId): bool {
		foreach ($this->root->getById($fileId) as $node) {
			if (preg_match('#^/[^/]+/files/#', $node->getPath()) === 1) {
				return true;
			}
		}
		return false;
	}

	/** The calendar $key among $userId's calendars now, theirs or shared with them, or null. */
	public function calendar(string $userId, string $key): ?ICalendar {
		foreach ($this->calendarsOf($userId) as $calendar) {
			if ($calendar->getKey() === $key) {
				return $calendar;
			}
		}
		return null;
	}

	/**
	 * @return list<ICalendar> $userId's calendars on this server, theirs and those shared with them.
	 *                         Subscriptions and federated calendars are left out: their keys are ids from other tables, so a
	 *                         key would no longer name one calendar (ADR 0001's live check).
	 */
	public function calendarsOf(string $userId): array {
		return array_values(array_filter($this->calendars->getCalendarsForPrincipal('principals/users/' . $userId),
			static fn (ICalendar $calendar): bool => $calendar instanceof ICalendarIsPublic));
	}

	/** How a calendar is named to a person: its display name, else its URI. */
	public static function calendarName(ICalendar $calendar): string {
		return $calendar->getDisplayName() ?? $calendar->getUri();
	}

	/** @return list<string> the Editor groups $userId belongs to now: none for anyone else */
	public function editorGroups(string $userId): array {
		return array_values(array_intersect($this->settings->editorGroups(), $this->groupsOf($userId)));
	}

	/** Whether $userId may use «Escriba Virtual»: it is on, and limited to no group or to one of theirs. */
	public function escriba(string $userId): bool {
		$groups = $this->settings->escribaGroups();
		return $this->settings->escribaEnabled() && ($groups === [] || array_intersect($groups, $this->groupsOf($userId)) !== []);
	}

	/** @return list<string> the groups $userId belongs to now */
	public function groupsOf(string $userId): array {
		$user = $this->users->get($userId);
		return $user === null ? [] : array_values($this->groups->getUserGroupIds($user));
	}

	/** Where $node is in $userId's Files, from their root: «/» for the root itself. */
	public function path(string $userId, Node $node): string {
		return '/' . ltrim((string)$this->root->getUserFolder($userId)->getRelativePath($node->getPath()), '/');
	}

	/** The folder mounted at $mountPoint in $userId's Files, or null when they have none there. */
	public function mounted(string $userId, string $mountPoint): ?Folder {
		try {
			$node = $this->root->getUserFolder($userId)->get($mountPoint);
		} catch (NotFoundException|NotPermittedException) {
			return null;
		}
		return $node instanceof Folder ? $node : null;
	}

	/** The file $fileId as $userId can open it now, or null. */
	public function file(string $userId, int $fileId): ?File {
		$node = $this->node($userId, $fileId, 'file');
		return $node instanceof File ? $node : null;
	}

	/**
	 * The file $fileId as the first person whose Files hold it can open it now, for the index to read (ADR 0008), or
	 * null: one in a trash bin, an old version, one only the Recordings account has, or one in «Recursos Humanos».
	 */
	public function anyones(int $fileId): ?File {
		foreach ($this->mounts->getMountsForFileId($fileId) as $mount) {
			$userId = $mount->getUser()->getUID();
			$file = $userId === Recordings::ACCOUNT ? null : $this->file($userId, $fileId);
			if ($file !== null) {
				return $file;
			}
		}
		return null;
	}

	/** @return iterable<int, string> the name, by id, of every file in someone's Files, some more than once; whether «IA» may read it is anyones() to say */
	public function everyones(): iterable {
		foreach (iterator_to_array($this->files->getDistinctMounts(), false) as $mount) {
			if ($this->files->getByFileId($mount['overridden_root']) === null) {
				// A shared file or folder erased since, whose mount Nextcloud has not forgotten yet.
				continue;
			}
			$last = 0;
			do {
				$page = iterator_to_array($this->files->getByAncestorInStorage($mount['storage_id'], $mount['overridden_root'], $last, self::PAGE), false);
				foreach ($page as $entry) {
					$last = $entry->getId();
					yield $last => $entry->getName();
				}
			} while ($page !== []);
		}
	}

	/** @return list<int> the ids of what $userId's Files are made of now: their home, and each share and Team folder in it */
	public function roots(string $userId): array {
		$files = $this->root->getUserFolder($userId)->getPath();
		return array_map(static fn (IMountPoint $mount): int => $mount->getStorageRootId(), array_values(array_filter([$this->mountPoints->find($files), ...$this->mountPoints->findIn("$files/")])));
	}

	/** @return list<int> the id of the file $fileId and of every folder above it where it is kept: whoever reaches it has one of them among their roots() */
	public function above(int $fileId): array {
		$ids = [];
		while (($entry = $this->files->getByFileId($fileId)) !== null) {
			$ids[] = $fileId;
			$fileId = $entry->getParentId();
		}
		return $ids;
	}
}
