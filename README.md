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
