<?php

declare(strict_types=1);

namespace ThreadMesh\Mail;

use RuntimeException;
use ThreadMesh\Domain\Draft;
use ThreadMesh\Imap\ImapDraftWriter;
use ThreadMesh\Storage\DraftRepository;
use ThreadMesh\Storage\Json;
use ThreadMesh\Storage\SqliteConnectorProvider;
use ThreadMesh\Storage\SqliteStore;
use ThreadMesh\Storage\SmtpAccountRepository;
use Throwable;

final class DraftService
{
    public function __construct(
        private readonly DraftRepository $drafts,
        private readonly SqliteStore $accounts,
        private readonly SqliteConnectorProvider $connections,
        private readonly ImapDraftWriter $writer,
        private readonly SmtpAccountRepository $smtp,
    ) {
    }

    public function template(?string $accountId, ?string $emailId, bool $replyAll): Draft
    {
        $subject = '';
        $to = $cc = [];
        if ($emailId !== null) {
            $email = $this->accounts->email($emailId);
            if (($email['type'] ?? null) !== 'email' || !is_string($email['account_id'] ?? null)) {
                throw new RuntimeException('The source email was not found.');
            }
            $accountId = $email['account_id'];
            $subject = is_string($email['title'] ?? null) ? $email['title'] : '';
            $subject = preg_match('/^re:/i', $subject) ? $subject : 'Re: ' . $subject;
            $metadata = is_array($email['metadata'] ?? null) ? $email['metadata'] : [];
            $author = is_array($email['author'] ?? null) ? $email['author'] : [];
            $to = $this->headerAddresses($metadata, 'replyTo') ?: $this->addresses([$author['address'] ?? null], false);
            $config = $this->accounts->accountConnection($accountId)['config'];
            $smtp = $this->smtp->settings($accountId);
            $own = $this->addresses([$config['username'] ?? null, $config['emailAddress'] ?? null, $smtp['from'] ?? null], false);
            if (count($this->without($to, $own)) !== count($to)) {
                $to = $this->headerAddresses($metadata, 'to');
            }
            if ($replyAll) {
                $originalTo = $this->headerAddresses($metadata, 'to');
                $cc = [...$originalTo, ...$this->headerAddresses($metadata, 'cc')];
                if ($cc === [] && is_array($email['recipients'] ?? null)) {
                    $cc = array_map(static fn ($actor): mixed => is_array($actor) ? ($actor['address'] ?? null) : null, $email['recipients']);
                }
            }
            $to = $this->without($this->addresses($to, false), $own);
            $cc = $this->without($this->addresses($cc, false), [...$own, ...$to]);
        }
        return new Draft('', $accountId ?? '', $emailId, $subject, '', $to, $cc, [], 0, 'local', null, '', '');
    }

    public function get(string $id): Draft
    {
        $row = $this->drafts->get($id);
        $accountId = $row['account_id'];
        $emailId = is_string($row['email_id']) ? $row['email_id'] : null;
        $recipients = is_string($row['recipients_json']) ? Json::object($row['recipients_json']) : [];
        if ($recipients === [] && $emailId !== null && $this->accounts->email($emailId) !== null) {
            $defaults = $this->template($accountId, $emailId, false);
            $recipients = ['to' => $defaults->to, 'cc' => $defaults->cc];
        }
        return new Draft(
            $id, $accountId, $emailId, $row['subject'], $row['body_text'],
            $this->addresses($recipients['to'] ?? [], false), $this->addresses($recipients['cc'] ?? [], false),
            $this->addresses($recipients['bcc'] ?? [], false), $row['version'], $row['status'],
            $row['imap_reference'], $row['created_at'], $row['updated_at'],
            $this->smtp->settings($accountId)['from'] ?? null,
        );
    }

    /** @return list<array<string,mixed>> */
    public function local(?string $accountId): array
    {
        return array_map(fn (string $id): array => $this->get($id)->response(), $this->drafts->localIds($accountId));
    }

    /** @param array<string,mixed> $data */
    public function save(array $data, ?string $id = null): Draft
    {
        $current = $id === null ? null : $this->get($id);
        $emailId = $current === null && is_string($data['emailId'] ?? null) ? $data['emailId'] : $current?->emailId;
        $accountId = $current->accountId ?? (is_string($data['accountId'] ?? null) ? $data['accountId'] : null);
        $defaults = $this->template($accountId, $emailId, ($data['replyAll'] ?? false) === true);
        if ($defaults->accountId === '' || !$this->accounts->get($defaults->accountId)->enabled) {
            throw new RuntimeException('Select an enabled sending account.');
        }
        $version = $data['version'] ?? null;
        if ($current !== null && !is_int($version)) {
            throw new RuntimeException('The current draft version is required.');
        }
        $subject = $data['subject'] ?? $current->subject ?? $defaults->subject;
        $body = $data['bodyText'] ?? $current->bodyText ?? '';
        if (!is_string($subject) || preg_match('/[\x00-\x1f\x7f]/', $subject) || !is_string($body)) {
            throw new RuntimeException('Invalid subject or message body.');
        }
        $to = $this->addresses($data['to'] ?? $current->to ?? $defaults->to);
        $cc = $this->without($this->addresses($data['cc'] ?? $current->cc ?? $defaults->cc), $to);
        $bcc = $this->without($this->addresses($data['bcc'] ?? $current->bcc ?? []), [...$to, ...$cc]);
        $id ??= bin2hex(random_bytes(16));
        $this->drafts->save($id, $current === null ? null : $version, $defaults->accountId, $emailId, $subject, $body, compact('to', 'cc', 'bcc'));
        return $this->get($id);
    }

    public function publish(string $id, int $version, bool $confirmed): Draft
    {
        $draft = $this->get($id);
        if (!$confirmed || $draft->version !== $version || $draft->status !== 'local') {
            throw new RuntimeException('Confirm the current local draft before publishing.');
        }
        $account = $this->accounts->get($draft->accountId);
        if (!$account->enabled) {
            throw new RuntimeException('The mail account is disabled.');
        }
        $config = $this->connections->configuration($account);
        $folder = $this->connections->draftFolder($account);
        $accountConfig = $this->accounts->accountConnection($account->id)['config'];
        $address = $accountConfig['emailAddress'] ?? null;
        $sender = $draft->senderAddress ?? (is_string($address) ? $address : $config->username);
        $message = OutgoingMessage::compose($draft, $sender, $this->parent($draft));
        if (!$this->drafts->transition($id, $version, 'local', 'publishing')) {
            throw new RuntimeException('The draft changed in another request.');
        }
        try {
            $bcc = $message->getHeaders()->get('Bcc');
            $mime = "X-Unsent: 1\r\n" . ($bcc === null ? '' : $bcc->toString() . "\r\n") . $message->toString();
            $this->writer->append($config, $folder, $mime, ['\\Draft']);
        } catch (Throwable) {
            $this->drafts->transition($id, $version, 'publishing', 'publish_uncertain');
            throw new RuntimeException('Could not confirm the IMAP draft was saved. Check the Drafts folder.');
        }
        $this->drafts->transition($id, $version, 'publishing', 'imap_draft', 'imap:' . $folder);
        return $this->get($id);
    }

    /** @return array<string,mixed> */
    public function parent(Draft $draft): array
    {
        $email = $draft->emailId === null ? null : $this->accounts->email($draft->emailId);
        return $email ?? [];
    }

    /** @param array<mixed> $metadata
     * @return list<string>
     */
    private function headerAddresses(array $metadata, string $name): array
    {
        $field = MailThreadHeaders::field($metadata, $name) ?? '';
        $decoded = json_decode($field, true);
        if (is_array($decoded)) {
            return $this->addresses($decoded, false);
        }
        preg_match_all('/[^\s<>,;"]+@[a-z0-9.-]+/i', $field, $matches);
        return $this->addresses($matches[0], false);
    }

    /** @param list<string> $addresses
     * @param list<string> $excluded
     * @return list<string>
     */
    private function without(array $addresses, array $excluded): array
    {
        $excluded = array_map('strtolower', $excluded);
        return array_values(array_filter($addresses, static fn (string $address): bool => !in_array(strtolower($address), $excluded, true)));
    }

    /** @return list<string> */
    private function addresses(mixed $values, bool $strict = true): array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) > 100) {
            throw new RuntimeException('Recipients must be a list of at most 100 addresses.');
        }
        $result = [];
        foreach ($values as $value) {
            if (!is_string($value) || filter_var(trim($value), FILTER_VALIDATE_EMAIL) === false) {
                if ($strict) {
                    throw new RuntimeException('An email address is invalid.');
                }
                continue;
            }
            $address = trim($value);
            $result[strtolower($address)] = $address;
        }
        return array_values($result);
    }
}
