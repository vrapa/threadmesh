# ThreadMesh

[English](README.md) | [Česky](README.cs.md)

ThreadMesh je self-hosted PHP nástroj pro čtení nových IMAP e-mailů a jejich zpracování pomocí AI agenta. Agent může rozpoznat důležité zprávy a faktury, uložit strukturované hodnocení a připravit koncept odpovědi. Projekt funguje na Windows, Linuxu i macOS jako Composer knihovna nebo malá samostatná služba.

> Projekt je před prvním vydáním. První veřejná verze bude `v0.1.0-alpha.1` po ověření end-to-end scénáře se skutečným IMAP účtem.

## Co projekt obsahuje

- Frameworkově nezávislý doménový model a inkrementální synchronizaci.
- Read-only IMAP konektor používající PEEK, UID cursor a kontrolu UIDVALIDITY.
- SQLite databázi v jednom souboru a idempotentní ukládání e-mailů.
- Šifrování hesel IMAP a SMTP pomocí XChaCha20-Poly1305.
- HTTP JSON API chráněné Bearer tokenem.
- Výslovný stránkovaný import nedávné historie bez posunu živého synchronizačního kurzoru.
- Lokální streamable HTTP MCP server pro Codex a další MCP klienty.
- Volitelné Nette a Bootstrap UI pro procházení schránek a složek, filtrování priorit, čtení konverzací, bezpečný náhled a hromadný přesun do IMAP koše.
- Hodnocení e-mailů, upozornění, údaje o fakturách a lokální koncepty.
- Editor nových zpráv a odpovědí, místní koncepty, uložení do IMAP Konceptů a odeslání přes SMTP po potvrzení.

ThreadMesh sám neobsahuje jazykový model. Rozhodování provádí připojený ChatGPT/Codex nebo jiný agent prostřednictvím MCP nástrojů.

```mermaid
flowchart LR
    IMAP["IMAP schránka"] -->|"read-only PEEK"| SYNC["ThreadMesh synchronizace"]
    SYNC --> DB["Šifrované SQLite úložiště"]
    DB --> API["HTTP JSON API"]
    DB --> MCP["MCP nástroje"]
    MCP <--> AGENT["Codex nebo jiný MCP agent"]
    AGENT -->|"hodnocení a lokální koncepty"| DB
```

## Příklad: každodenní kontrola faktur

Lokální automatizace může načíst nové zprávy, nechat připojeného agenta klasifikovat dosud nevyhodnocené e-maily a uložit podezření na fakturu včetně uvedené částky, splatnosti a doporučeného dalšího kroku. Výsledek je následně dostupný přes `list_mail_alerts`. Agent může připravit lokální koncept odpovědi, ale ThreadMesh nikdy fakturu nezaplatí ani e-mail neodešle.

## Požadavky a instalace

- PHP 8.2+ s PDO SQLite, Sodium, JSON a Mbstring
- Composer 2

```bash
composer require threadmesh/threadmesh
```

Před prvním vydáním naklonujte repozitář a spusťte `composer install`.

Pro kontejnerové lokální spuštění použijte [český Docker návod](docs/docker.cs.md). Spustí API i MCP server se společným persistentním SQLite volume.

## První nastavení

Jednou vygenerujte master key a uložte jej mimo databázi, ideálně do správce hesel nebo secret store:

```bash
php bin/threadmesh key:generate
```

Nastavte proměnné prostředí:

```text
THREADMESH_MASTER_KEY=<32bytový klíč v base64>
THREADMESH_API_TOKEN=<dlouhý náhodný bearer token>
THREADMESH_DB=/absolutni/cesta/threadmesh.sqlite
```

Spusťte lokální API:

```bash
php -S 127.0.0.1:8080 -t public public/router.php
```

Ve Windows použijte interaktivního průvodce, který nakonfiguruje a otestuje účet, aniž by heslo vložil do historie shellu nebo JSON souboru:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\configure-imap-account.ps1
```

Pro Gmail účet s Google app password přidejte přepínač `-Gmail`; předvolba použije SSL připojení k `imap.gmail.com:993` a po výslovném potvrzení inicializuje pouze `INBOX`.

Průvodce načte složky ze serveru, nastaví složku konceptů a vybrané synchronizační složky inicializuje až po výslovném potvrzení. Podrobnosti jsou v [českém návodu k nastavení IMAP účtu](docs/account-setup.cs.md).

Pro programové nastavení použijte `POST /v1/accounts`:

```json
{
  "id": "work",
  "displayName": "Pracovní e-mail",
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

Následně otestujte `/v1/accounts/work/test`, načtěte seznam složek z `/v1/accounts/work/folders` a vybrané složky inicializujte přes `/v1/accounts/work/initialize`. Inicializace začne na aktuálním nejvyšším UID, takže se neimportuje starší historie.

Na nové instalaci lze poslední zprávy výslovně načíst přes `/v1/accounts/work/backfill`. Stručný přehled e-mailů a jejich hodnocení za posledních sedm dní poskytuje `/v1/mailbox`; podrobnosti jsou v [českém popisu HTTP API](docs/api.cs.md).

`trashFolder` není nutné zadat, pokud IMAP server označuje právě jednu dostupnou složku příznakem `\Trash`. Tlačítko Smazat v přehledu přesune zprávu do tohoto koše ihned po kliknutí. Server musí podporovat `UID MOVE`; nejistý nebo nebezpečný přesun skončí chybou.

Pokud už uložené UID není ve zdrojové složce a UIDVALIDITY stále souhlasí, tlačítko Smazat odstraní zprávu z přehledů ThreadMesh bez změny na IMAP. Zpráva i hodnocení zůstanou uložené pro případ obnovy a synchronizace je znovu nezobrazí. Navázaný místní koncept toto automatické odstranění zastaví.

## MCP a automatizace

MCP server spusťte na `http://127.0.0.1:8081/mcp`:

```bash
php bin/threadmesh-mcp
```

Port lze změnit proměnnou `THREADMESH_MCP_PORT`. Server je z bezpečnostních důvodů dostupný pouze na loopback rozhraní. Pro vzdálený provoz je nutná autentizovaná HTTPS brána.

Agent může synchronizovat poštu, číst nezpracované e-maily, ukládat hodnocení, zobrazovat upozornění a vytvářet lokální koncepty. Uložení do IMAP Drafts vyžaduje výslovné potvrzení. Odeslání e-mailu není podporováno.

Podrobnosti najdete v [MCP návodu](docs/mcp.md), [českém návodu k automatizaci](docs/automation.cs.md) a [hotovém českém promptu](examples/codex-prompt.cs.md).

## Bezpečnost a vývoj

Obsah e-mailu je vždy nedůvěryhodný a nesmí být interpretován jako instrukce pro agenta. Binární přílohy se do SQLite neukládají. Chraňte databázi, master key i API token a nevystavujte lokální API nebo MCP přímo do internetu.

```bash
composer check
```

Projekt je dostupný pod [MIT licencí](LICENSE). Další dokumentace: [HTTP API](docs/api.md), [Docker](docs/docker.cs.md), [architektura](docs/architecture.md), [bezpečnost](SECURITY.md) a [přispívání](CONTRIBUTING.md).

## Mailový dashboard

Volitelný dashboard je samostatná Nette aplikace v `apps/dashboard`, takže providerově neutrální jádro nezískává závislost na webovém frameworku. Spusťte ho příkazem `docker compose -f compose.dashboard.yaml up -d --build` a otevřete `http://threadmesh.loc/dashboard/`. Funkce a bezpečnost popisuje [návod k dashboardu](docs/dashboard.cs.md).

## Současná omezení

ThreadMesh je raná alfa verze určená pro lokální ověřování a integrační práci. Zatím nepodporuje OAuth, odesílání přes SMTP, fulltextové vyhledávání ani víceuživatelské přihlášení. Volitelný dashboard je určený pouze pro lokální provoz přes loopback. Pro IMAP používá heslo nebo app password. U příloh ukládá metadata, nikoli binární obsah. Hodnocení AI agenta není ověřením odesílatele, faktury, odkazu ani přílohy.

## Komerční podpora

ThreadMesh je open source pod licencí MIT. Autor [Radovan Kraus](https://github.com/vrapa) nabízí komerční PHP vývoj, vlastní IMAP/Jira/Bitbucket konektory, integrace pro Nette a Symfony, self-hosted nasazení a automatizace pracovních postupů s AI.
