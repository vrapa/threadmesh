<?php

declare(strict_types=1);

namespace ThreadMesh\Dashboard\Presenters;

use RuntimeException;

final class ConversationPresenter extends MailPresenter
{
    public function actionDefault(string $id, ?string $accountId = null, ?string $folderId = null): void
    {
        try {
            $this->template->email = $this->api->email($id);
            $this->template->conversation = $this->api->mail('conversations/' . $id)['conversation'];
        } catch (RuntimeException $error) {
            $this->error($error->getMessage(), 502);
        }
        $this->template->accountId = $accountId;
        $this->template->folderId = $folderId;
    }
}
