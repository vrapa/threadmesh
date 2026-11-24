<?php

declare(strict_types=1);

namespace ThreadMesh\Mail;

use SensitiveParameter;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\RawMessage;
use ThreadMesh\Storage\SmtpAccountRepository;

/** @phpstan-import-type SmtpSettings from SmtpAccountRepository */
interface SmtpTransport
{
    /** @param SmtpSettings $settings */
    public function send(array $settings, #[SensitiveParameter] string $password, RawMessage $message, Envelope $envelope): void;
}
