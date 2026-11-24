<?php

declare(strict_types=1);

namespace ThreadMesh\Dashboard\Presenters;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class MailboxPresenter extends MailPresenter
{
    public function actionDefault(
        ?string $accountId = null,
        ?string $folderId = null,
        ?string $cursor = null,
        int $days = 0,
        ?string $importance = null,
        ?string $assessed = null,
        ?string $requiresAction = null,
    ): void {
        $this->template->accountId = $accountId;
        $this->template->folderId = $folderId;
        $this->template->folderLabel = $folderId;
        $this->template->cursor = $cursor;
        $this->template->csrf = $this->token();
        $this->template->trashResult = $this->getSession('mail')->get('trashResult') ?? [];
        $this->getSession('mail')->remove('trashResult');
        $this->template->filters = compact('days', 'importance', 'assessed', 'requiresAction');
        $this->template->accounts = $this->template->folders = $this->template->emails = [];
        $this->template->nextCursor = null;
        $this->template->hasOlder = false;
        try {
            $this->template->accounts = $this->api->mail('accounts')['accounts'];
            $query = array_filter(compact('accountId', 'folderId', 'cursor', 'importance', 'assessed', 'requiresAction'), static fn ($value): bool => $value !== null && $value !== '');
            if (in_array($days, [1, 7, 14, 30], true)) {
                $query['since'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->sub(new DateInterval('P' . $days . 'D'))->format(DATE_ATOM);
            }
            $page = $this->api->mail('messages', $query);
            $this->template->emails = $page['emails'];
            $this->template->nextCursor = $page['nextCursor'];
            $this->template->hasOlder = $page['hasOlder'];
            if ($accountId !== null) {
                $folders = $this->folderTree($this->api->mail('folders', compact('accountId'))['folders']);
                $this->template->folders = $folders;
                if ($folderId !== null) {
                    $this->template->folderLabel = array_column($folders, 'displayName', 'id')[$folderId] ?? $folderId;
                }
            }
        } catch (RuntimeException $error) {
            $this->flashMessage($error->getMessage(), 'danger');
        }
    }

    public function actionFolder(): void
    {
        $this->requirePost();
        $accountId = $this->field('accountId');
        $folderId = $this->field('folderId');
        try {
            $page = $this->api->mail('folder-page', method: 'POST', data: [
                'accountId' => $accountId, 'folderId' => $folderId, 'older' => $this->field('older') === '1',
            ]);
            if ($page['hasNewer']) {
                $this->flashMessage('Ve složce jsou další nové zprávy. Pokračujte tlačítkem Obnovit.', 'info');
            }
        } catch (RuntimeException $error) {
            $this->flashMessage($error->getMessage(), 'danger');
        }
        $this->redirect('Mailbox:default', ['accountId' => $accountId, 'folderId' => $folderId] + $this->redirectFilters());
    }

    public function actionTrash(): void
    {
        $this->requirePost();
        $accountId = $this->field('accountId') ?: null;
        $folderId = $this->field('folderId') ?: null;
        $ids = $this->getHttpRequest()->getPost('ids');
        try {
            $data = ['ids' => is_array($ids) ? array_values($ids) : [], 'confirmed' => $this->field('confirmed') === '1'];
            $result = $this->api->mail('trash', method: 'POST', data: $data)['results'];
            $this->getSession('mail')->set('trashResult', $result);
        } catch (RuntimeException $error) {
            $this->flashMessage($error->getMessage(), 'danger');
        }
        $this->redirect('Mailbox:default', ['accountId' => $accountId, 'folderId' => $folderId, 'cursor' => $this->field('cursor') ?: null] + $this->redirectFilters());
    }

    /** @return array<string,int|string|null> */
    private function redirectFilters(): array
    {
        return [
            'days' => (int) $this->field('days'),
            'importance' => $this->field('importance') ?: null,
            'assessed' => $this->field('assessed') ?: null,
            'requiresAction' => $this->field('requiresAction') ?: null,
        ];
    }

    /** @param list<array<string,mixed>> $folders
     * @return list<array<string,mixed>>
     */
    private function folderTree(array $folders): array
    {
        usort($folders, static fn (array $a, array $b): int => strnatcasecmp($a['id'], $b['id']));
        foreach ($folders as &$folder) {
            $folder['level'] = $folder['delimiter'] === '' ? 0 : substr_count($folder['id'], $folder['delimiter']);
        }
        return $folders;
    }
}
