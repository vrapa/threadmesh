<?php

declare(strict_types=1);

namespace ThreadMesh\Mail;

final class MailThreadHeaders
{
    /** @param array<mixed> $metadata */
    public static function field(array $metadata, string $name): ?string
    {
        if (is_string($metadata[$name] ?? null) && $metadata[$name] !== '') {
            return $metadata[$name];
        }
        $raw = $metadata['raw'] ?? null;
        if (!is_string($raw)) {
            return null;
        }
        $raw = preg_replace('/\r?\n[ \t]+/', ' ', $raw) ?? '';
        $name = match ($name) {
            'messageId' => 'Message-ID',
            'inReplyTo' => 'In-Reply-To',
            'replyTo' => 'Reply-To',
            default => $name,
        };
        return preg_match('/^' . preg_quote($name, '/') . ':[ \t]*([^\r\n]+)/im', $raw, $match) === 1 ? trim($match[1]) : null;
    }

    /** @return list<string> */
    public static function ids(?string $header): array
    {
        preg_match_all('/<?([a-z0-9.!#$%&\x27*+\/=?^_\x60{|}~-]+@[a-z0-9._-]+)>?/i', $header ?? '', $matches);
        return array_values(array_unique(array_map(static function (string $id): string {
            $separator = (int) strrpos($id, '@');
            return substr($id, 0, $separator) . strtolower(substr($id, $separator));
        }, $matches[1])));
    }
}
