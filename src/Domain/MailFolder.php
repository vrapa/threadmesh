<?php

declare(strict_types=1);

namespace ThreadMesh\Domain;

final readonly class MailFolder
{
    public function __construct(
        public string $id,
        public string $displayName,
        public string $delimiter,
        public ?string $role,
        public bool $selectable,
    ) {
    }

    /** @return array{id:string,displayName:string,delimiter:string,role:?string,selectable:bool} */
    public function response(): array
    {
        return [
            'id' => $this->id, 'displayName' => $this->displayName, 'delimiter' => $this->delimiter,
            'role' => $this->role, 'selectable' => $this->selectable,
        ];
    }
}
