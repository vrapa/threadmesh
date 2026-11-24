<?php

declare(strict_types=1);

namespace ThreadMesh\Mail;

use RuntimeException;
use ThreadMesh\Domain\Conversation;
use ThreadMesh\Storage\ConversationRepository;
use ThreadMesh\Storage\SqliteStore;

final class ConversationService
{
    public function __construct(private readonly SqliteStore $items, private readonly ConversationRepository $repository)
    {
    }

    public function forEmail(string $emailId): Conversation
    {
        $root = $this->items->email($emailId);
        if (($root['type'] ?? null) !== 'email' || !is_string($root['account_id'] ?? null)) {
            throw new RuntimeException('Email was not found.');
        }
        $messages = [];
        foreach ($this->repository->related($root['account_id'], $emailId) as $id) {
            $email = $this->items->email($id);
            if ($email === null) {
                continue;
            }
            $metadata = is_array($email['metadata'] ?? null) ? $email['metadata'] : [];
            $messageId = MailThreadHeaders::ids(MailThreadHeaders::field($metadata, 'messageId'))[0] ?? null;
            $key = $messageId ?? $id;
            if (!isset($messages[$key]) || $id === $emailId || ($messages[$key]['connector'] === 'smtp' && $email['connector'] === 'imap')) {
                $messages[$key] = $email;
            }
        }
        $messages = (new MailHeaderNormalizer())->emails(array_values($messages));
        return new Conversation($root['account_id'], $messages);
    }
}
