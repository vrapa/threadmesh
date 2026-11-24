<?php

declare(strict_types=1);

namespace ThreadMesh;

use ThreadMesh\Application\BackfillStream;
use ThreadMesh\Application\InitializeAccount;
use ThreadMesh\Application\SynchronizeStream;
use ThreadMesh\Mail\ThreadMeshService;
use ThreadMesh\Mail\TrashEmail;
use ThreadMesh\Storage\SecretCipher;
use ThreadMesh\Storage\SqliteConnection;
use ThreadMesh\Storage\SqliteConnectorProvider;
use ThreadMesh\Storage\SqliteStore;
use ThreadMesh\Imap\ImapDraftWriter;
use ThreadMesh\Imap\ImapTrashMover;
use ThreadMesh\Imap\TrashMover;
use ThreadMesh\Mail\BulkTrash;
use ThreadMesh\Mail\ConversationService;
use ThreadMesh\Mail\DraftService;
use ThreadMesh\Mail\MailClient;
use ThreadMesh\Mail\MailboxService;
use ThreadMesh\Mail\SendDraft;
use ThreadMesh\Mail\SymfonySmtpTransport;
use ThreadMesh\Mail\SmtpTransport;
use ThreadMesh\Storage\ConversationRepository;
use ThreadMesh\Storage\DraftRepository;
use ThreadMesh\Storage\FolderRepository;
use ThreadMesh\Storage\MailboxQuery;
use ThreadMesh\Storage\SendRepository;
use ThreadMesh\Storage\SmtpAccountRepository;

final class Bootstrap
{
    public static function create(?string $databasePath = null, ?TrashMover $trashMover = null, ?SmtpTransport $smtpTransport = null): ThreadMeshService
    {
        $path = $databasePath ?? self::databasePath();
        $connection = new SqliteConnection($path);
        $cipher = SecretCipher::fromEnvironment();
        $store = new SqliteStore($connection, $cipher);
        $connectors = new SqliteConnectorProvider($store);

        $writer = new ImapDraftWriter();
        $trash = new TrashEmail($store, $connectors, $trashMover ?? new ImapTrashMover());
        $draftRepository = new DraftRepository($connection->pdo);
        $smtp = new SmtpAccountRepository($connection->pdo, $cipher);
        $drafts = new DraftService($draftRepository, $store, $connectors, $writer, $smtp);
        $client = new MailClient(
            new MailboxService($store, $connectors, new FolderRepository($connection, $store), new MailboxQuery($connection->pdo)),
            new ConversationService($store, new ConversationRepository($connection->pdo)),
            $drafts,
            new SendDraft($drafts, new SendRepository($connection->pdo, $store, $draftRepository), $smtp, $smtpTransport ?? new SymfonySmtpTransport(), $store, $connectors, $writer),
            new BulkTrash($trash, $store),
            $smtp,
        );

        return new ThreadMeshService(
            $store,
            $connectors,
            new InitializeAccount($store, $connectors, $store, $store),
            new SynchronizeStream($store, $connectors, $store, $store, $store, $store),
            $connectors,
            $writer,
            new BackfillStream($store, $connectors, $store, $store, $store),
            $trash,
            client: $client,
        );
    }

    public static function databasePath(): string
    {
        $configured = getenv('THREADMESH_DB');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        return dirname(__DIR__) . '/var/threadmesh.sqlite';
    }
}
