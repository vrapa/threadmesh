<?php

declare(strict_types=1);

namespace ThreadMesh\Dashboard\Presenters;

use RuntimeException;

final class ComposePresenter extends MailPresenter
{
    public function actionDefault(?string $id = null, ?string $accountId = null, ?string $emailId = null, bool $replyAll = false, bool $edit = false): void
    {
        try {
            $query = array_filter(compact('accountId', 'emailId', 'replyAll'), static fn ($value): bool => $value !== null);
            $draft = $id === null ? $this->api->mail('draft-template', $query)['draft'] : $this->api->mail('drafts/' . $id)['draft'];
            $this->template->accounts = array_column($this->api->mail('accounts')['accounts'], 'displayName', 'id');
            $this->template->editing = $id === null || ($edit && $draft['status'] === 'local');
            $this->template->draft = $draft;
            $this->template->csrf = $this->token();
        } catch (RuntimeException $error) {
            $this->error($error->getMessage(), 502);
        }
    }

    public function actionListing(?string $accountId = null): void
    {
        try {
            $this->template->drafts = $this->api->mail('drafts', $accountId === null ? [] : compact('accountId'))['drafts'];
        } catch (RuntimeException $error) {
            $this->error($error->getMessage(), 502);
        }
        $this->template->accountId = $accountId;
    }

    public function actionSave(): void
    {
        $this->requirePost();
        $id = $this->field('id');
        if ($id !== '' && preg_match('/^[a-f0-9]+$/D', $id) !== 1) {
            $this->error('Neplatné ID konceptu.', 400);
        }
        $data = [
            'accountId' => $this->field('accountId'),
            'emailId' => $this->field('emailId') ?: null,
            'version' => (int) $this->field('version'),
            'subject' => $this->field('subject'),
            'bodyText' => $this->field('bodyText'),
        ];
        foreach (['to', 'cc', 'bcc'] as $field) {
            $data[$field] = preg_split('/[\s,;]+/', trim($this->field($field)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        try {
            $draft = $id === ''
                ? $this->api->mail('drafts', method: 'POST', data: $data)['draft']
                : $this->api->mail('drafts/' . $id, method: 'PUT', data: $data)['draft'];
        } catch (RuntimeException $error) {
            $this->flashMessage($error->getMessage(), 'danger');
            $this->template->accounts = array_column($this->api->mail('accounts')['accounts'], 'displayName', 'id');
            $this->template->editing = true;
            $this->template->draft = ['id' => $id, 'status' => 'local'] + $data;
            $this->template->csrf = $this->token();
            $this->setView('default');
            return;
        }
        $this->redirect('Compose:default', ['id' => $draft['id']]);
    }

    public function actionSubmit(string $id): void
    {
        $this->requirePost();
        $operation = $this->field('operation');
        if (!in_array($operation, ['send', 'publish', 'sent-copy'], true)) {
            $this->error('Neplatná akce.', 400);
        }
        try {
            $this->api->mail('drafts/' . $id . '/' . $operation, method: 'POST', data: [
                'version' => (int) $this->field('version'), 'confirmed' => $this->field('confirmed') === '1',
            ]);
        } catch (RuntimeException $error) {
            $this->flashMessage($error->getMessage(), 'danger');
            $this->redirect('Compose:default', ['id' => $id]);
        }
        $this->redirect($operation === 'publish' ? 'Compose:default' : 'Compose:delivery', ['id' => $id]);
    }

    public function actionDelivery(string $id): void
    {
        try {
            $this->template->delivery = $this->api->mail('drafts/' . $id . '/delivery');
            $this->template->draft = $this->api->mail('drafts/' . $id)['draft'];
        } catch (RuntimeException $error) {
            $this->error($error->getMessage(), 502);
        }
        $this->template->csrf = $this->token();
    }
}
