<?php

declare(strict_types=1);

namespace ThreadMesh\Contract;

use ThreadMesh\Domain\FolderPage;
use ThreadMesh\Domain\MailFolder;

interface MailFolderSource
{
    /** @return list<MailFolder> */
    public function mailFolders(): array;

    public function folderPage(string $folderId, ?int $uidValidity, ?int $olderBefore, ?int $newerAfter, int $limit): FolderPage;
}
