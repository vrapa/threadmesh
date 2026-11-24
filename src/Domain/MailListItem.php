<?php

declare(strict_types=1);

namespace ThreadMesh\Domain;

final readonly class MailListItem
{
    /** @param array<string, mixed> $fields */
    public function __construct(public string $id, public string $date, public array $fields)
    {
    }

    public function cursor(): string
    {
        return $this->date . '|' . $this->id;
    }
}
