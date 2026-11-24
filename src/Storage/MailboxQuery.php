<?php

declare(strict_types=1);

namespace ThreadMesh\Storage;

use DateTimeImmutable;
use PDO;
use RuntimeException;

final class MailboxQuery
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param list<string> $importance
     * @return list<array<string, mixed>>
     */
    public function mailboxEmails(
        ?DateTimeImmutable $since,
        ?DateTimeImmutable $until = null,
        ?string $accountId = null,
        array $importance = [],
        ?bool $assessed = null,
        ?bool $requiresAction = null,
        int $limit = 100,
        ?string $folderId = null,
        ?string $before = null,
        bool $browsing = false,
    ): array {
        $where = ["i.type = 'email'"];
        $parameters = ['limit' => $limit];
        if ($folderId === null) {
            $where[] = self::activeEmailSql();
        } else {
            $where[] = "json_extract(i.metadata_json, '$.folder') = :folder_id";
            $where[] = "NOT EXISTS (SELECT 1 FROM locally_hidden_emails h WHERE h.email_id=i.id)";
            $where[] = "NOT EXISTS (SELECT 1 FROM trash_operations t WHERE t.email_id=i.id AND t.status='done')";
            $parameters['folder_id'] = $folderId;
        }
        if ($browsing) {
            $where[] = 'account.enabled=1';
            $where[] = 'NOT EXISTS (SELECT 1 FROM imap_missing_emails m WHERE m.email_id=i.id)';
            $where[] = <<<'SQL'
(i.connector <> 'smtp' OR NOT EXISTS (
    SELECT 1 FROM items copy WHERE copy.account_id=i.account_id AND copy.connector='imap'
      AND json_extract(copy.metadata_json, '$.folder')=json_extract(i.metadata_json, '$.folder')
      AND trim(json_extract(copy.metadata_json, '$.messageId'), '<>')=i.external_id
))
SQL;
        }
        if ($since !== null) {
            $where[] = 'julianday(i.source_created_at) >= julianday(:since)';
            $parameters['since'] = $since->format(DATE_ATOM);
        }
        if ($before !== null) {
            $cursor = explode('|', $before, 2);
            if (count($cursor) !== 2 || preg_match('/^[a-f0-9]{64}$/D', $cursor[1]) !== 1) {
                throw new RuntimeException('Invalid mailbox page cursor.');
            }
            $date = DateTimeImmutable::createFromFormat(DATE_ATOM, $cursor[0]);
            if ($date === false || $date->format(DATE_ATOM) !== $cursor[0]) {
                throw new RuntimeException('Invalid mailbox page date.');
            }
            $where[] = '(julianday(i.source_created_at), i.id) < (julianday(:before_date), :before_id)';
            $parameters['before_date'] = $cursor[0];
            $parameters['before_id'] = $cursor[1];
        }
        if ($until !== null) {
            $where[] = 'julianday(i.source_created_at) < julianday(:until)';
            $parameters['until'] = $until->format(DATE_ATOM);
        }
        if ($accountId !== null) {
            $where[] = 'i.account_id = :account_id';
            $parameters['account_id'] = $accountId;
        }
        if ($importance !== []) {
            $placeholders = [];
            foreach ($importance as $index => $value) {
                $parameter = 'importance_' . $index;
                $placeholders[] = ':' . $parameter;
                $parameters[$parameter] = $value;
            }
            $where[] = 'a.importance IN (' . implode(', ', $placeholders) . ')';
        }
        if ($assessed !== null) {
            $where[] = $assessed ? 'a.email_id IS NOT NULL' : 'a.email_id IS NULL';
        }
        if ($requiresAction !== null) {
            $where[] = 'a.requires_action = :requires_action';
            $parameters['requires_action'] = $requiresAction ? 1 : 0;
        }

        // Use the index that matches the page order so SQLite can stop at LIMIT.
        $source = 'items i';
        if ($browsing) {
            $source .= ' INDEXED BY ' . ($folderId === null ? 'mailbox_page' : 'mailbox_folder_page');
        }
        $sql = <<<'SQL'
SELECT i.id, i.connector, i.account_id, json_extract(i.metadata_json, '$.folder') AS folder_id, i.title, i.status, i.author_json, i.recipients_json, i.source_created_at,
       a.importance, a.category, a.summary, a.requires_action, a.due_at,
       a.amount, a.currency, a.recommended_action, a.reason, a.assessed_at,
       CASE WHEN a.email_id IS NULL THEN 0 ELSE 1 END AS assessed
FROM %s
JOIN accounts account ON account.id = i.account_id
LEFT JOIN assessments a ON a.email_id = i.id
SQL;
        $rows = $this->fetchAll(
            sprintf($sql, $source) . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY julianday(i.source_created_at) DESC, i.id DESC LIMIT :limit',
            $parameters,
        );
        foreach ($rows as &$row) {
            $author = $row['author_json'] ?? null;
            $row['author'] = is_string($author) ? json_decode($author, true) : null;
            unset($row['author_json']);
            $recipients = $row['recipients_json'] ?? null;
            $row['recipients'] = is_string($recipients) ? json_decode($recipients, true) : [];
            unset($row['recipients_json']);
            $row['assessed'] = (bool) ($row['assessed'] ?? false);
            if ($row['requires_action'] !== null) {
                $row['requires_action'] = (bool) $row['requires_action'];
            }
        }
        unset($row);
        return $rows;
    }

    public static function activeEmailSql(): string
    {
        return <<<'SQL'
NOT EXISTS (SELECT 1 FROM trash_operations t WHERE t.email_id = i.id AND t.status = 'done')
AND NOT EXISTS (SELECT 1 FROM locally_hidden_emails h WHERE h.email_id = i.id)
AND (json_extract(account.config_json, '$.trashFolder') IS NULL
     OR json_extract(i.metadata_json, '$.folder') <> json_extract(account.config_json, '$.trashFolder'))
AND NOT EXISTS (
    SELECT 1 FROM trash_operations t
    CROSS JOIN items original ON original.id = t.email_id
    WHERE original.account_id = i.account_id AND t.status = 'done'
      AND t.trash_folder = json_extract(i.metadata_json, '$.folder')
)
SQL;
    }

    /** @param array<string, scalar|null> $parameters
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $sql, array $parameters): array
    {
        $query = $this->pdo->prepare($sql);
        foreach ($parameters as $key => $value) {
            $query->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $query->execute();
        /** @var list<array<string, mixed>> $rows */
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }
}
