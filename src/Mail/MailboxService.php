<?php

declare(strict_types=1);

namespace ThreadMesh\Mail;

use DateTimeImmutable;
use RuntimeException;
use ThreadMesh\Contract\ConnectorProvider;
use ThreadMesh\Contract\MailFolderSource;
use ThreadMesh\Domain\Item;
use ThreadMesh\Domain\MailFolder;
use ThreadMesh\Domain\MailListItem;
use ThreadMesh\Imap\Cursor\ImapCursorCodec;
use ThreadMesh\Storage\FolderRepository;
use ThreadMesh\Storage\MailboxQuery;
use ThreadMesh\Storage\SqliteStore;

final class MailboxService
{
    public function __construct(
        private readonly SqliteStore $accounts,
        private readonly ConnectorProvider $connectors,
        private readonly FolderRepository $folders,
        private readonly MailboxQuery $query,
    ) {
    }

    /** @return list<array{id:string,displayName:string}> */
    public function accounts(): array
    {
        $result = [];
        foreach ($this->accounts->accounts() as $account) {
            if ($account['enabled'] && is_string($account['id']) && is_string($account['display_name'])) {
                $result[] = ['id' => $account['id'], 'displayName' => $account['display_name']];
            }
        }
        return $result;
    }

    /** @return list<MailFolder> */
    public function folders(string $accountId): array
    {
        return $this->source($accountId)->mailFolders();
    }

    /** @param list<string> $importance
     * @return array{emails:list<array<string,mixed>>,nextCursor:?string,hasOlder:bool}
     */
    public function list(
        ?string $accountId = null,
        ?string $folderId = null,
        ?string $cursor = null,
        ?DateTimeImmutable $since = null,
        array $importance = [],
        ?bool $assessed = null,
        ?bool $requiresAction = null,
    ): array {
        if ($folderId !== null && $accountId === null) {
            throw new RuntimeException('A folder must be selected together with its account.');
        }
        foreach ($importance as $value) {
            if (!in_array($value, ['low', 'normal', 'high', 'critical'], true)) {
                throw new RuntimeException('Invalid importance filter.');
            }
        }
        $rows = (new MailHeaderNormalizer())->emails($this->query->mailboxEmails(
            $since, null, $accountId, $importance, $assessed, $requiresAction, 51, $folderId, $cursor, true,
        ));
        $hasMore = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        $items = [];
        foreach ($rows as $row) {
            if (!is_string($row['id']) || !is_string($row['source_created_at'])) {
                throw new RuntimeException('Stored mailbox identity or date is invalid.');
            }
            $items[] = new MailListItem($row['id'], $row['source_created_at'], $row);
        }
        $next = $hasMore ? $items[49]->cursor() : null;
        $position = $accountId !== null && $folderId !== null ? $this->folders->position($accountId, $folderId) : null;
        return ['emails' => array_map(static fn (MailListItem $item): array => $item->fields, $items), 'nextCursor' => $next, 'hasOlder' => ($position['olderBefore'] ?? 0) > 0];
    }

    /** @return array{loaded:int,hasOlder:bool,hasNewer:bool} */
    public function loadFolder(string $accountId, string $folderId, bool $older = false): array
    {
        $source = $this->source($accountId);
        $previous = $this->folders->position($accountId, $folderId);
        if ($older && ($previous['olderBefore'] ?? 0) === 0) {
            return ['loaded' => 0, 'hasOlder' => false, 'hasNewer' => false];
        }
        $liveCursor = $this->accounts->load($accountId, $folderId);
        $liveValidity = $liveCursor === null ? null : (new ImapCursorCodec())->decode($liveCursor)->uidValidity;
        if ($previous !== null && $liveValidity !== null && $previous['uidValidity'] !== $liveValidity) {
            throw new RuntimeException('IMAP UIDVALIDITY differs between browsing and synchronization. Review this folder.');
        }
        $page = $source->folderPage(
            $folderId,
            $previous['uidValidity'] ?? $liveValidity,
            $older ? $previous['olderBefore'] : null,
            $older ? null : ($previous['newestUid'] ?? null),
            50,
        );
        $uids = array_map(static fn (Item $item): int => (int) ($item->metadata['uid'] ?? 0), $page->items);
        $olderBefore = $previous['olderBefore'] ?? 0;
        $newestUid = $previous['newestUid'] ?? $page->highestUid;
        if ($older || $previous === null) {
            $olderBefore = $page->hasMore && $uids !== [] ? min($uids) : 0;
        } else {
            $newestUid = $page->hasMore && $uids !== [] ? max($uids) : max($newestUid, $page->highestUid);
        }
        $this->folders->savePage($accountId, $folderId, $previous, $page, $newestUid, $olderBefore);
        return ['loaded' => count($uids), 'hasOlder' => $olderBefore > 0, 'hasNewer' => !$older && $previous !== null && $page->hasMore];
    }

    private function source(string $accountId): MailFolderSource
    {
        $account = $this->accounts->get($accountId);
        if (!$account->enabled) {
            throw new RuntimeException('The mail account is disabled.');
        }
        $source = $this->connectors->forAccount($account);
        if (!$source instanceof MailFolderSource) {
            throw new RuntimeException('This connector does not support mail folders.');
        }
        return $source;
    }
}
