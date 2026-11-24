<?php

declare(strict_types=1);

namespace ThreadMesh\Storage;

use PDO;
use RuntimeException;
use ThreadMesh\Domain\Draft;

final class SendRepository
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SqliteStore $transactions,
        private readonly DraftRepository $drafts,
    ) {
    }

    /** @return array{version:int,message_id:string,status:string,sent_folder:string,sent_mime:string,updated_at:int}|null */
    public function get(string $id): ?array
    {
        $query = $this->pdo->prepare('SELECT version, message_id, status, sent_folder, sent_mime, updated_at FROM send_operations WHERE draft_id=?');
        $query->execute([$id]);
        /** @var array{version:int,message_id:string,status:string,sent_folder:string,sent_mime:string,updated_at:int}|false $row */
        $row = $query->fetch();
        return $row === false ? null : $row;
    }

    public function claim(Draft $draft, string $messageId, string $folder, string $mime): bool
    {
        return $this->transactions->run(function () use ($draft, $messageId, $folder, $mime): bool {
            if (!$this->drafts->transition($draft->id, $draft->version, 'local', 'sending')) {
                return false;
            }
            $query = $this->pdo->prepare("INSERT INTO send_operations VALUES (?, ?, ?, 'sending', ?, ?, ?)");
            $query->execute([$draft->id, $draft->version, $messageId, $folder, $mime, time()]);
            return true;
        });
    }

    public function finish(Draft $draft, string $status, ?\ThreadMesh\Domain\Item $sent = null): void
    {
        $this->transactions->run(function () use ($draft, $status, $sent): void {
            if (!$this->transition($draft->id, 'sending', $status)
                || !$this->drafts->transition($draft->id, $draft->version, 'sending', $status === 'uncertain' ? 'send_uncertain' : 'sent')) {
                throw new RuntimeException('Could not record the SMTP result.');
            }
            if ($sent !== null) {
                $this->transactions->upsert($sent);
            }
        });
    }

    public function transition(string $id, string $from, string $to): bool
    {
        $query = $this->pdo->prepare("UPDATE send_operations SET status=?,updated_at=?,sent_mime=CASE WHEN ?='sent' THEN '' ELSE sent_mime END WHERE draft_id=? AND status=?");
        $query->execute([$to, time(), $to, $id, $from]);
        return $query->rowCount() === 1;
    }

    public function claimCopy(string $id): bool
    {
        $query = $this->pdo->prepare("UPDATE send_operations SET status='copying',updated_at=? WHERE draft_id=? AND (status='copy_pending' OR (status='copying' AND updated_at<?))");
        $query->execute([time(), $id, time() - 300]);
        return $query->rowCount() === 1;
    }
}
