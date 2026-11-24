<?php

declare(strict_types=1);

namespace ThreadMesh\Storage;

use PDO;
use ThreadMesh\Mail\MailThreadHeaders;

final class ConversationRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param array<string,mixed> $metadata
     * @param array<mixed> $references
     */
    public function index(string $accountId, string $emailId, array $metadata, array $references): void
    {
        $headers = [MailThreadHeaders::field($metadata, 'messageId'), MailThreadHeaders::field($metadata, 'inReplyTo'), MailThreadHeaders::field($metadata, 'References')];
        foreach ($references as $reference) {
            if (is_string($reference)) {
                $headers[] = $reference;
            }
        }
        $ids = MailThreadHeaders::ids(implode(' ', $headers));
        $this->pdo->prepare('DELETE FROM mail_thread_refs WHERE email_id=?')->execute([$emailId]);
        $insert = $this->pdo->prepare('INSERT INTO mail_thread_refs (account_id, email_id, reference) VALUES (?, ?, ?)');
        foreach ($ids as $reference) {
            $insert->execute([$accountId, $emailId, $reference]);
        }
    }

    /** @return list<string> */
    public function related(string $accountId, string $emailId): array
    {
        $query = $this->pdo->prepare(<<<'SQL'
WITH RECURSIVE related(id) AS (
    SELECT :id
    UNION
    SELECT peer.email_id FROM related
    JOIN mail_thread_refs own ON own.email_id = related.id
    JOIN mail_thread_refs peer ON peer.account_id = :account AND peer.reference = own.reference
)
SELECT i.id FROM related
JOIN items i ON i.id=related.id
WHERE NOT EXISTS (SELECT 1 FROM locally_hidden_emails h WHERE h.email_id=i.id)
  AND (i.id=:id OR (
      NOT EXISTS (SELECT 1 FROM trash_operations t WHERE t.email_id=i.id AND t.status='done')
      AND NOT EXISTS (SELECT 1 FROM imap_missing_emails m WHERE m.email_id=i.id)
  ))
ORDER BY julianday(i.source_created_at) DESC, i.id DESC
SQL);
        $query->execute(['id' => $emailId, 'account' => $accountId]);
        /** @var list<string> $ids */
        $ids = $query->fetchAll(PDO::FETCH_COLUMN);
        return $ids;
    }
}
