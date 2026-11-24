<?php

declare(strict_types=1);

namespace ThreadMesh\Storage;

use PDO;
use RuntimeException;

final class DraftRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{account_id:string,email_id:?string,recipients_json:?string,subject:string,body_text:string,version:int,status:string,imap_reference:?string,created_at:string,updated_at:string} */
    public function get(string $id): array
    {
        $query = $this->pdo->prepare('SELECT * FROM drafts WHERE id=?');
        $query->execute([$id]);
        /** @var array{account_id:string,email_id:?string,recipients_json:?string,subject:string,body_text:string,version:int,status:string,imap_reference:?string,created_at:string,updated_at:string}|false $row */
        $row = $query->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('Draft was not found.');
        }
        return $row;
    }

    /** @return list<string> */
    public function localIds(?string $accountId): array
    {
        $query = $this->pdo->prepare("SELECT id FROM drafts WHERE status='local' AND (:account IS NULL OR account_id=:account) ORDER BY updated_at DESC, id DESC");
        $query->execute(['account' => $accountId]);
        /** @var list<string> $ids */
        $ids = $query->fetchAll(PDO::FETCH_COLUMN);
        return $ids;
    }

    /** @param array{to:list<string>,cc:list<string>,bcc:list<string>} $recipients */
    public function save(string $id, ?int $version, string $accountId, ?string $emailId, string $subject, string $body, array $recipients): void
    {
        $now = gmdate(DATE_ATOM);
        $values = [$subject, $body, Json::encode($recipients), $now];
        if ($version === null) {
            $query = $this->pdo->prepare('INSERT INTO drafts (subject,body_text,recipients_json,updated_at,id,account_id,email_id,created_at) VALUES (?,?,?,?,?,?,?,?)');
            $query->execute([...$values, $id, $accountId, $emailId, $now]);
            return;
        }
        $query = $this->pdo->prepare("UPDATE drafts SET subject=?, body_text=?, recipients_json=?, updated_at=?, version=version+1 WHERE id=? AND version=? AND status='local'");
        $query->execute([...$values, $id, $version]);
        if ($query->rowCount() !== 1) {
            throw new RuntimeException('The draft changed in another request or is no longer editable.');
        }
    }

    public function transition(string $id, int $version, string $from, string $to, ?string $reference = null): bool
    {
        $query = $this->pdo->prepare('UPDATE drafts SET status=?, imap_reference=COALESCE(?,imap_reference), updated_at=? WHERE id=? AND version=? AND status=?');
        $query->execute([$to, $reference, gmdate(DATE_ATOM), $id, $version, $from]);
        return $query->rowCount() === 1;
    }
}
