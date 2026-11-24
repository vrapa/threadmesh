<?php

declare(strict_types=1);

namespace ThreadMesh\Mcp;

use DateTimeImmutable;
use ThreadMesh\Domain\MailFolder;
use ThreadMesh\Mail\ThreadMeshService;

final class ThreadMeshTools
{
    public function __construct(private readonly ThreadMeshService $service)
    {
    }

    /** @return array{streams:int, items:int, hasMore:bool} */
    public function syncMail(?string $accountId = null, int $batchSize = 100): array
    {
        return $this->service->sync($accountId, $batchSize);
    }

    /** @return list<array<string, mixed>> */
    public function listUnassessedEmails(int $limit = 20): array
    {
        return $this->service->unassessedEmails($limit);
    }

    /** @return array<string, mixed> */
    public function getEmail(string $emailId): array
    {
        return $this->service->email($emailId);
    }

    /** @return array{stored:true} */
    public function storeAssessment(
        string $emailId,
        string $importance,
        string $category,
        string $summary,
        bool $requiresAction,
        ?string $dueAt = null,
        ?float $amount = null,
        ?string $currency = null,
        string $recommendedAction = '',
        string $reason = '',
    ): array {
        $this->service->assess(
            $emailId,
            $importance,
            $category,
            $summary,
            $requiresAction,
            $dueAt,
            $amount,
            $currency,
            $recommendedAction,
            $reason,
        );
        return ['stored' => true];
    }

    /** @return list<array<string, mixed>> */
    public function listMailAlerts(int $limit = 50): array
    {
        return $this->service->alerts($limit);
    }

    /** @return array<string, mixed> */
    public function createReplyDraft(string $emailId, string $subject, string $bodyText): array
    {
        return $this->service->createDraft($emailId, $subject, $bodyText);
    }

    /** @return array<string, mixed> */
    public function publishDraftToImap(string $draftId, bool $confirmed): array
    {
        if (!$confirmed) {
            throw new \RuntimeException('Explicit confirmation is required before modifying IMAP.');
        }
        return $this->service->publishDraft($draftId);
    }

    /** @return list<array{id:string,displayName:string}> */
    public function listMailAccounts(): array
    {
        return $this->service->mailClient()->mailbox->accounts();
    }

    /** @return list<array<string,mixed>> */
    public function listMailFolders(string $accountId): array
    {
        return array_map(static fn (MailFolder $folder): array => $folder->response(), $this->service->mailClient()->mailbox->folders($accountId));
    }

    /** @return array{loaded:int,hasOlder:bool,hasNewer:bool} */
    public function loadMailFolder(string $accountId, string $folderId, bool $older = false): array
    {
        return $this->service->mailClient()->mailbox->loadFolder($accountId, $folderId, $older);
    }

    /** @return array{emails:list<array<string,mixed>>,nextCursor:?string,hasOlder:bool} */
    public function listMailboxMessages(?string $accountId = null, ?string $folderId = null, ?string $cursor = null, ?string $since = null): array
    {
        return $this->service->mailClient()->mailbox->list($accountId, $folderId, $cursor, $since === null ? null : new DateTimeImmutable($since));
    }

    /** @return array{accountId:string,messages:list<array<string,mixed>>} */
    public function getMailConversation(string $emailId): array
    {
        $conversation = $this->service->mailClient()->conversations->forEmail($emailId);
        return ['accountId' => $conversation->accountId, 'messages' => $conversation->messages];
    }

    /** @return array<string,mixed> */
    public function getMailDraft(string $draftId): array
    {
        return $this->service->mailClient()->drafts->get($draftId)->response();
    }

    /** @return list<array<string,mixed>> */
    public function listMailDrafts(?string $accountId = null): array
    {
        return $this->service->mailClient()->drafts->local($accountId);
    }

    /** @param list<string>|null $to
     * @param list<string>|null $cc
     * @param list<string>|null $bcc
     * @return array<string,mixed>
     */
    public function saveMailDraft(
        ?string $draftId = null,
        ?int $version = null,
        ?string $accountId = null,
        ?string $emailId = null,
        bool $replyAll = false,
        ?string $subject = null,
        ?string $bodyText = null,
        ?array $to = null,
        ?array $cc = null,
        ?array $bcc = null,
    ): array {
        $data = compact('version', 'accountId', 'emailId', 'replyAll', 'subject', 'bodyText', 'to', 'cc', 'bcc');
        return $this->service->mailClient()->drafts->save($data, $draftId)->response();
    }

    /** @return array<string,mixed> */
    public function publishMailDraft(string $draftId, int $version, bool $confirmed): array
    {
        return $this->service->mailClient()->drafts->publish($draftId, $version, $confirmed)->response();
    }

    /** @return array{status:string,messageId:string} */
    public function sendMailDraft(string $draftId, int $version, bool $confirmed): array
    {
        return $this->service->mailClient()->send->execute($draftId, $version, $confirmed);
    }

    /** @return array{status:string,messageId:string} */
    public function getMailDelivery(string $draftId): array
    {
        return $this->service->mailClient()->send->result($draftId);
    }

    /** @return array{status:string,messageId:string} */
    public function retrySentCopy(string $draftId): array
    {
        return $this->service->mailClient()->send->retryCopy($draftId);
    }

    /** @param list<string> $emailIds
     * @return list<array{id:string,status:string}>
     */
    public function trashMailSelection(array $emailIds, bool $confirmed): array
    {
        return $this->service->mailClient()->trash->execute($emailIds, $confirmed);
    }
}
