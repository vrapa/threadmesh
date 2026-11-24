<?php

declare(strict_types=1);

namespace ThreadMesh\Domain;

final readonly class Conversation
{
    /** @param list<array<string,mixed>> $messages */
    public function __construct(public string $accountId, public array $messages)
    {
    }
}
