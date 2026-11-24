<?php

declare(strict_types=1);

namespace ThreadMesh\Mail;

use DateTimeImmutable;
use Symfony\Component\Mime\Email;
use ThreadMesh\Domain\Draft;

final class OutgoingMessage
{
    /** @param array<string,mixed> $parent */
    public static function compose(Draft $draft, string $from, array $parent, ?string $messageId = null): Email
    {
        $message = (new Email())
            ->from($from)
            ->subject($draft->subject)
            ->text($draft->bodyText)
            ->date($messageId === null ? new DateTimeImmutable($draft->updatedAt) : new DateTimeImmutable());
        if ($draft->to !== []) {
            $message->to(...$draft->to);
        }
        if ($draft->cc !== []) {
            $message->cc(...$draft->cc);
        }
        if ($draft->bcc !== []) {
            $message->bcc(...$draft->bcc);
        }
        $headers = $message->getHeaders();
        $headers->addIdHeader('Message-ID', $messageId ?? bin2hex(random_bytes(16)) . '@threadmesh.local');
        $metadata = is_array($parent['metadata'] ?? null) ? $parent['metadata'] : [];
        $parentId = MailThreadHeaders::ids(MailThreadHeaders::field($metadata, 'messageId'))[0] ?? null;
        if ($parentId !== null) {
            $references = MailThreadHeaders::ids(MailThreadHeaders::field($metadata, 'References'));
            if ($references === []) {
                $references = MailThreadHeaders::ids(MailThreadHeaders::field($metadata, 'inReplyTo'));
            }
            $headers->addIdHeader('In-Reply-To', $parentId);
            $headers->addIdHeader('References', array_values(array_unique([...$references, $parentId])));
        }
        return $message;
    }
}
