# HTTP API

ThreadMesh poskytuje malé JSON API pro konfiguraci účtů a lokální aplikace. Spusťte je pomocí:

```bash
php -S 127.0.0.1:8080 -t public public/router.php
```

Nastavte `THREADMESH_MASTER_KEY`, `THREADMESH_API_TOKEN` a případně `THREADMESH_DB`. Každý požadavek pod `/v1` vyžaduje:

```http
Authorization: Bearer <THREADMESH_API_TOKEN>
Content-Type: application/json
```

`GET /health` je veřejný. API ponechte při lokálním použití na loopback rozhraní. Vzdálené nasazení vyžaduje HTTPS, autentizaci na hraně sítě, omezený síťový přístup a chráněné proměnné prostředí.

## Endpointy

| Metoda | Cesta | Účel |
| --- | --- | --- |
| `GET` | `/health` | Kontrola běhu procesu |
| `GET` | `/v1/accounts` | Výpis účtů bez přístupových údajů |
| `POST` | `/v1/accounts` | Vytvoření nebo úprava IMAP účtu |
| `POST` | `/v1/accounts/{id}/test` | Ověření IMAP připojení |
| `GET` | `/v1/accounts/{id}/folders` | Seznam dostupných IMAP složek |
| `POST` | `/v1/accounts/{id}/initialize` | Inicializace složek na aktuálním nejvyšším UID |
| `POST` | `/v1/accounts/{id}/backfill` | Explicitní stránkovaný import historie |
| `POST` | `/v1/sync` | Synchronizace jedné omezené dávky |
| `GET` | `/v1/mailbox` | Časově filtrovaný přehled e-mailů a hodnocení |
| `GET` | `/v1/emails?limit=20` | E-maily bez uloženého hodnocení |
| `GET` | `/v1/emails/{id}` | Detail e-mailu a hodnocení |
| `POST` | `/v1/emails/{id}/trash` | Přesun jedné zprávy do IMAP koše nebo odstranění chybějící zprávy z místních přehledů; vrací příznaky `trashed` a `removedLocal` |
| `POST` | `/v1/emails/{id}/assessment` | Uložení nebo nahrazení hodnocení |
| `POST` | `/v1/emails/{id}/drafts` | Vytvoření lokálního konceptu odpovědi |
| `GET` | `/v1/alerts?limit=50` | Důležitá, akční a fakturační upozornění |
| `POST` | `/v1/drafts/{id}/publish` | Uložení potvrzeného konceptu do IMAP Drafts |

## Přehled schránky

`GET /v1/mailbox` vrací stručná metadata pro seznam, nikoli celé tělo zprávy. Bez parametru `since` zobrazí posledních sedm dní. Výsledek obsahuje odesílatele a adresáty, předmět, čas, stav hodnocení, důležitost, kategorii, shrnutí a doporučenou akci.

Podporované parametry:

- `since` a `until` jako ISO 8601 timestamp;
- `accountId`;
- `importance=low,normal,high,critical`;
- `assessed=true|false`;
- `requiresAction=true|false`;
- `limit` v rozsahu 1 až 200.

Příklad:

```http
GET /v1/mailbox?since=2026-07-24T00:00:00Z&importance=high,critical&limit=100
```

Pro načtení celého těla použijte následně `GET /v1/emails/{id}`.

Přesun do koše vyžaduje u účtu nastavené `trashFolder` nebo právě jednu dostupnou složku s příznakem `\Trash`. Server musí podporovat `UID MOVE`; nepoužívá se náhradní postup s vyprázdněním složky. Úspěšně přesunuté zprávy zmizí z přehledu a upozornění. Při nejistém výsledku aplikace před opakováním kontroluje zdrojovou zprávu.

Pokud uložené UID ve zdrojové složce chybí a UIDVALIDITY stále souhlasí, endpoint vrací `{ "trashed": false, "removedLocal": true }`. IMAP se nemění. Zpráva i hodnocení zůstávají uložené pro případ obnovy, ale zmizí z přehledu, detailu, nehodnocených zpráv a upozornění; historický import je znovu nezobrazí. Navázaný místní koncept automatické odstranění zastaví. Při chybě kontroly IMAP nebo změně UIDVALIDITY místní zpráva zůstane viditelná.

## Inicializace a historický import

Běžná inicializace záměrně neimportuje historii. Uloží aktuální nejvyšší UID a další synchronizace čte pouze novější zprávy.

Starší zprávy lze načíst explicitně:

```json
{
  "streamId": "INBOX",
  "days": 7,
  "batchSize": 100
}
```

Místo `days` lze poslat přesný ISO 8601 parametr `since`. Odpověď obsahuje `items`, `hasMore`, `cursor` a normalizované `since`. Pokud je `hasMore=true`, zopakujte požadavek se stejným `since` a vráceným `cursor`:

```json
{
  "streamId": "INBOX",
  "since": "2026-07-24T08:00:00+00:00",
  "batchSize": 100,
  "cursor": "<kurzor vrácený předchozí odpovědí>"
}
```

Backfill používá IMAP PEEK, nemění příznaky zpráv a neposouvá kurzor běžné synchronizace. Ukládání je idempotentní. Při změně UIDVALIDITY se import zastaví a musí se restartovat bez historického kurzoru.

## Hodnocení a koncepty

Důležitost musí být `low`, `normal`, `high` nebo `critical`. Hodnocení je závěr agenta, nikoli důkaz legitimity odesílatele, faktury nebo přílohy.

Koncept se nejprve ukládá pouze lokálně. Publikování do IMAP vyžaduje samostatný požadavek s `confirmed=true`, přidá příznak `\Draft` a zprávu nikdy neodešle.

## Poštovní klient

Operace pod `/v1/mail/` používají stávající bearer token. `GET accounts` vrátí povolené účty. `GET folders?accountId=…` vrátí jejich složky. `POST folder-page` načte stránku z IMAP podle `accountId`, `folderId` a volby `older`. `GET messages` čte místní přehled. Při stránkování předejte `nextCursor` jako `cursor` se stejnými filtry. `GET conversations/{emailId}` vrátí dosud načtené vlákno.

Koncepty lze vytvářet na `POST drafts`, číst a upravovat na `GET/PUT drafts/{id}`. Úprava vyžaduje aktuální `version`. Pod `drafts/{id}` jsou akce `POST publish` do IMAP Konceptů a `POST send` přes SMTP, obě s `version` a `confirmed: true`. Stav načte `GET delivery` a `POST sent-copy` zopakuje pouze ukládání odeslané kopie. `POST trash` přijímá potvrzený seznam `ids` o nejvýše 50 zprávách a vrací výsledek pro každou.

Odesílání nakonfigurujte přes `PUT /v1/mail/smtp`. Tělo obsahuje `accountId`, `secret` (heslo SMTP) a objekt `settings` s položkami `host`, `username`, `from` a cestou `sentFolder`. Výchozí je port 587 a `encryption: "starttls"`. Pro implicitní TLS zadejte port 465 a `encryption: "tls"`. Pokud poskytovatel automaticky ukládá kopii do Odeslané pošty, nastavte `serverSavesCopy: true`. Heslo SMTP je zašifrované odděleně od hesla IMAP.

Při výsledku `copy_pending` použijte opakování uložení kopie. Při `uncertain` ověřte doručení u poštovního poskytovatele před dalším pokusem. [Úplná specifikace](api.md#mail-client)
