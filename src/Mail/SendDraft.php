<?php

declare(strict_types=1);

namespace ThreadMesh\Mail;

use DateTimeImmutable;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\RawMessage;
use ThreadMesh\Domain\Actor;
use ThreadMesh\Domain\Draft;
use ThreadMesh\Domain\Item;
use ThreadMesh\Domain\ItemContent;
use ThreadMesh\Domain\ItemId;
use ThreadMesh\Domain\ItemStatus;
use ThreadMesh\Domain\ItemType;
use ThreadMesh\Domain\SourceReference;
use ThreadMesh\Imap\ImapDraftWriter;
use ThreadMesh\Storage\SendRepository;
use ThreadMesh\Storage\SmtpAccountRepository;
use ThreadMesh\Storage\SqliteConnectorProvider;
use ThreadMesh\Storage\SqliteStore;
use Throwable;

final class SendDraft
{
    public function __construct(
        private readonly DraftService $drafts,
        private readonly SendRepository $operations,
        private readonly SmtpAccountRepository $smtp,
        private readonly SmtpTransport $transport,
        private readonly SqliteStore $accounts,
        private readonly SqliteConnectorProvider $imap,
        private readonly ImapDraftWriter $writer,
    ) {
    }

    /** @return array{status:string,messageId:string} */
    public function execute(string $id, int $version, bool $confirmed): array
    {
        $draft = $this->drafts->get($id);
        if (!$confirmed || $version !== $draft->version) {
            throw new RuntimeException('Confirm the current draft version before sending.');
        }
        if ($this->operations->get($id) !== null) {
            return $this->result($id);
        }
        if ($draft->status !== 'local' || !$this->accounts->get($draft->accountId)->enabled) {
            throw new RuntimeException('Only a local draft on an enabled account can be sent.');
        }
        if ($draft->to === [] && $draft->cc === [] && $draft->bcc === []) {
            throw new RuntimeException('At least one recipient is required.');
        }
        ['settings' => $settings, 'password' => $password] = $this->smtp->connection($draft->accountId);
        $messageId = bin2hex(random_bytes(16)) . '@threadmesh.local';
        $parent = $this->drafts->parent($draft);
        $from = $settings['from'];
        $folder = $settings['sentFolder'];
        $email = OutgoingMessage::compose($draft, $from, $parent, $messageId);
        $envelope = Envelope::create($email);
        $mime = $email->toString();
        $sent = $this->sentItem($draft, $parent, $from, $messageId, $folder);
        if (!$this->operations->claim($draft, $messageId, $folder, $mime)) {
            return $this->result($id);
        }
        try {
            $this->transport->send($settings, $password, new RawMessage($mime), $envelope);
        } catch (Throwable) {
            $this->operations->finish($draft, 'uncertain');
            return $this->result($id);
        }
        $serverSavesCopy = $settings['serverSavesCopy'];
        $this->operations->finish($draft, $serverSavesCopy ? 'sent' : 'copy_pending', $sent);
        return $serverSavesCopy ? $this->result($id) : $this->retryCopy($id);
    }

    /** @return array{status:string,messageId:string} */
    public function retryCopy(string $id): array
    {
        $draft = $this->drafts->get($id);
        $operation = $this->operations->get($id) ?? throw new RuntimeException('Send operation was not found.');
        if (!$this->accounts->get($draft->accountId)->enabled || !$this->operations->claimCopy($id)) {
            return $this->result($id);
        }
        try {
            $configuration = $this->imap->configuration($this->accounts->get($draft->accountId));
            $this->writer->append($configuration, $operation['sent_folder'], $operation['sent_mime'], ['\\Seen'], $operation['message_id']);
        } catch (Throwable) {
            $this->operations->transition($id, 'copying', 'copy_pending');
            return $this->result($id);
        }
        $this->operations->transition($id, 'copying', 'sent');
        return $this->result($id);
    }

    /** @return array{status:string,messageId:string} */
    public function result(string $id): array
    {
        $row = $this->operations->get($id) ?? throw new RuntimeException('Draft changed before sending or has no send operation.');
        $status = $row['status'];
        if ($status === 'sending' && $row['updated_at'] < time() - 300) {
            $status = 'uncertain';
        }
        return ['status' => $status, 'messageId' => $row['message_id']];
    }

    /** @param array<string,mixed> $parent */
    private function sentItem(Draft $draft, array $parent, string $from, string $messageId, string $folder): Item
    {
        $metadata = is_array($parent['metadata'] ?? null) ? $parent['metadata'] : [];
        $parentId = MailThreadHeaders::ids(MailThreadHeaders::field($metadata, 'messageId'))[0] ?? null;
        return new Item(
            id: new ItemId(hash('sha256', 'smtp:' . $draft->accountId . ':' . $messageId)),
            source: new SourceReference('smtp', $draft->accountId, $messageId),
            type: ItemType::Email,
            title: trim($draft->subject) !== '' ? $draft->subject : '(no subject)',
            content: new ItemContent($draft->bodyText, null),
            author: new Actor($from, $from, $from),
            status: ItemStatus::New,
            createdAt: new DateTimeImmutable(),
            recipients: array_map(static fn (string $address): Actor => new Actor($address, $address, $address), [...$draft->to, ...$draft->cc]),
            threadReferences: array_values(array_filter([$messageId, $parentId])),
            metadata: ['folder' => $folder, 'messageId' => $messageId, 'inReplyTo' => $parentId, 'to' => json_encode($draft->to, JSON_THROW_ON_ERROR), 'cc' => json_encode($draft->cc, JSON_THROW_ON_ERROR)],
        );
    }
}
