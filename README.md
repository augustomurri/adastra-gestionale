# Gestionale Adastra

Preventivi e fatture di Adastra (Soluzione Marketing e Innovazione s.r.l., adastradesign.it): anagrafica clienti, preventivi in PDF, fatture con file XML FatturaPA per il Sistema di Interscambio (SDI), incassi e riepilogo.

## Stack

PHP 8.4, Symfony 7.4, MariaDB 11.8 (database `adastra`), Twig con CSS e JavaScript senza bundler (`public/css`, `public/js`), Dompdf per i PDF.

## Cosa fa

- **Clienti**: aziende, pubbliche amministrazioni e privati, con codice destinatario SDI, PEC, giorni di pagamento e scissione dei pagamenti.
- **Preventivi**: numerati per anno, righe con quantità, unità di misura, sconto e IVA; stato (bozza, inviato, accettato, rifiutato), PDF, duplicazione, conversione in fattura.
- **Fatture e note di credito**: restano in bozza senza numero finché non vengono emesse; l'emissione assegna il primo numero libero dell'anno, congela i dati del cliente e controlla il file XML con lo schema ufficiale. Una fattura emessa non si modifica (salvo dopo uno scarto di SDI): si storna con una nota di credito.
- **Fattura elettronica**: XML FatturaPA 1.2 (FPR12, FPA12 per la PA) con CIG, CUP, ordine, scissione dei pagamenti, natura delle operazioni senza IVA e bollo virtuale.
- **Incassi e riepilogo**: fatturato per mese, da incassare, scaduto, preventivi aperti.

## Regole di calcolo

- Importo di riga = quantità × prezzo × (1 − sconto), arrotondato al centesimo.
- IVA calcolata sull'imponibile totale di ogni aliquota, non riga per riga (`src/Service/TotalsCalculator.php`).
- Bollo da 2 € segnalato (virtuale, non addebitato al cliente) quando le operazioni senza IVA superano 77,47 €.
- Il server ricalcola sempre i totali: quelli mostrati dal browser mentre si scrive sono solo un'anteprima.

## Contratti, area clienti, cassaforte

- **Contratti**: dalla scheda del cliente, con stato, date e PDF firmato. I file stanno in `storage/contracts/` (fuori dalla cartella pubblica, non in git): va inclusa nei backup.
- **Area clienti** (`/area`): un utente collegato a un cliente (`User::customer`) ha il ruolo `ROLE_CUSTOMER` e vede solo preventivi inviati, contratti firmati, fatture emesse e i propri accessi. Gli utenti di Adastra hanno `ROLE_STAFF`. Gli accessi si creano dalla scheda del cliente; il cliente riceve per email un collegamento firmato per scegliere la password.
- **Cassaforte**: password e note sono cifrate con XChaCha20-Poly1305 (`src/Service/Vault/VaultCipher.php`); la chiave `VAULT_KEY` sta solo in `.env.local`. **Se la chiave si perde le password non sono più leggibili: va conservata anche fuori dal server.** Per vedere una password serve premere «Mostra» e confermare la propria password di accesso (vale 10 minuti); ogni consultazione finisce in `vault_access_log` con utente, IP, data e ora, e genera un avviso (contatore nel menu ed email allo staff).
- **Listino servizi** (Impostazioni → Listino servizi): voci preimpostate da richiamare nelle righe di preventivi e fatture.
- **Turnstile**: con `TURNSTILE_SITE_KEY` e `TURNSTILE_SECRET_KEY` in `.env.local` la pagina di accesso richiede la verifica Cloudflare.
- **Email**: tutte passano da `src/Service/AppMailer.php` e usano `templates/email/base.html.twig`. Per farle partire serve `MAILER_DSN` in `.env.local`.

## Vendite: pagamenti e note di credito

- **Pagamenti** (`src/Service/Payments.php`, entità `Payment`): dalla scheda della fattura si registra un incasso con importo, data, metodo, ID della transazione e note; sono ammessi gli acconti. `Invoice::settledAmount` tiene quanto è coperto (incassi più note di credito emesse); la fattura risulta saldata quando il residuo arriva a zero. Lo storico è in `/pagamenti`.
- **Note di credito**: si creano dalla fattura emessa (bozza a storno totale, righe modificabili per uno storno parziale), hanno tipo TD04, seguono la numerazione delle fatture e si inviano a SDI allo stesso modo. Elenco in `/fatture/note-di-credito`.
- **Esportazione di gruppo** (`/utilita/esporta`): ZIP con PDF di fatture, note di credito e preventivi, documenti delle spese, elenchi CSV di pagamenti e clienti, per un periodo.

## Spese

- **Caricamento** (`/spese`): PDF o foto (JPG, PNG, WebP, massimo 10 MB). I file stanno in `storage/expenses/` (non in git: va inclusa nei backup).
- **Lettura automatica**: `src/Service/Expense/ExpenseReader.php` invia il documento a Claude (`claude-opus-5-6`, SDK `anthropic-ai/sdk`) e ne ricava fornitore, data, numero, descrizione, totale, IVA e categoria. La spesa resta «da controllare» finché una persona non salva la scheda. Si attiva con `ANTHROPIC_API_KEY` in `.env.local`; senza chiave i campi si compilano a mano. I documenti caricati vengono inviati all'API di Anthropic.
- **Categorie**: Impostazioni → Categorie spese. **Cliente**: facoltativo su ogni spesa.
- **Esportazione**: da Utilità › Esporta documenti (ZIP con elenco CSV e documenti rinominati per data, fornitore, importo).

## Server MCP (Claude, ChatGPT)

- Indirizzo: `https://adastra.opentag.hr/mcp` (HTTP, JSON-RPC). Strumenti in `src/Mcp/McpTools.php`: clienti, listino, preventivi, fatture (bozza, emissione, invio a SDI, incasso), contratti, spese, più `search` e `fetch`. Passano dagli stessi servizi delle pagine. La cassaforte non è esposta.
- Accesso OAuth 2.1 (`src/Controller/OAuthController.php`): metadati in `/.well-known/`, registrazione dinamica dei client, codice di autorizzazione con PKCE S256, token di accesso da un'ora e token di rinnovo a rotazione (90 giorni). Nel database ci sono solo le impronte dei token.
- Solo gli utenti di Adastra possono autorizzare; i collegamenti si vedono e si revocano in Impostazioni → Collegamenti AI.

## Invio a SDI

L'intermediario è **Aruba Fatturazione Elettronica** (`src/Service/Sdi/ArubaTransport.php`): Aruba firma il file, lo inoltra a SDI e ne riporta gli esiti.

Si attiva mettendo in `.env.local` le credenziali del pannello Aruba:

```
ARUBA_SDI_USERNAME=...
ARUBA_SDI_PASSWORD=...
ARUBA_SDI_DEMO=0    # 1 per l'ambiente di prova di Aruba
```

e ricostruendo la cache (`php bin/console cache:clear`). Senza credenziali l'invio automatico resta spento: il file XML si scarica dalla fattura, si carica a mano e l'esito si registra a mano.

- Con Aruba attivo il file indica Aruba PEC (01879020517) come trasmittente, come richiesto dal servizio.
- Il nome definitivo del file lo assegna Aruba ed è l'identificativo con cui si chiede lo stato.
- `php bin/console app:sdi:sync` legge gli esiti delle fatture inviate; in produzione gira ogni 30 minuti (`deploy/cron`).
- Per un altro intermediario basta un'altra classe che implementa `SdiTransportInterface`, collegata in `config/services.yaml`.

## Comandi

```bash
composer install
php bin/console doctrine:migrations:migrate
php bin/console app:user:create email@esempio.it "Nome Cognome"   # crea l'utente o ne reimposta la password
php bin/phpunit                                                     # usa il database adastra_test (lo svuota)
symfony server:start                                                # oppure: php -S 127.0.0.1:8000 -t public
```

Configurazione locale in `.env.local` (`APP_ENV`, `APP_SECRET`, `DATABASE_URL`); per i test `.env.test.local`.

## Messa in linea

In `deploy/` ci sono il server block nginx e il pool PHP-FPM. Servono il record DNS di `adastra.opentag.hr`, il certificato (certbot) e in `.env.local` `APP_ENV=prod`, poi `composer install --no-dev --optimize-autoloader` e `php bin/console cache:clear`.

## Struttura

- `src/Entity` – clienti, preventivi, fatture, righe, contatori di numerazione, dati dell'azienda
- `src/Service` – totali, numerazione, emissione e stati della fattura (`InvoiceWorkflow`), XML FatturaPA, PDF
- `src/Controller`, `templates` – pagine; `templates/pdf` – modelli di stampa
- `resources/fatturapa` – schema XSD dell'Agenzia delle Entrate usato per il controllo
- `tests` – calcolo dei totali e percorso completo cliente → preventivo → fattura → XML

## Sicurezza degli accessi

- **Verifica in due passaggi** (`/sicurezza`): facoltativa, per personale e clienti. Codici a tempo (TOTP) compatibili con Google Authenticator; segreto cifrato con `VAULT_KEY`; 8 codici di riserva monouso. Chi ha perso telefono e codici: per un cliente «Azzera due passaggi» dalla scheda cliente, per il personale `php bin/console app:user:2fa-reset email`.
- **Notifiche** (`/notifiche`): campanella con le azioni dei clienti (accessi, documenti aperti, password consultate) e degli assistenti AI.
- **Posta**: `MAILER_DSN` e, se il mittente non è l'email aziendale, `MAIL_FROM`.
