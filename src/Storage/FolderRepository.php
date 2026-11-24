<?php

declare(strict_types=1);

namespace ThreadMesh\Storage;

use PDO;
use RuntimeException;
use ThreadMesh\Domain\FolderPage;

final class FolderRepository
{
    private readonly PDO $pdo;

    public function __construct(SqliteConnection $connection, private readonly SqliteStore $items)
    {
        $this->pdo = $connection->pdo;
    }

    /** @return array{uidValidity:int,newestUid:int,olderBefore:int}|null */
    public function position(string $accountId, string $folderId): ?array
    {
        $query = $this->pdo->prepare('SELECT uid_validity, newest_uid, older_before FROM mail_folders WHERE account_id = ? AND folder_id = ?');
        $query->execute([$accountId, $folderId]);
        /** @var array{uid_validity:int,newest_uid:int,older_before:int}|false $row */
        $row = $query->fetch();
        return is_array($row) ? [
            'uidValidity' => $row['uid_validity'],
            'newestUid' => $row['newest_uid'],
            'olderBefore' => $row['older_before'],
        ] : null;
    }

    /** @param array{uidValidity:int,newestUid:int,olderBefore:int}|null $previous */
    public function savePage(string $accountId, string $folderId, ?array $previous, FolderPage $page, int $newestUid, int $olderBefore): void
    {
        $this->items->run(function () use ($accountId, $folderId, $previous, $page, $newestUid, $olderBefore): void {
            if ($this->position($accountId, $folderId) !== $previous) {
                throw new RuntimeException('Another request updated this folder. Refresh the list and try again.');
            }
            foreach ($page->items as $item) {
                $this->items->upsertBrowsed($item);
            }
            $query = $this->pdo->prepare(<<<'SQL'
INSERT INTO mail_folders (account_id, folder_id, uid_validity, newest_uid, older_before) VALUES (?, ?, ?, ?, ?)
ON CONFLICT(account_id, folder_id) DO UPDATE SET newest_uid=excluded.newest_uid, older_before=excluded.older_before
SQL);
            $query->execute([$accountId, $folderId, $page->uidValidity, $newestUid, $olderBefore]);
            if ($page->visibleUids !== null) {
                $this->reconcilePresence($accountId, $folderId, $page);
            }
        });
    }

    private function reconcilePresence(string $accountId, string $folderId, FolderPage $page): void
    {
        $scope = <<<'SQL'
i.type='email' AND i.connector='imap' AND i.account_id=:account AND json_extract(i.metadata_json, '$.folder')=:folder
AND json_extract(i.metadata_json, '$.uidValidity')=CAST(:validity AS INTEGER)
AND json_extract(i.metadata_json, '$.uid') <= CAST(:highest AS INTEGER)
SQL;
        $parameters = [
            'account' => $accountId, 'folder' => $folderId, 'validity' => $page->uidValidity,
            'highest' => $page->highestUid, 'uids' => Json::encode($page->visibleUids),
        ];
        $uidInSnapshot = "json_extract(i.metadata_json, '$.uid') IN (SELECT value FROM json_each(:uids))";
        $this->pdo->prepare("DELETE FROM imap_missing_emails WHERE email_id IN (SELECT i.id FROM items i WHERE $scope AND $uidInSnapshot)")->execute($parameters);
        $this->pdo->prepare("INSERT OR IGNORE INTO imap_missing_emails SELECT i.id FROM items i WHERE $scope AND NOT ($uidInSnapshot)")->execute($parameters);
    }
}
