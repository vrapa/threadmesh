<?php

declare(strict_types=1);

namespace ThreadMesh\Domain;

final readonly class Draft
{
    /**
     * @param list<string> $to
     * @param list<string> $cc
     * @param list<string> $bcc
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public ?string $emailId,
        public string $subject,
        public string $bodyText,
        public array $to,
        public array $cc,
        public array $bcc,
        public int $version,
        public string $status,
        public ?string $imapReference,
        public string $createdAt,
        public string $updatedAt,
        public ?string $senderAddress = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function response(): array
    {
        return [
            'id' => $this->id,
            'accountId' => $this->accountId,
            'senderAddress' => $this->senderAddress,
            'emailId' => $this->emailId,
            'subject' => $this->subject,
            'bodyText' => $this->bodyText,
            'to' => $this->to,
            'cc' => $this->cc,
            'bcc' => $this->bcc,
            'version' => $this->version,
            'status' => $this->status,
            'imapReference' => $this->imapReference,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'email_id' => $this->emailId,
            'body_text' => $this->bodyText,
            'imap_reference' => $this->imapReference,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
