# HTTP API

ThreadMesh exposes a small JSON API for account configuration and application integrations. Run it locally with:

```bash
php -S 127.0.0.1:8080 -t public public/router.php
```

Set `THREADMESH_MASTER_KEY`, `THREADMESH_API_TOKEN`, and optionally `THREADMESH_DB` first. Every `/v1` request requires:

```http
Authorization: Bearer <THREADMESH_API_TOKEN>
Content-Type: application/json
```

`GET /health` is public. Keep the API on loopback during local use. A remote deployment requires HTTPS, authentication at the edge, restricted network access, and protected environment variables.

## Endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/health` | Process health check |
| `GET` | `/v1/accounts` | List configured accounts without secrets |
| `POST` | `/v1/accounts` | Create or update an IMAP account |
| `POST` | `/v1/accounts/{id}/test` | Test IMAP authentication and connectivity |
| `GET` | `/v1/accounts/{id}/folders` | Discover selectable IMAP folders |
| `POST` | `/v1/accounts/{id}/initialize` | Initialize selected folders at their current highest UID |
| `POST` | `/v1/accounts/{id}/backfill` | Explicitly import one page of historical mail |
| `POST` | `/v1/sync` | Synchronize one bounded batch from enabled folders |
| `GET` | `/v1/mailbox` | List email overview records within a time range |
| `GET` | `/v1/emails?limit=20` | List emails without a stored assessment |
| `GET` | `/v1/emails/{id}` | Read one stored email and assessment |
| `POST` | `/v1/emails/{id}/trash` | Move one stored email to IMAP Trash or remove an absent source from local views; returns `trashed` and `removedLocal` booleans |
| `POST` | `/v1/emails/{id}/assessment` | Store or replace a structured assessment |
| `POST` | `/v1/emails/{id}/drafts` | Create a new local reply draft |
| `GET` | `/v1/alerts?limit=50` | List important, actionable, or invoice assessments |
| `POST` | `/v1/drafts/{id}/publish` | Append a confirmed local draft to IMAP Drafts |

## Configure an account

```json
{
  "id": "work",
  "displayName": "Work email",
  "secret": "app-password",
  "enabled": true,
  "configuration": {
    "host": "imap.example.com",
    "port": 993,
    "encryption": "ssl",
    "validateCertificate": true,
    "username": "me@example.com",
    "draftFolder": "Drafts",
    "trashFolder": "Trash"
  }
}
```

Supported encryption values are `ssl`, `tls`, and `starttls`. Omitting `secret` during an update preserves the encrypted existing secret. Obtain the exact `draftFolder` path from the folder discovery endpoint.
`trashFolder` is optional when exactly one selectable folder has the IMAP `\Trash` special-use flag. The trash endpoint requires server support for `UID MOVE`, never uses an EXPUNGE fallback, and hides successfully moved messages from overview and alerts. An uncertain result requires checking the source folder before retrying.

When the stored UID is absent from its recorded source folder and UIDVALIDITY still matches, this endpoint returns `{ "trashed": false, "removedLocal": true }`. No IMAP mutation occurs. The email and assessment remain stored for recovery but disappear from mailbox, detail, unassessed, and alert views; reimport does not show them again. A local draft blocks automatic removal. An IMAP check that fails or finds changed UIDVALIDITY does not remove the local email.

## Initialize and synchronize

Initialization deliberately imports no history:

```json
{
  "streams": ["INBOX"]
}
```

Synchronize all initialized accounts with an empty JSON object, or select one account and batch size:

```json
{
  "accountId": "work",
  "batchSize": 100
}
```

If `hasMore` is true, repeat synchronization until it becomes false. Cursor advancement and item persistence are transactional.

## Import recent history

Normal initialization deliberately imports no history and remains unchanged. Use the explicit backfill operation when a new installation needs recent messages:

```json
{
  "streamId": "INBOX",
  "days": 7,
  "batchSize": 100
}
```

`days` must be between 1 and 31. An exact ISO 8601 `since` timestamp may be used instead. The response contains the normalized `since`, an opaque `cursor`, and `hasMore`. When `hasMore` is true, repeat the request with the same `since` and the returned cursor:

```json
{
  "streamId": "INBOX",
  "since": "2026-07-24T08:00:00+00:00",
  "batchSize": 100,
  "cursor": "<cursor returned by the previous response>"
}
```

Backfill reads with PEEK, does not change message flags, and never moves the normal synchronization cursor. Each page is persisted transactionally and stable source references make repeated pages idempotent. If UIDVALIDITY changes, restart the historical import without its cursor.

## List the mailbox overview

`GET /v1/mailbox` returns compact overview records rather than full message bodies. It defaults to the last seven days and includes both assessed and unassessed mail.

Supported query parameters are:

- `since` and `until` as ISO 8601 timestamps;
- `accountId`;
- comma-separated `importance` values (`low`, `normal`, `high`, `critical`);
- `assessed=true|false`;
- `requiresAction=true|false`;
- `limit`, capped at 200.

For example:

```http
GET /v1/mailbox?since=2026-07-24T00:00:00Z&importance=high,critical&limit=100
```

The overview contains sender and recipient metadata, subject, source timestamp, assessment status, importance, category, summary, and recommended action. Fetch `GET /v1/emails/{id}` only when the full stored body is needed.

## Store an assessment

```json
{
  "importance": "high",
  "category": "invoice",
  "summary": "Hosting invoice due next week.",
  "requiresAction": true,
  "dueAt": "2026-08-01",
  "amount": 1250.50,
  "currency": "CZK",
  "recommendedAction": "Review and pay after approval.",
  "reason": "The sender and attached invoice metadata appear consistent."
}
```

Importance must be `low`, `normal`, `high`, or `critical`. Classification is an agent conclusion, not a guarantee that an invoice or sender is legitimate.

## Drafts

Create a local draft first:

```json
{
  "subject": "Re: Hosting invoice",
  "bodyText": "Thank you. I will review the invoice."
}
```

Publishing to IMAP is a separate write operation:

```json
{
  "confirmed": true
}
```

ThreadMesh appends the draft with the `\\Draft` flag. SMTP submission is a separate mail client operation.

## Mail client

Routes under `/v1/mail/` use the same bearer token as the original API.

| Method and path suffix | Input and result |
|---|---|
| `GET accounts`, `GET folders` | Enabled accounts or the IMAP folders for `accountId`, including the hierarchy delimiter. |
| `POST folder-page` | `accountId`, `folderId` and optional `older`. Loads a bounded page into SQLite and returns `loaded`, `hasOlder`, `hasNewer`. |
| `GET messages` | Optional `accountId`, `folderId`, `since`, `importance`, `assessed`, `requiresAction`, `cursor`. A folder requires an account. Pass the returned `nextCursor` with the same filters. |
| `GET conversations/{emailId}` | Messages in the cached account conversation, newest first. |
| `GET draft-template`, `GET drafts` | New or reply defaults (`accountId`, `emailId`, `replyAll`) or the list of local drafts. |
| `POST drafts`, `GET drafts/{id}`, `PUT drafts/{id}` | Create, read or edit a local draft. Draft fields include `subject`, `bodyText`, `to`, `cc`, `bcc`. Updates require the current `version`. |
| `POST drafts/{id}/publish`, `POST drafts/{id}/send` | Accept `version` and `confirmed: true`. Publish to IMAP Drafts or submit over SMTP. |
| `GET drafts/{id}/delivery`, `POST drafts/{id}/sent-copy` | Inspect delivery or retry the IMAP copy after SMTP acceptance. |
| `POST trash` | `ids` (one to 50 message IDs) and `confirmed: true`. Returns `moved`, `removed_local` or `failed` per ID. |

Configure sending with `PUT /v1/mail/smtp`. The JSON object has `accountId`, `secret` (SMTP password), and `settings`. Set `host`, `username`, `from` and the IMAP path `sentFolder`. The default is port 587 with `encryption: "starttls"`. Set port 465 and `encryption: "tls"` for implicit TLS. Set `serverSavesCopy: true` when the provider automatically saves a Sent copy. The SMTP password is encrypted separately from the IMAP password.

The delivery result is `sent`, `copy_pending`, `copying`, `sending` or `uncertain`. Review an uncertain result with the mail provider before initiating another send.
