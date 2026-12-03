<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Migration;

use Closure;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Psr\Log\LoggerInterface;

/**
 * Notes are kept in the database (Communicatie). From the time notes were
 * files, every project still has a notes folder ("Public Notes", "Openbare
 * notities" or "Gedeelde notities") holding an empty public-note.md, and
 * members have an empty private-note.md in their private folder; the app made
 * them again on every visit until 1.0.116. They showed in Documenten, in
 * Bestanden and in the ZIP download.
 *
 * This removes only what is empty: a notes folder whose sole content is an
 * empty note file, and empty private-note.md files. A note with text, or a
 * notes folder holding anything else, is left as it is. Removed items go to
 * the trash bin, as when a person deletes them.
 */
class Version010052Date20261203090000 extends SimpleMigrationStep {
	private const NOTES_FOLDERS = ['Public Notes', 'Openbare notities', 'Gedeelde notities', 'Private Notes'];
	private const NOTE_FILES = ['public-note.md', 'private-note.md'];

	public function __construct(
		private IDBConnection $db,
		private IRootFolder $rootFolder,
		private LoggerInterface $logger,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$folders = 0;
		$files = 0;

		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'owner_id', 'folder_id')->from('custom_projects');
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$root = $this->folderOf((string)($row['owner_id'] ?? ''), (int)($row['folder_id'] ?? 0), (int)$row['id']);
			if ($root === null) {
				continue;
			}
			foreach (self::NOTES_FOLDERS as $name) {
				$folders += $this->removeIfOnlyEmptyNote($root, $name, (int)$row['id']);
			}
		}
		$result->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->select('project_id', 'user_id', 'folder_id')->from('proj_private_folders');
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$folder = $this->folderOf((string)($row['user_id'] ?? ''), (int)($row['folder_id'] ?? 0), (int)$row['project_id']);
			if ($folder !== null) {
				$files += $this->removeIfEmptyFile($folder, 'private-note.md', (int)$row['project_id']);
			}
		}
		$result->closeCursor();

		if ($folders > 0 || $files > 0) {
			$output->info(sprintf('Removed %d empty notes folders and %d empty private note files.', $folders, $files));
		}
	}

	private function folderOf(string $userId, int $folderId, int $projectId): ?Folder {
		if ($userId === '' || $folderId <= 0) {
			return null;
		}
		try {
			$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($folderId);
			return $node instanceof Folder ? $node : null;
		} catch (\Throwable $e) {
			$this->logger->info('Notes clean-up skipped a folder of project ' . $projectId . ': ' . $e->getMessage(), ['app' => 'projectcreatoraio']);
			return null;
		}
	}

	/** A notes folder is removed only when it holds nothing but one empty note file. */
	private function removeIfOnlyEmptyNote(Folder $root, string $name, int $projectId): int {
		try {
			if (!$root->nodeExists($name)) {
				return 0;
			}
			$folder = $root->get($name);
			if (!$folder instanceof Folder || !$folder->isDeletable()) {
				return 0;
			}
			$children = $folder->getDirectoryListing();
			if (count($children) > 1) {
				return 0;
			}
			if (count($children) === 1 && !self::isEmptyNote($children[0])) {
				return 0;
			}
			$folder->delete();
			return 1;
		} catch (\Throwable $e) {
			$this->logger->info('Notes clean-up left ' . $name . ' of project ' . $projectId . ': ' . $e->getMessage(), ['app' => 'projectcreatoraio']);
			return 0;
		}
	}

	private function removeIfEmptyFile(Folder $folder, string $name, int $projectId): int {
		try {
			if (!$folder->nodeExists($name)) {
				return 0;
			}
			$file = $folder->get($name);
			if (!self::isEmptyNote($file) || !$file->isDeletable()) {
				return 0;
			}
			$file->delete();
			return 1;
		} catch (\Throwable $e) {
			$this->logger->info('Notes clean-up left ' . $name . ' of project ' . $projectId . ': ' . $e->getMessage(), ['app' => 'projectcreatoraio']);
			return 0;
		}
	}

	/** An empty (or whitespace-only) note file. */
	public static function isEmptyNote(mixed $node): bool {
		if (!$node instanceof File || !in_array($node->getName(), self::NOTE_FILES, true)) {
			return false;
		}
		if ($node->getSize() === 0) {
			return true;
		}
		if ($node->getSize() > 64) {
			return false;
		}
		$content = $node->getContent();
		return is_string($content) && trim($content) === '';
	}
}
