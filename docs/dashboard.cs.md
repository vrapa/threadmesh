# Mailový dashboard

ThreadMesh obsahuje volitelné webové poštovní UI, vytvořené jako samostatná Nette aplikace s Bootstrapem 5. Providerově neutrální jádro balíčku tím nezískává závislost na webovém frameworku.

## Lokální spuštění

Nejdříve spusťte ThreadMesh API a lokální Traefik, potom sestavte a spusťte dashboard:

```bash
docker compose up -d
docker compose -f compose.dashboard.yaml up -d --build
```

Otevřete `http://threadmesh.loc/dashboard/`. Záložní adresa dostupná pouze přes loopback je `http://127.0.0.1:8082/dashboard/`; hostitelský port lze změnit pomocí `THREADMESH_DASHBOARD_PORT`.

Dashboard načte `THREADMESH_API_TOKEN` z kořenového souboru `.env` a posílá ho pouze ze serverové části kontejneru na `http://api:8080`. Token se nevkládá do HTML ani do požadavků prohlížeče.

Samostatné UI zastavíte bez ovlivnění API, MCP serveru nebo databáze:

```bash
docker compose -f compose.dashboard.yaml down
```

## Funkce

- barevné odlišení kritických, vysoce důležitých, běžných, málo důležitých a nevyhodnocených zpráv;
- filtry období, stavu hodnocení, důležitosti a požadované akce;
- předmět, odesílatel, adresáti, čas, kategorie, shrnutí hodnocení a doporučený krok;
- UTF-8 dekódování RFC 2047 předmětů, zobrazovaných jmen adres a názvů příloh, včetně dříve uložených zpráv při čtení;
- celý detail zprávy a metadata příloh;
- sandboxovaný náhled HTML zprávy s blokovanými skripty, formuláři, navigací a vzdálenými zdroji.


### Schránky, konverzace a odeslání

- Výběr složky v postranní navigaci načte poslední zprávy z IMAP. **Obnovit** a **Načíst starší z IMAP** doplní místní seznam. **Další stránka** listuje již načtenými výsledky. Zprávy se řadí od nejnovějších.
- Detail otevře dosud načtené vlákno v rámci stejné schránky. Z konkrétní zprávy lze odpovědět odesílateli nebo všem. **Nová zpráva** otevře stejný editor, **Místní koncepty** zpřístupní rozepsané zprávy.
- Koncept uložte a v náhledu zkontrolujte příjemce, předmět a text. Z náhledu jej lze odeslat nebo uložit do IMAP Konceptů. Před odesíláním nastavte SMTP a složku Odeslané pošty. [Nastavení API](api.cs.md#poštovní-klient)
- Po potvrzení lze vybrané zprávy přesunout do koše. Výsledek uvádí počet přesunů, místních skrytí a chyb. Obsah IMAP Koše zobrazíte výběrem jeho složky.

## Bezpečnostní hranice

Hlavičky a obsah e-mailu jsou nedůvěryhodný vstup. Latte escapuje všechny hodnoty v seznamu a metadatech. Původní HTML vrací pouze samostatný endpoint náhledu a načítá se do `iframe` bez oprávnění sandboxu. Odpověď náhledu nastavuje přísnou Content Security Policy, blokuje referrer, vypíná MIME sniffing a nepovoluje externí obrázky, které by mohly sloužit jako sledovací pixely.

Dodané nasazení je určené pouze pro lokální použití přes loopback. Dashboard, API, MCP endpoint ani databázový prohlížeč nezpřístupňujte do LAN nebo internetu bez autentizované HTTPS brány a výslovného bezpečnostního posouzení.

Dashboard je distribuovaný pod stejnou kořenovou MIT licencí jako ThreadMesh.

## MCP

Účty a složky vypíší `list_mail_accounts` a `list_mail_folders`. Obsah načte `load_mail_folder`, pro další historii s volbou `older=true`. Uloženou poštu a vlákna přečtou `list_mailbox_messages` a `get_mail_conversation`. `save_mail_draft` vytvoří novou zprávu nebo odpověď. `send_mail_draft` vyžaduje výslovné schválení zobrazené verze konceptu a `trash_mail_selection` schválení konkrétního výběru zpráv. [Přehled MCP](mcp.md#mail-client-tools)
