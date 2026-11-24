<?php

declare(strict_types=1);

namespace ThreadMesh\Mail;

use RuntimeException;
use ThreadMesh\Storage\SqliteStore;
use Throwable;

final class BulkTrash
{
    public function __construct(private readonly TrashEmail $trash, private readonly SqliteStore $items)
    {
    }

    /** @param list<mixed> $ids
     * @return list<array{id:string,status:string}>
     */
    public function execute(array $ids, bool $confirmed): array
    {
        if (!$confirmed || $ids === [] || count($ids) > 50) {
            throw new RuntimeException('Confirm a selection of 1 to 50 emails before moving them to Trash.');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) {
                throw new RuntimeException('The selection contains an invalid email ID.');
            }
        }
        $result = [];
        foreach (array_unique($ids) as $id) {
            try {
                $email = $this->items->email($id);
                $account = $email['account_id'] ?? null;
                if (is_string($account) && !$this->items->get($account)->enabled) {
                    throw new RuntimeException('The email account is disabled.');
                }
                $result[] = ['id' => $id, 'status' => $this->trash->execute($id)];
            } catch (Throwable) {
                $result[] = ['id' => $id, 'status' => 'failed'];
            }
        }
        return $result;
    }
}
