<?php

declare(strict_types=1);

namespace ThreadMesh\Storage;

use PDO;
use Throwable;

final class MailboxMigration
{
    public static function apply(PDO $pdo): void
    {
        if (self::version($pdo) >= 1) {
            return;
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (self::version($pdo) === 0) {
                $pdo->exec(<<<'SQL'
ALTER TABLE drafts RENAME TO legacy_drafts;
CREATE TABLE drafts (
    id TEXT PRIMARY KEY,
    email_id TEXT REFERENCES items(id) ON DELETE SET NULL,
    account_id TEXT NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
    subject TEXT NOT NULL,
    body_text TEXT NOT NULL,
    recipients_json TEXT,
    status TEXT NOT NULL DEFAULT 'local',
    imap_reference TEXT,
    version INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
INSERT INTO drafts (id, email_id, account_id, subject, body_text, status, imap_reference, created_at, updated_at)
SELECT d.id, d.email_id, i.account_id, d.subject, d.body_text, d.status, d.imap_reference, d.created_at, d.updated_at
FROM legacy_drafts d JOIN items i ON i.id = d.email_id;
DROP TABLE legacy_drafts;
CREATE INDEX drafts_email ON drafts(email_id);
CREATE TABLE mail_thread_refs (
    account_id TEXT NOT NULL,
    email_id TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    reference TEXT NOT NULL,
    PRIMARY KEY (email_id, reference)
);
CREATE INDEX mail_thread_lookup ON mail_thread_refs(account_id, reference, email_id);
CREATE TABLE mail_folders (
    account_id TEXT NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
    folder_id TEXT NOT NULL,
    uid_validity INTEGER NOT NULL,
    newest_uid INTEGER NOT NULL,
    older_before INTEGER NOT NULL,
    PRIMARY KEY (account_id, folder_id)
);
CREATE TABLE imap_missing_emails (
    email_id TEXT PRIMARY KEY REFERENCES items(id) ON DELETE CASCADE
);
CREATE TABLE browsed_emails (
    email_id TEXT PRIMARY KEY REFERENCES items(id) ON DELETE CASCADE
);
CREATE TABLE smtp_accounts (
    account_id TEXT PRIMARY KEY REFERENCES accounts(id) ON DELETE CASCADE,
    config_json TEXT NOT NULL,
    encrypted_secret TEXT NOT NULL
);
CREATE TABLE send_operations (
    draft_id TEXT PRIMARY KEY REFERENCES drafts(id) ON DELETE CASCADE,
    version INTEGER NOT NULL,
    message_id TEXT NOT NULL UNIQUE,
    status TEXT NOT NULL,
    sent_folder TEXT NOT NULL,
    sent_mime TEXT NOT NULL,
    updated_at INTEGER NOT NULL
);
CREATE INDEX mailbox_folder_page ON items(account_id, json_extract(metadata_json, '$.folder'), julianday(source_created_at) DESC, id DESC)
WHERE type = 'email';
CREATE INDEX mailbox_page ON items(julianday(source_created_at) DESC, id DESC) WHERE type = 'email';
PRAGMA user_version = 1;
SQL);
                $index = new ConversationRepository($pdo);
                $rows = $pdo->prepare("SELECT id, account_id, metadata_json, thread_refs_json FROM items WHERE type='email'");
                $rows->execute();
                while (($row = $rows->fetch()) !== false) {
                    /** @var array{id:string,account_id:string,metadata_json:string,thread_refs_json:string} $row */
                    $index->index($row['account_id'], $row['id'], Json::object($row['metadata_json']), (array) json_decode($row['thread_refs_json'], true, 64, JSON_THROW_ON_ERROR));
                }
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    private static function version(PDO $pdo): int
    {
        $query = $pdo->prepare('PRAGMA user_version');
        $query->execute();
        $version = $query->fetchColumn();
        if (!is_int($version)) {
            throw new \RuntimeException('Could not determine the SQLite schema version.');
        }
        return $version;
    }
}
