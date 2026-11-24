<?php

declare(strict_types=1);

namespace ThreadMesh\Storage;

use PDO;
use RuntimeException;
use SensitiveParameter;

/** @phpstan-type SmtpSettings array{host:string,port:int,encryption:string,from:string,username:string,sentFolder:string,serverSavesCopy:bool} */
final class SmtpAccountRepository
{
    public function __construct(private readonly PDO $pdo, private readonly SecretCipher $cipher)
    {
    }

    /** @param array<string,mixed> $settings */
    public function configure(string $accountId, array $settings, #[SensitiveParameter] string $password): void
    {
        $host = $settings['host'] ?? null;
        $port = $settings['port'] ?? 587;
        $encryption = $settings['encryption'] ?? 'starttls';
        $from = $settings['from'] ?? null;
        $username = $settings['username'] ?? null;
        $sentFolder = $settings['sentFolder'] ?? null;
        $serverSavesCopy = $settings['serverSavesCopy'] ?? false;
        if (!is_string($host) || !preg_match('/^[a-z0-9.-]+$/iD', $host)
            || !is_int($port) || $port < 1 || $port > 65535
            || !in_array($encryption, ['tls', 'starttls'], true)
            || !is_string($from) || filter_var($from, FILTER_VALIDATE_EMAIL) === false
            || !is_string($username) || trim($username) === '' || $password === ''
            || !is_string($sentFolder) || trim($sentFolder) === '' || preg_match('/[\x00-\x1f]/', $sentFolder)
            || !is_bool($serverSavesCopy)) {
            throw new RuntimeException('Invalid SMTP configuration. Host, sender, credentials and Sent folder are required.');
        }
        $config = Json::encode(compact('host', 'port', 'encryption', 'from', 'username', 'sentFolder', 'serverSavesCopy'));
        $query = $this->pdo->prepare(<<<'SQL'
INSERT INTO smtp_accounts (account_id, config_json, encrypted_secret) VALUES (?, ?, ?)
ON CONFLICT(account_id) DO UPDATE SET config_json=excluded.config_json, encrypted_secret=excluded.encrypted_secret
SQL);
        $query->execute([$accountId, $config, $this->cipher->encrypt($password, 'smtp:' . $accountId)]);
    }

    /** @return SmtpSettings|null */
    public function settings(string $accountId): ?array
    {
        $row = $this->row($accountId);
        return $row === null ? null : $this->decodeSettings($row['config_json']);
    }

    /** @return array{settings:SmtpSettings,password:string} */
    public function connection(string $accountId): array
    {
        $row = $this->row($accountId) ?? throw new RuntimeException('SMTP is not configured for this account.');
        return [
            'settings' => $this->decodeSettings($row['config_json']),
            'password' => $this->cipher->decrypt($row['encrypted_secret'], 'smtp:' . $accountId),
        ];
    }

    /** @return SmtpSettings */
    private function decodeSettings(string $config): array
    {
        /** @var SmtpSettings $settings */
        $settings = Json::object($config);
        return $settings;
    }

    /** @return array{config_json:string,encrypted_secret:string}|null */
    private function row(string $accountId): ?array
    {
        $query = $this->pdo->prepare('SELECT config_json, encrypted_secret FROM smtp_accounts WHERE account_id=?');
        $query->execute([$accountId]);
        /** @var array{config_json:string,encrypted_secret:string}|false $row */
        $row = $query->fetch();
        return is_array($row) ? $row : null;
    }
}
