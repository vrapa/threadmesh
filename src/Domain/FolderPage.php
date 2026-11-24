<?php

declare(strict_types=1);

namespace ThreadMesh\Domain;

final readonly class FolderPage
{
    /**
     * @param list<Item> $items
     * @param list<int>|null $visibleUids
     */
    public function __construct(
        public int $uidValidity,
        public int $highestUid,
        public array $items,
        public bool $hasMore,
        public ?array $visibleUids = null,
    ) {
    }
}
