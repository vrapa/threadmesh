<?php

declare(strict_types=1);

namespace ThreadMesh\Dashboard\Presenters;

use Nette\Application\UI\Presenter;
use ThreadMesh\Dashboard\Model\ThreadMeshApi;

abstract class MailPresenter extends Presenter
{
    public function __construct(protected readonly ThreadMeshApi $api)
    {
        parent::__construct();
    }

    protected function token(): string
    {
        $session = $this->getSession('mail');
        $token = $session->get('csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $session->set('csrf', $token);
        }
        return $token;
    }

    protected function requirePost(): void
    {
        $token = $this->getHttpRequest()->getPost('csrf');
        if (!$this->getHttpRequest()->isMethod('POST') || !is_string($token) || !hash_equals($this->token(), $token)) {
            $this->error('Neplatný požadavek.', 403);
        }
    }

    protected function field(string $name): string
    {
        $value = $this->getHttpRequest()->getPost($name);
        return is_string($value) ? $value : '';
    }
}
