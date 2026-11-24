<?php

declare(strict_types=1);

namespace ThreadMesh\Tests\Api;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\RawMessage;
use ThreadMesh\Api\Kernel;
use ThreadMesh\Bootstrap;
use ThreadMesh\Domain\Actor;
use ThreadMesh\Domain\Item;
use ThreadMesh\Domain\ItemContent;
use ThreadMesh\Domain\ItemId;
use ThreadMesh\Domain\ItemStatus;
use ThreadMesh\Domain\ItemType;
use ThreadMesh\Domain\SourceReference;
use ThreadMesh\Mail\SmtpTransport;
use ThreadMesh\Mcp\ThreadMeshTools;
use ThreadMesh\Storage\SecretCipher;
use ThreadMesh\Storage\SqliteConnection;
use ThreadMesh\Storage\SqliteStore;

final class MailClientKernelTest extends TestCase
{
    private string $path;
    private Kernel $kernel;
    private ThreadMeshTools $mcp;
    private SqliteStore $store;
    private FixtureSmtpTransport $smtp;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/threadmesh-mail-client-' . bin2hex(random_bytes(8)) . '.sqlite';
        putenv('THREADMESH_MASTER_KEY=' . base64_encode(random_bytes(32)));
        $this->smtp = new FixtureSmtpTransport();
        $service = Bootstrap::create($this->path, smtpTransport: $this->smtp);
        $this->kernel = new Kernel($service, 'test-token');
        $this->mcp = new ThreadMeshTools($service);
        $this->store = new SqliteStore(new SqliteConnection($this->path), SecretCipher::fromEnvironment());
        foreach (['primary', 'secondary'] as $id) {
            $service->configureAccount($id, $id, ['host' => 'imap.example.test', 'username' => 'me@example.test'], 'fixture-test-imap-password');
        }
        $service->mailClient()->smtp->configure('primary', [
            'host' => 'smtp.example.test', 'username' => 'me@example.test', 'from' => 'me@example.test',
            'sentFolder' => 'Sent', 'serverSavesCopy' => true,
        ], 'fixture-test-smtp-password');
    }

    protected function tearDown(): void
    {
        unset($this->store, $this->kernel, $this->mcp);
        putenv('THREADMESH_MASTER_KEY');
        foreach ([$this->path, $this->path . '-shm', $this->path . '-wal'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testReplyUsesHeadersAndSendsOnlyOnceAcrossApiAndMcp(): void
    {
        $original = $this->storeEmail('primary', 'INBOX', 1, 'original@example.test');
        $this->storeEmail('primary', 'Archive', 2, 'original@example.test');
        $this->storeEmail('secondary', 'INBOX', 1, 'original@example.test');

        $draft = $this->post('drafts', [
            'emailId' => $original, 'replyAll' => true, 'bodyText' => 'Reply text', 'bcc' => ['hidden@example.test'],
        ], 201)['draft'];
        self::assertIsArray($draft);
        self::assertIsString($draft['id']);
        self::assertSame(['replies@example.test'], $draft['to']);
        self::assertSame(['colleague@example.test'], $draft['cc']);
        self::assertSame('Re: Budget', $draft['subject']);

        $id = $draft['id'];
        $this->post('drafts/' . $id . '/send', ['version' => 1, 'confirmed' => false], 400);
        $this->post('drafts/' . $id . '/send', ['version' => 2, 'confirmed' => true], 400);
        self::assertSame(0, $this->smtp->calls);
        $sent = $this->mcp->sendMailDraft($id, 1, true);
        self::assertSame('sent', $sent['status']);
        self::assertSame($sent, $this->post('drafts/' . $id . '/send', ['version' => 1, 'confirmed' => true], 200));
        self::assertSame(1, $this->smtp->calls);
        self::assertContains('hidden@example.test', $this->smtp->addresses);
        self::assertStringNotContainsString('hidden@example.test', $this->smtp->mime);
        self::assertStringContainsString('In-Reply-To: <original@example.test>', $this->smtp->mime);

        $conversation = $this->mcp->getMailConversation($original);
        self::assertCount(2, $conversation['messages']);
        self::assertSame('Reply text', $conversation['messages'][0]['text_body']);
        self::assertSame($original, $conversation['messages'][1]['id']);
    }

    public function testUncertainSmtpResultPreventsRetryFromEitherEntryPoint(): void
    {
        $draft = $this->mcp->saveMailDraft(accountId: 'primary', bodyText: 'Test', bcc: ['hidden@example.test']);
        self::assertIsString($draft['id']);
        $this->smtp->fail = true;
        $result = $this->mcp->sendMailDraft($draft['id'], 1, true);
        self::assertSame('uncertain', $result['status']);
        self::assertSame($result, $this->mcp->retrySentCopy($draft['id']));
        self::assertSame($result, $this->post('drafts/' . $draft['id'] . '/send', ['version' => 1, 'confirmed' => true], 200));
        self::assertSame(1, $this->smtp->calls);
    }

    public function testFolderFilteringAndStablePaginationAtEqualDates(): void
    {
        for ($uid = 1; $uid <= 51; ++$uid) {
            $this->storeEmail('primary', 'Archive', $uid, "archive-$uid@example.test");
        }
        $this->storeEmail('secondary', 'Archive', 1, 'other@example.test');
        $page = $this->mcp->listMailboxMessages('primary', 'Archive');
        self::assertCount(50, $page['emails']);
        self::assertNotNull($page['nextCursor']);
        $last = $this->mcp->listMailboxMessages('primary', 'Archive', $page['nextCursor']);
        self::assertCount(1, $last['emails']);
        self::assertNotContains($last['emails'][0]['id'], array_column($page['emails'], 'id'));
        self::assertSame('primary', $last['emails'][0]['account_id']);
        self::assertArrayNotHasKey('text_body', $last['emails'][0]);
    }

    public function testBulkTrashRequiresConfirmationAndReturnsAPerMessageResult(): void
    {
        $missing = str_repeat('a', 64);
        $this->post('trash', ['ids' => [$missing]], 400);
        self::assertSame([['id' => $missing, 'status' => 'failed']], $this->mcp->trashMailSelection([$missing, $missing], true));
    }

    private function storeEmail(string $account, string $folder, int $uid, string $messageId): string
    {
        $id = hash('sha256', "$account:$folder:$uid");
        $this->store->upsert(new Item(
            new ItemId($id), new SourceReference('imap', $account, "$folder:$uid"), ItemType::Email, 'Budget',
            new ItemContent('Original body', null), new Actor('sender', 'Sender', 'sender@example.test'),
            ItemStatus::New, new DateTimeImmutable('2026-11-01T10:00:00Z'),
            threadReferences: [$messageId],
            metadata: [
                'folder' => $folder, 'uid' => $uid, 'uidValidity' => 1, 'messageId' => $messageId,
                'replyTo' => '["replies@example.test"]', 'to' => '["ME@example.test"]', 'cc' => '["colleague@example.test"]',
            ],
        ));
        return $id;
    }

    /** @param array<string,mixed> $data
     * @return array<mixed>
     */
    private function post(string $path, array $data, int $expected): array
    {
        $request = Request::create('/v1/mail/' . $path, 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer test-token'], content: json_encode($data, JSON_THROW_ON_ERROR));
        $response = $this->kernel->handle($request);
        self::assertSame($expected, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        return $body;
    }
}

final class FixtureSmtpTransport implements SmtpTransport
{
    public int $calls = 0;
    public bool $fail = false;
    public string $mime = '';
    /** @var list<string> */
    public array $addresses = [];

    public function send(array $settings, string $password, RawMessage $message, Envelope $envelope): void
    {
        ++$this->calls;
        $this->mime = $message->toString();
        foreach ($envelope->getRecipients() as $address) {
            $this->addresses[] = $address->getAddress();
        }
        if ($this->fail) {
            throw new RuntimeException('Simulated missing SMTP acknowledgement.');
        }
    }
}
