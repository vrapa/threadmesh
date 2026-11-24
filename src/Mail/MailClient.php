<?php

declare(strict_types=1);

namespace ThreadMesh\Mail;

use ThreadMesh\Storage\SmtpAccountRepository;

final readonly class MailClient
{
    public function __construct(
        public MailboxService $mailbox,
        public ConversationService $conversations,
        public DraftService $drafts,
        public SendDraft $send,
        public BulkTrash $trash,
        public SmtpAccountRepository $smtp,
    ) {
    }
}
