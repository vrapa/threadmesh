<?php

declare(strict_types=1);

namespace ThreadMesh\Mail;

use SensitiveParameter;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\RawMessage;
use ThreadMesh\Storage\SmtpAccountRepository;

/** @phpstan-import-type SmtpSettings from SmtpAccountRepository */
final class SymfonySmtpTransport implements SmtpTransport
{
    public function send(array $settings, #[SensitiveParameter] string $password, RawMessage $message, Envelope $envelope): void
    {
        $transport = new EsmtpTransport($settings['host'], $settings['port'], $settings['encryption'] === 'tls');
        $transport->setRequireTls(true);
        $transport->setUsername($settings['username']);
        $transport->setPassword($password);
        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(15);
        }
        $transport->send($message, $envelope);
    }
}
