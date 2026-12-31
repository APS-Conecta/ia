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
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\Config\ICachedMountInfo;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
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
 * Two exceptions, for a folder and anything in it, however a person reaches it, a share included. «IA» opens the
 * «Recursos Humanos» folder for nobody (recursos-humanos ADR 0004). It opens a protected folder for nobody by itself, and
 * for who can open it when they ask by hand, of one file or folder: a caller that serves such an ask says $byHand, and
 * one that says nothing can't read a protected folder (ADR 0009).
 */
class Access {
	/** The «Recursos Humanos» folder's mount point, as it lands in each member's Files (gestion-aio#174). */
	public const RECURSOS_HUMANOS = 'Unidades/Recursos Humanos';
	public const RECURSOS_HUMANOS_REFUSED = '«IA» no lee la carpeta Recursos Humanos ni nada de lo que contiene.';
	/** Of what is in a protected folder; it names none, as whoever a file is shared with may not open its folder. */
	public const NOT_BY_ITSELF = '«IA» no lee esto por su cuenta.';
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
		private ISetupManager $setup,
		private ProtectedFolders $protected,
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
	 * 'file'), or null; a deleted account opens nothing, and nobody the «Recursos Humanos» folder, nor
	 * a protected one unless they ask $byHand.
	 */
	public function node(string $userId, int $fileId, string $type, bool $byHand = false): ?Node {
		$node = $this->reached($userId, $fileId, $type);
		return $node === null || $this->closed($node->getId(), $byHand) ? null : $node;
	}

	/**
	 * The folder or file $fileId that $userId chooses for «IA» to read, as node() opens it.
	 *
	 * @throws Refused when they can open it and it is, or is in, the «Recursos Humanos» folder or, unless $byHand, a protected one
	 */
	public function chosen(string $userId, int $fileId, string $type, bool $byHand = false): ?Node {
		$node = $this->reached($userId, $fileId, $type);
		if ($node !== null && $this->closed($node->getId(), $byHand)) {
			throw new Refused($this->closed($node->getId(), true) ? self::RECURSOS_HUMANOS_REFUSED : self::NOT_BY_ITSELF);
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
		return $node === null || $this->closed($node->getId()) ? [] : ($node instanceof File ? [$node] : $this->under($node));
	}

	/**
	 * The files «IA» reads at $node: the file itself, or those under a folder at any depth; none in
	 * the «Recursos Humanos» folder or a protected one, which a folder above it holds as one of its mounts.
	 *
	 * @return list<File>
	 */
	public function files(Node $node): array {
		return $this->closed($node->getId()) ? [] : $this->under($node);
	}

	/** @return list<File> */
	private function under(Node $node): array {
		if ($node instanceof File) {
			return TextReader::reads($node->getName()) ? [$node] : [];
		}
		$found = [];
		foreach ($node instanceof Folder ? $node->getDirectoryListing() : [] as $child) {
			// Only a mount's root can bring a closed folder in: a folder or a share.
			if (!self::mountsItself($child) || !$this->closed($child->getId())) {
				array_push($found, ...$this->under($child));
			}
		}
		return $found;
	}

	/** Whether $node is the root of a mount, as a team folder's or a share's. */
	private static function mountsItself(Node $node): bool {
		return $node->getMountPoint()->getMountPoint() === $node->getPath() . '/';
	}

	/** Whether the folder or file $id is a protected folder or in one: «IA» doesn't read it by itself. */
	public function isProtected(int $id): bool {
		return $this->mountedAt($id, $this->protected->all());
	}

	/**
	 * @param list<string> $folders mount points
	 * @return list<int> the ids of the team folders there, and of what is shared out of them
	 */
	public function teamFolders(array $folders): array {
		$roots = array_column(iterator_to_array($this->files->getDistinctMounts(), false), 'overridden_root');
		return array_values(array_filter($roots, fn (int $root): bool => $this->mountedAt($root, $folders)));
	}

	/** @return array<int, string> the mount point of each team folder that $userId can open now, «Recursos Humanos» and the protected ones too, by its id */
	public function teamFoldersOf(string $userId): array {
		$files = $this->root->getUserFolder($userId)->getPath() . '/';
		$folders = [];
		foreach ($this->mountPoints->findIn($files) as $mount) {
			$path = trim(substr($mount->getMountPoint(), strlen($files)), '/');
			// «group» is the type of Nextcloud's Team folders; a share of one is of another.
			if ($mount->getMountType() === 'group' && $this->mounted($userId, $path)?->isReadable()) {
				$folders[$mount->getStorageRootId()] = $path;
			}
		}
		return $folders;
	}

	/**
	 * The files in the team folder $team that $userId can open now: those that file() would open, but each folder is asked
	 * for once and not each file. One that can be read inside a subfolder that can't be isn't given, though file() opens it.
	 * Another team folder inside it has its own.
	 *
	 * @return iterable<File>
	 */
	public function filesOfTeam(string $userId, int $team): iterable {
		$folder = $this->node($userId, $team, 'folder');
		if (!$folder instanceof Folder) {
			return;
		}
		// node() says that nothing above is closed. Inside, only what somebody's Files have at such a mount point is, by a share.
		$closed = [];
		$at = $this->closedFolders();
		foreach ($this->mounts->getMountsForStorageId($folder->getMountPoint()->getNumericStorageId()) as $mount) {
			if (self::isAt($mount, $at)) {
				$closed[$mount->getRootId()] = true;
			}
		}
		yield from $this->readable($folder, $closed);
	}

	/**
	 * @param array<int, true> $closed the ids of what «IA» doesn't read
	 * @return iterable<File>
	 */
	private function readable(Folder $folder, array $closed): iterable {
		foreach ($folder->getDirectoryListing() as $child) {
			if (self::mountsItself($child) || isset($closed[$child->getId()]) || !$child->isReadable()) {
				continue;
			}
			if ($child instanceof Folder) {
				yield from $this->readable($child, $closed);
			} elseif ($child instanceof File) {
				yield $child;
			}
		}
	}

	/** Whether «IA» doesn't read the folder or file $id: ever, or by itself unless $byHand. */
	private function closed(int $id, bool $byHand = false): bool {
		return $this->mountedAt($id, $this->closedFolders($byHand));
	}

	/** @return list<string> the mount points of the team folders that «IA» doesn't read: ever, or by itself unless $byHand */
	private function closedFolders(bool $byHand = false): array {
		return [self::RECURSOS_HUMANOS, ...($byHand ? [] : $this->protected->all())];
	}

	/**
	 * Whether some member's Files have the folder or file $id at one of the mount points $folders, whole and exact, or in it.
	 *
	 * @param list<string> $folders
	 */
	private function mountedAt(int $id, array $folders): bool {
		foreach ($this->mounts->getMountsForFileId($id) as $mount) {
			if (self::isAt($mount, $folders)) {
				return true;
			}
		}
		return false;
	}

	/** @param list<string> $folders mount points */
	private static function isAt(ICachedMountInfo $mount, array $folders): bool {
		return preg_match('#^/[^/]+/files/(.+)/$#', $mount->getMountPoint(), $at) === 1 && in_array($at[1], $folders, true);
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

	/**
	 * Whether $userId uses «IA», the one check of all its routes (AccessMiddleware) and of all that leads to it: a Nextcloud
	 * admin, a member of a group of its list, or anyone while there is no list (ADR 0009).
	 */
	public function uses(string $userId): bool {
		$groups = $this->settings->iaGroups();
		return $groups === null || array_intersect(['admin', ...$groups], $this->groupsOf($userId)) !== [];
	}

	/** Whether $userId may use «Escriba Virtual»: it is on, and limited to no group or to one of theirs. */
	public function escriba(string $userId): bool {
		return $this->settings->escribaEnabled() && $this->among($userId, $this->settings->escribaGroups());
	}

	/** Whether $userId may use «Buscar en documentos», the one check of all its routes: it is on, and limited as «Escriba Virtual». */
	public function search(string $userId): bool {
		return $this->settings->searchEnabled() && $this->among($userId, $this->settings->searchGroups());
	}

	/** @param list<string> $groups the ids of the groups a section is limited to, none for everyone who uses «IA» */
	private function among(string $userId, array $groups): bool {
		return $groups === [] || array_intersect($groups, $this->groupsOf($userId)) !== [];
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

	/** The file $fileId as $userId can open it now, as node() opens it, or null. */
	public function file(string $userId, int $fileId, bool $byHand = false): ?File {
		$node = $this->node($userId, $fileId, 'file', $byHand);
		return $node instanceof File ? $node : null;
	}

	/**
	 * The file or folder $id as the first person whose Files hold it can open it now, for the index to read (ADR 0008),
	 * or null: one in a trash bin, an old version, one only the Recordings account has, or one in «Recursos Humanos» or a
	 * protected folder.
	 */
	public function anyones(int $id): ?Node {
		// A job asks for minutes, and Nextcloud remembers where each file was, what each person had and what was protected.
		$this->setup->tearDown();
		$this->mounts->clear();
		$this->protected->refresh();
		if ($this->closed($id)) {
			return null;
		}
		foreach ($this->holders($id) as $userId) {
			$node = $this->node($userId, $id, 'file') ?? $this->node($userId, $id, 'folder');
			if ($node !== null) {
				return $node;
			}
		}
		return null;
	}

	/** @return list<string> whose Files hold the file or folder $id, or its trash bin or old versions; never the Recordings account */
	private function holders(int $id): array {
		$holders = array_map(static fn (ICachedMountInfo $mount): string => $mount->getUser()->getUID(), $this->mounts->getMountsForFileId($id));
		return array_values(array_diff($holders, [Recordings::ACCOUNT]));
	}

	/**
	 * The files in someone's Files, some more than once, by their ids. Not those of «Recursos Humanos», of the protected
	 * folders nor the Recordings account's; whether somebody can open one is anyones() to say.
	 *
	 * @return iterable<int, ICacheEntry>
	 */
	public function everyones(): iterable {
		foreach (iterator_to_array($this->files->getDistinctMounts(), false) as $mount) {
			$root = $mount['overridden_root'];
			// A shared file or folder erased since, whose mount Nextcloud has not forgotten yet, has no holder.
			if ($this->holders($root) !== [] && !$this->closed($root)) {
				yield from $this->filesAt($root);
			}
		}
	}

	/** @return iterable<int, ICacheEntry> the file $id, or the files at any depth under that folder where it is kept, by their ids */
	public function filesAt(int $id): iterable {
		$at = $this->files->getByFileId($id);
		if ($at === null) {
			return;
		}
		if ($at->getMimeType() !== FileInfo::MIMETYPE_FOLDER) {
			yield $id => $at;
			return;
		}
		$last = 0;
		do {
			$page = iterator_to_array($this->files->getByAncestorInStorage($at->getStorageId(), $id, $last, self::PAGE), false);
			foreach ($page as $entry) {
				$last = $entry->getId();
				if ($entry->getMimeType() !== FileInfo::MIMETYPE_FOLDER) {
					yield $last => $entry;
				}
			}
		} while ($page !== []);
	}

	/** @return list<int> the ids of what $userId's Files are made of now: their home, and each share and Team folder in it */
	public function roots(string $userId): array {
		$files = $this->root->getUserFolder($userId)->getPath();
		return array_map(static fn (IMountPoint $mount): int => $mount->getStorageRootId(), array_values(array_filter([$this->mountPoints->find($files), ...$this->mountPoints->findIn("$files/")])));
	}

	/** @return list<int> the id of the file or folder $fileId and of every folder above it where it is kept: whoever reaches it has one of them among their roots() */
	public function above(int $fileId): array {
		$ids = [];
		while (($entry = $this->files->getByFileId($fileId)) !== null) {
			$ids[] = $fileId;
			$fileId = $entry->getParentId();
		}
		return $ids;
	}
}
