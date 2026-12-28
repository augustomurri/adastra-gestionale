<?php

namespace App\Mcp;

use App\Entity\AbstractDocument;
use App\Entity\Contract;
use App\Entity\Counter;
use App\Entity\Customer;
use App\Entity\Expense;
use App\Entity\ExpenseCategory;
use App\Entity\Invoice;
use App\Entity\Payment;
use App\Entity\Quote;
use App\Entity\Service;
use App\Entity\User;
use App\Enum\ContractStatus;
use App\Enum\CustomerType;
use App\Enum\DocumentType;
use App\Enum\InvoiceStatus;
use App\Enum\PaymentMethod;
use App\Enum\QuoteStatus;
use App\Service\CompanyProvider;
use App\Service\DocumentFormHandler;
use App\Service\InvoiceWorkflow;
use App\Service\Numbering;
use App\Service\Payments;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Gli strumenti che un assistente AI può usare sul gestionale attraverso il server MCP.
 * Ogni strumento passa dagli stessi servizi delle pagine (controlli, numerazione, totali), quindi valgono le stesse regole.
 * La cassaforte è esclusa di proposito: le password si vedono solo dal gestionale, con conferma e registro.
 */
class McpTools
{
    private const LINES = [
        'type' => 'array',
        'description' => 'Righe del documento, nell\'ordine in cui vanno stampate.',
        'items' => [
            'type' => 'object',
            'properties' => [
                'service_id' => ['type' => 'integer', 'description' => 'Voce del listino (vedi list_services): compila descrizione, unità, prezzo e IVA, che i campi sotto possono sovrascrivere.'],
                'description' => ['type' => 'string'],
                'quantity' => ['type' => 'number', 'description' => 'Predefinita 1.'],
                'unit' => ['type' => 'string', 'description' => 'Unità di misura, es. "ore", "a corpo".'],
                'unit_price' => ['type' => 'number', 'description' => 'Prezzo unitario in euro, IVA esclusa.'],
                'discount_percent' => ['type' => 'number'],
                'vat_rate' => ['type' => 'number', 'description' => 'Aliquota IVA in percentuale. Se manca si usa quella predefinita dell\'azienda.'],
                'nature' => ['type' => 'string', 'description' => 'Natura dell\'operazione, obbligatoria con IVA 0 (es. N2.2, N3.1, N4).'],
            ],
        ],
    ];

    /** @var array<string, array{0: string, 1: array, 2: string, 3: string}>|null nome => [descrizione, proprietà, tipo, metodo] */
    private ?array $registry = null;
    private string $appUrl;
    private ?User $actor = null;

    public function __construct(
        private EntityManagerInterface $em,
        private CompanyProvider $company,
        private DocumentFormHandler $documents,
        private InvoiceWorkflow $workflow,
        private Numbering $numbering,
        private ValidatorInterface $validator,
        private Payments $payments,
        string $appUrl,
    ) {
        $this->appUrl = rtrim($appUrl, '/');
    }

    /** read, write oppure final */
    public function kind(string $name): string
    {
        return $this->registry()[$name][2];
    }

    public function has(string $name): bool
    {
        return isset($this->registry()[$name]);
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        $out = [];
        foreach ($this->registry() as $name => [$description, $properties, $kind, , $required]) {
            $out[] = [
                'name' => $name,
                'description' => $description,
                'inputSchema' => ['type' => 'object', 'properties' => $properties ?: new \stdClass(), 'required' => $required],
                'annotations' => ['readOnlyHint' => $kind === 'read', 'destructiveHint' => $kind === 'final', 'openWorldHint' => $name === 'send_invoice_to_sdi'],
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function call(string $name, array $args, User $user): array
    {
        $this->actor = $user;

        return $this->{$this->registry()[$name][3]}($args, $user);
    }

    private function registry(): array
    {
        if ($this->registry !== null) {
            return $this->registry;
        }
        $int = static fn (string $d) => ['type' => 'integer', 'description' => $d];
        $str = static fn (string $d) => ['type' => 'string', 'description' => $d];
        $date = static fn (string $d) => ['type' => 'string', 'description' => $d.' Formato AAAA-MM-GG.'];
        $customerFields = [
            'type' => ['type' => 'string', 'enum' => ['azienda', 'pa', 'privato'], 'description' => 'azienda/professionista, pubblica amministrazione, privato.'],
            'name' => $str('Ragione sociale, oppure "Cognome Nome" per un privato.'),
            'vat_number' => $str('Partita IVA.'), 'tax_code' => $str('Codice fiscale.'),
            'address' => $str('Via e numero civico.'), 'postal_code' => $str('CAP.'), 'city' => $str('Comune.'), 'province' => $str('Sigla della provincia, es. TA.'),
            'country' => $str('Codice paese di due lettere, predefinito IT.'),
            'sdi_code' => $str('Codice destinatario SDI (7 caratteri; 6 per la PA).'), 'pec' => $str('PEC per la fattura elettronica.'),
            'email' => $str('Email di contatto.'), 'phone' => $str('Telefono.'), 'contact_name' => $str('Referente.'),
            'split_payment' => ['type' => 'boolean', 'description' => 'Scissione dei pagamenti (solo enti pubblici e società che la applicano).'],
            'payment_days' => $int('Giorni di pagamento; se manca valgono quelli predefiniti dell\'azienda.'),
            'notes' => $str('Note interne.'),
        ];
        $docCommon = ['subject' => $str('Oggetto del documento.'), 'date' => $date('Data del documento; predefinita oggi.'), 'notes' => $str('Note per il cliente, stampate sul documento.'), 'lines' => self::LINES];

        // nome => [descrizione, proprietà, tipo (read | write | final), metodo, campi obbligatori]
        return $this->registry = [
            'search' => ['Cerca per testo tra clienti, preventivi, fatture e spese. Restituisce identificativi da passare a fetch.', ['query' => $str('Testo da cercare.')], 'read', 'search', ['query']],
            'fetch' => ['Restituisce il contenuto completo di un risultato di search (es. "cliente:3", "fattura:12").', ['id' => $str('Identificativo restituito da search.')], 'read', 'fetch', ['id']],
            'get_summary' => ['Situazione dell\'anno: fatturato, fatture da incassare e scadute, preventivi aperti, spese.', ['year' => $int('Anno; predefinito quello in corso.')], 'read', 'summary', []],

            'list_customers' => ['Elenco dei clienti, con ricerca per nome, partita IVA, comune o email.', ['query' => $str('Testo da cercare (facoltativo).'), 'limit' => $int('Massimo risultati, predefinito 50.')], 'read', 'listCustomers', []],
            'get_customer' => ['Anagrafica completa di un cliente, con i dati che mancano per fatturare e il riepilogo dei suoi documenti.', ['customer_id' => $int('Identificativo del cliente.')], 'read', 'getCustomer', ['customer_id']],
            'create_customer' => ['Crea un cliente. Per fatturare servono anche partita IVA o codice fiscale e indirizzo completo.', $customerFields, 'write', 'createCustomer', ['name']],
            'update_customer' => ['Modifica un cliente: cambia solo i campi indicati.', ['customer_id' => $int('Identificativo del cliente.')] + $customerFields, 'write', 'updateCustomer', ['customer_id']],

            'list_services' => ['Listino dei servizi preimpostati, da usare nelle righe con service_id.', [], 'read', 'listServices', []],

            'list_quotes' => ['Elenco dei preventivi.', ['customer_id' => $int('Solo di questo cliente.'), 'status' => ['type' => 'string', 'enum' => ['bozza', 'inviato', 'accettato', 'rifiutato']], 'year' => $int('Anno.'), 'limit' => $int('Massimo risultati, predefinito 50.')], 'read', 'listQuotes', []],
            'get_quote' => ['Preventivo completo, con righe e totali.', ['quote_id' => $int('Identificativo del preventivo.')], 'read', 'getQuote', ['quote_id']],
            'create_quote' => ['Crea un preventivo numerato. Validità e condizioni, se mancano, sono quelle predefinite dell\'azienda.', ['customer_id' => $int('Cliente.')] + $docCommon + ['valid_until' => $date('Valido fino al.'), 'terms' => $str('Condizioni (pagamento, tempi, esclusioni).')], 'write', 'createQuote', ['customer_id', 'lines']],
            'update_quote' => ['Modifica un preventivo: cambia solo i campi indicati. Se indichi lines, sostituiscono tutte le righe.', ['quote_id' => $int('Identificativo del preventivo.'), 'customer_id' => $int('Cliente.')] + $docCommon + ['valid_until' => $date('Valido fino al.'), 'terms' => $str('Condizioni.')], 'write', 'updateQuote', ['quote_id']],
            'set_quote_status' => ['Segna un preventivo come bozza, inviato, accettato o rifiutato. Il cliente vede nella sua area solo quelli non in bozza.', ['quote_id' => $int('Identificativo del preventivo.'), 'status' => ['type' => 'string', 'enum' => ['bozza', 'inviato', 'accettato', 'rifiutato']]], 'write', 'setQuoteStatus', ['quote_id', 'status']],

            'list_invoices' => ['Elenco di fatture e note di credito.', ['customer_id' => $int('Solo di questo cliente.'), 'filter' => ['type' => 'string', 'enum' => ['tutte', 'bozze', 'da_incassare', 'scadute', 'incassate'], 'description' => 'Predefinito: tutte.'], 'year' => $int('Anno.'), 'limit' => $int('Massimo risultati, predefinito 50.')], 'read', 'listInvoices', []],
            'get_invoice' => ['Fattura completa, con righe, totali, stato di incasso e di invio a SDI, e gli eventuali problemi che ne impediscono l\'emissione.', ['invoice_id' => $int('Identificativo della fattura.')], 'read', 'getInvoice', ['invoice_id']],
            'create_invoice_draft' => ['Crea una bozza di fattura, senza numero. Con quote_id copia cliente, oggetto e righe dal preventivo. La bozza si può modificare; diventa definitiva solo con issue_invoice.', ['customer_id' => $int('Cliente (non serve con quote_id).'), 'quote_id' => $int('Preventivo da cui partire.')] + $docCommon + ['due_date' => $date('Scadenza del pagamento; predefinita secondo i giorni di pagamento del cliente.'), 'payment_method' => ['type' => 'string', 'enum' => ['MP05', 'MP12', 'MP01', 'MP02', 'MP08', 'MP19', 'MP23'], 'description' => 'MP05 bonifico (predefinito), MP12 RiBa, MP01 contanti, MP02 assegno, MP08 carta, MP19 SEPA, MP23 PagoPA.'], 'cig' => $str('CIG, per la PA.'), 'cup' => $str('CUP, per la PA.'), 'order_number' => $str('Numero dell\'ordine di acquisto.')], 'write', 'createInvoice', []],
            'update_invoice_draft' => ['Modifica una bozza di fattura (o una fattura scartata da SDI): cambia solo i campi indicati. Se indichi lines, sostituiscono tutte le righe.', ['invoice_id' => $int('Identificativo della fattura.'), 'customer_id' => $int('Cliente.')] + $docCommon + ['due_date' => $date('Scadenza.'), 'payment_method' => ['type' => 'string', 'enum' => ['MP05', 'MP12', 'MP01', 'MP02', 'MP08', 'MP19', 'MP23']], 'cig' => $str('CIG.'), 'cup' => $str('CUP.'), 'order_number' => $str('Numero ordine.')], 'write', 'updateInvoice', ['invoice_id']],
            'issue_invoice' => ['EMETTE una bozza: assegna il numero progressivo e la rende definitiva e non più modificabile. Non si può annullare (serve una nota di credito). Usalo solo se l\'utente lo chiede espressamente per quella fattura.', ['invoice_id' => $int('Identificativo della bozza.')], 'final', 'issueInvoice', ['invoice_id']],
            'send_invoice_to_sdi' => ['Invia una fattura emessa al Sistema di Interscambio tramite l\'intermediario. È un invio fiscale reale: solo su richiesta espressa dell\'utente.', ['invoice_id' => $int('Identificativo della fattura emessa.')], 'final', 'sendInvoice', ['invoice_id']],
            'register_payment' => ['Registra un incasso su una fattura emessa: anche parziale (acconto). Se manca amount registra tutto quello che resta da incassare.', ['invoice_id' => $int('Identificativo della fattura.'), 'amount' => ['type' => 'number', 'description' => 'Importo incassato in euro; predefinito il residuo.'], 'paid_on' => $date('Data del pagamento; predefinita oggi.'), 'method' => ['type' => 'string', 'enum' => ['MP05', 'MP12', 'MP01', 'MP02', 'MP08', 'MP19', 'MP23'], 'description' => 'Predefinito quello della fattura.'], 'transaction_id' => $str('Identificativo della transazione (CRO/TRN, numero assegno…).'), 'notes' => $str('Note.')], 'write', 'registerPayment', ['invoice_id']],
            'list_payments' => ['Storico dei pagamenti ricevuti in un periodo.', ['from' => $date('Dal; predefinito 1 gennaio dell\'anno in corso.'), 'to' => $date('Al; predefinito 31 dicembre.'), 'invoice_id' => $int('Solo di questa fattura.')], 'read', 'listPayments', []],
            'create_credit_note' => ['Crea la BOZZA di una nota di credito che storna per intero una fattura emessa. Per uno storno parziale modifica le righe con update_invoice_draft. Diventa definitiva con issue_invoice e si invia a SDI come una fattura.', ['invoice_id' => $int('Fattura da stornare.')], 'write', 'createCreditNote', ['invoice_id']],

            'list_contracts' => ['Elenco dei contratti.', ['customer_id' => $int('Solo di questo cliente.')], 'read', 'listContracts', []],
            'create_contract' => ['Registra un contratto per un cliente. Il PDF firmato si allega dal gestionale.', ['customer_id' => $int('Cliente.'), 'title' => $str('Titolo.'), 'reference' => $str('Riferimento interno.'), 'status' => ['type' => 'string', 'enum' => ['bozza', 'firmato', 'concluso'], 'description' => 'Predefinito bozza. Il cliente vede solo firmati e conclusi.'], 'signed_on' => $date('Data della firma (obbligatoria se non è in bozza).'), 'start_date' => $date('Inizio.'), 'end_date' => $date('Scadenza.'), 'notes' => $str('Note interne.')], 'write', 'createContract', ['customer_id', 'title']],

            'list_expense_categories' => ['Categorie delle spese.', [], 'read', 'listExpenseCategories', []],
            'list_expenses' => ['Spese di un periodo, con totali per categoria.', ['from' => $date('Dal; predefinito 1 gennaio dell\'anno in corso.'), 'to' => $date('Al; predefinito 31 dicembre dell\'anno in corso.'), 'category_id' => $int('Solo questa categoria.'), 'customer_id' => $int('Solo le spese collegate a questo cliente.'), 'limit' => $int('Massimo risultati, predefinito 100.')], 'read', 'listExpenses', []],
            'create_expense' => ['Registra una spesa. Il documento (PDF o foto) si allega dal gestionale.', ['date' => $date('Data della spesa.'), 'supplier' => $str('Fornitore.'), 'description' => $str('Che cosa è stato acquistato.'), 'document_number' => $str('Numero della fattura o ricevuta.'), 'total' => ['type' => 'number', 'description' => 'Totale pagato in euro, IVA compresa.'], 'vat' => ['type' => 'number', 'description' => 'Di cui IVA, in euro.'], 'category_id' => $int('Categoria (vedi list_expense_categories).'), 'customer_id' => $int('Cliente collegato, facoltativo.'), 'notes' => $str('Note.')], 'write', 'createExpense', ['date', 'total']],
        ];
    }

    // ---- ricerca

    private function search(array $a): array
    {
        $q = trim((string) ($a['query'] ?? ''));
        if ($q === '') {
            throw new \InvalidArgumentException('Indica il testo da cercare.');
        }
        $like = '%'.addcslashes($q, '%_').'%';
        $results = [];
        $run = fn (string $dql) => $this->em->createQuery($dql)->setParameter('q', $like)->setMaxResults(10)->getResult();
        foreach ($run('SELECT c FROM '.Customer::class.' c WHERE c.name LIKE :q OR c.vatNumber LIKE :q OR c.city LIKE :q OR c.email LIKE :q ORDER BY c.name') as $c) {
            $results[] = ['id' => 'cliente:'.$c->getId(), 'title' => 'Cliente: '.$c->name, 'url' => $this->appUrl.'/clienti/'.$c->getId()];
        }
        foreach ($run('SELECT d, c FROM '.Quote::class.' d JOIN d.customer c WHERE d.subject LIKE :q OR c.name LIKE :q ORDER BY d.date DESC') as $d) {
            $results[] = ['id' => 'preventivo:'.$d->getId(), 'title' => sprintf('Preventivo n. %s — %s — %s', $d->label(), $d->customer->name, $d->subject), 'url' => $this->appUrl.'/preventivi/'.$d->getId()];
        }
        foreach ($run('SELECT d, c FROM '.Invoice::class.' d JOIN d.customer c WHERE d.subject LIKE :q OR c.name LIKE :q ORDER BY d.date DESC') as $d) {
            $results[] = ['id' => 'fattura:'.$d->getId(), 'title' => sprintf('%s n. %s — %s — %s', $d->isCreditNote() ? 'Nota di credito' : 'Fattura', $d->label(), $d->customer->name, $d->subject), 'url' => $this->appUrl.'/fatture/'.$d->getId()];
        }
        foreach ($run('SELECT e FROM '.Expense::class.' e WHERE e.supplier LIKE :q OR e.description LIKE :q ORDER BY e.date DESC') as $e) {
            $results[] = ['id' => 'spesa:'.$e->getId(), 'title' => sprintf('Spesa %s — %s — %s €', $e->date->format('d/m/Y'), $e->supplier, $e->grossAmount), 'url' => $this->appUrl.'/spese/'.$e->getId()];
        }

        return ['results' => $results];
    }

    private function fetch(array $a): array
    {
        [$kind, $id] = array_pad(explode(':', (string) ($a['id'] ?? ''), 2), 2, '');
        $id = (int) $id;
        [$data, $title, $path] = match ($kind) {
            'cliente' => [$this->getCustomer(['customer_id' => $id]), 'Cliente', '/clienti/'.$id],
            'preventivo' => [$this->getQuote(['quote_id' => $id]), 'Preventivo', '/preventivi/'.$id],
            'fattura' => [$this->getInvoice(['invoice_id' => $id]), 'Fattura', '/fatture/'.$id],
            'spesa' => [$this->expense($this->find(Expense::class, $id, 'spesa')), 'Spesa', '/spese/'.$id],
            default => throw new \InvalidArgumentException('Identificativo non valido: usa quelli restituiti da search.'),
        };

        return ['id' => $kind.':'.$id, 'title' => $title.' '.$id, 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), 'url' => $this->appUrl.$path];
    }

    private function summary(array $a): array
    {
        $year = (int) ($a['year'] ?? date('Y'));
        $db = $this->em->getConnection();
        $issued = InvoiceStatus::Issued->value;
        $credit = DocumentType::CreditNote->value;
        $open = $db->fetchAssociative('SELECT COUNT(*) n, COALESCE(SUM(amount_due - settled_amount), 0) total FROM invoice WHERE status = ? AND type <> ? AND paid_at IS NULL', [$issued, $credit]);
        $overdue = $db->fetchAssociative('SELECT COUNT(*) n, COALESCE(SUM(amount_due - settled_amount), 0) total FROM invoice WHERE status = ? AND type <> ? AND paid_at IS NULL AND due_date < CURDATE()', [$issued, $credit]);

        return [
            'year' => $year,
            'revenue_net' => (string) $db->fetchOne('SELECT COALESCE(SUM(CASE WHEN type = ? THEN -net_total ELSE net_total END), 0) FROM invoice WHERE status = ? AND year = ?', [$credit, $issued, $year]),
            'invoices_to_collect' => ['count' => (int) $open['n'], 'total' => (string) $open['total']],
            'invoices_overdue' => ['count' => (int) $overdue['n'], 'total' => (string) $overdue['total']],
            'draft_invoices' => (int) $db->fetchOne('SELECT COUNT(*) FROM invoice WHERE status <> ?', [$issued]),
            'open_quotes' => (int) $db->fetchOne('SELECT COUNT(*) FROM quote WHERE status = ?', [QuoteStatus::Sent->value]),
            'expenses_total' => (string) $db->fetchOne('SELECT COALESCE(SUM(gross_amount), 0) FROM expense WHERE YEAR(date) = ?', [$year]),
            'customers' => (int) $db->fetchOne('SELECT COUNT(*) FROM customer'),
        ];
    }

    // ---- clienti

    private function listCustomers(array $a): array
    {
        $qb = $this->em->getRepository(Customer::class)->createQueryBuilder('c')->orderBy('c.name')->setMaxResults($this->limit($a, 50));
        if (($q = trim((string) ($a['query'] ?? ''))) !== '') {
            $qb->andWhere('c.name LIKE :q OR c.vatNumber LIKE :q OR c.taxCode LIKE :q OR c.city LIKE :q OR c.email LIKE :q')->setParameter('q', '%'.addcslashes($q, '%_').'%');
        }

        return ['customers' => array_map(fn (Customer $c) => ['id' => $c->getId(), 'name' => $c->name, 'type' => $c->type->value, 'vat_number' => $c->vatNumber, 'city' => $c->city, 'email' => $c->email], $qb->getQuery()->getResult())];
    }

    private function getCustomer(array $a): array
    {
        $c = $this->find(Customer::class, $a['customer_id'] ?? 0, 'cliente');
        $count = fn (string $class) => $this->em->getRepository($class)->count(['customer' => $c]);

        return $this->customer($c) + [
            'missing_for_invoicing' => $c->invoicingProblems(),
            'quotes' => $count(Quote::class), 'invoices' => $count(Invoice::class), 'contracts' => $count(Contract::class), 'expenses' => $count(Expense::class),
        ];
    }

    private function createCustomer(array $a): array
    {
        return $this->saveCustomer(new Customer(), $a);
    }

    private function updateCustomer(array $a): array
    {
        return $this->saveCustomer($this->find(Customer::class, $a['customer_id'] ?? 0, 'cliente'), $a);
    }

    private function saveCustomer(Customer $c, array $a): array
    {
        $map = ['name' => 'name', 'vat_number' => 'vatNumber', 'tax_code' => 'taxCode', 'address' => 'address', 'postal_code' => 'postalCode', 'city' => 'city', 'province' => 'province',
            'sdi_code' => 'sdiCode', 'pec' => 'pec', 'email' => 'email', 'phone' => 'phone', 'contact_name' => 'contactName', 'notes' => 'notes'];
        foreach ($map as $key => $prop) {
            if (array_key_exists($key, $a)) {
                $value = trim((string) $a[$key]);
                $c->$prop = $prop === 'name' ? $value : ($value === '' ? null : $value);
            }
        }
        if (isset($a['type'])) {
            $c->type = CustomerType::tryFrom((string) $a['type']) ?? throw new \InvalidArgumentException('Tipo di cliente non valido: usa azienda, pa o privato.');
        }
        if (isset($a['country'])) {
            $c->country = strtoupper(trim((string) $a['country']));
        }
        if (array_key_exists('split_payment', $a)) {
            $c->splitPayment = (bool) $a['split_payment'];
        }
        if (array_key_exists('payment_days', $a)) {
            $c->paymentDays = $a['payment_days'] === null ? null : max(0, (int) $a['payment_days']);
        }
        $c->normalize();
        $this->assertValid($c);
        $this->em->persist($c);
        $this->em->flush();

        return $this->customer($c) + ['missing_for_invoicing' => $c->invoicingProblems()];
    }

    private function listServices(): array
    {
        return ['services' => array_map(fn (Service $s) => [
            'id' => $s->getId(), 'name' => $s->name, 'category' => $s->category, 'description' => $s->description, 'unit' => $s->unit, 'unit_price' => $s->unitPrice, 'vat_rate' => $s->vatRate,
        ], $this->em->getRepository(Service::class)->findBy(['active' => true], ['category' => 'ASC', 'name' => 'ASC']))];
    }

    // ---- preventivi

    private function listQuotes(array $a): array
    {
        $qb = $this->em->createQueryBuilder()->select('d', 'c')->from(Quote::class, 'd')->join('d.customer', 'c')->orderBy('d.date', 'DESC')->addOrderBy('d.number', 'DESC')->setMaxResults($this->limit($a, 50));
        if (!empty($a['customer_id'])) {
            $qb->andWhere('d.customer = :c')->setParameter('c', (int) $a['customer_id']);
        }
        if (!empty($a['status'])) {
            $qb->andWhere('d.status = :s')->setParameter('s', QuoteStatus::tryFrom((string) $a['status']) ?? throw new \InvalidArgumentException('Stato non valido.'));
        }
        if (!empty($a['year'])) {
            $qb->andWhere('d.year = :y')->setParameter('y', (int) $a['year']);
        }

        return ['quotes' => array_map(fn (Quote $q) => $this->quote($q, false), $qb->getQuery()->getResult())];
    }

    private function getQuote(array $a): array
    {
        return $this->quote($this->find(Quote::class, $a['quote_id'] ?? 0, 'preventivo'), true);
    }

    private function createQuote(array $a): array
    {
        $company = $this->company->get();
        $quote = new Quote();
        $quote->validUntil = $quote->date->modify('+'.$company->quoteValidityDays.' days');
        $quote->terms = $company->quoteTerms;

        return $this->saveQuote($quote, $a);
    }

    private function updateQuote(array $a): array
    {
        return $this->saveQuote($this->find(Quote::class, $a['quote_id'] ?? 0, 'preventivo'), $a);
    }

    private function saveQuote(Quote $quote, array $a): array
    {
        $data = $this->documentData($quote, $a) + [
            'validUntil' => array_key_exists('valid_until', $a) ? (string) $a['valid_until'] : $quote->validUntil?->format('Y-m-d'),
            'terms' => array_key_exists('terms', $a) ? (string) $a['terms'] : $quote->terms,
        ];
        if ($errors = $this->documents->handle($quote, $data)) {
            $this->em->clear();
            throw new \DomainException('Preventivo non salvato. '.implode(' ', $errors));
        }
        $this->em->wrapInTransaction(function () use ($quote): void {
            $quote->number ??= $this->numbering->next(Counter::QUOTE, $quote->year);
            $this->em->persist($quote);
        });

        return $this->quote($quote, true);
    }

    private function setQuoteStatus(array $a): array
    {
        $quote = $this->find(Quote::class, $a['quote_id'] ?? 0, 'preventivo');
        $quote->status = QuoteStatus::tryFrom((string) ($a['status'] ?? '')) ?? throw new \InvalidArgumentException('Stato non valido: usa bozza, inviato, accettato o rifiutato.');
        $this->em->flush();

        return $this->quote($quote, false);
    }

    // ---- fatture

    private function listInvoices(array $a): array
    {
        $qb = $this->em->createQueryBuilder()->select('d', 'c')->from(Invoice::class, 'd')->join('d.customer', 'c')->orderBy('d.date', 'DESC')->addOrderBy('d.number', 'DESC')->setMaxResults($this->limit($a, 50));
        if (!empty($a['customer_id'])) {
            $qb->andWhere('d.customer = :c')->setParameter('c', (int) $a['customer_id']);
        }
        if (!empty($a['year'])) {
            $qb->andWhere('d.year = :y')->setParameter('y', (int) $a['year']);
        }
        $filter = (string) ($a['filter'] ?? 'tutte');
        if ($filter === 'bozze') {
            $qb->andWhere('d.status = :st')->setParameter('st', InvoiceStatus::Draft);
        } elseif (in_array($filter, ['da_incassare', 'scadute', 'incassate'], true)) {
            $qb->andWhere('d.status = :st AND d.type <> :nc')->setParameter('st', InvoiceStatus::Issued)->setParameter('nc', DocumentType::CreditNote);
            $qb->andWhere($filter === 'incassate' ? 'd.paidAt IS NOT NULL' : 'd.paidAt IS NULL');
            if ($filter === 'scadute') {
                $qb->andWhere('d.dueDate < :today')->setParameter('today', new \DateTimeImmutable('today'));
            }
        } elseif ($filter !== 'tutte') {
            throw new \InvalidArgumentException('Filtro non valido.');
        }

        return ['invoices' => array_map(fn (Invoice $i) => $this->invoice($i, false), $qb->getQuery()->getResult())];
    }

    private function getInvoice(array $a): array
    {
        return $this->invoice($this->find(Invoice::class, $a['invoice_id'] ?? 0, 'fattura'), true);
    }

    private function createInvoice(array $a): array
    {
        $quote = !empty($a['quote_id']) ? $this->find(Quote::class, $a['quote_id'], 'preventivo') : null;
        if (!$quote && empty($a['customer_id'])) {
            throw new \InvalidArgumentException('Indica customer_id oppure quote_id.');
        }
        $invoice = $this->workflow->draft($quote);
        if (!$quote && !isset($a['due_date'])) {
            // la scadenza predefinita dipende dal cliente, che la bozza vuota non conosce ancora
            $customer = $this->find(Customer::class, $a['customer_id'], 'cliente');
            $days = $customer->paymentDays ?? $this->company->get()->defaultPaymentDays;
            $base = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($a['date'] ?? '')) ?: $invoice->date;
            $invoice->dueDate = $base->modify("+$days days");
            $invoice->splitPayment = $customer->splitPayment;
        }

        return $this->saveInvoice($invoice, $a);
    }

    private function updateInvoice(array $a): array
    {
        $invoice = $this->find(Invoice::class, $a['invoice_id'] ?? 0, 'fattura');
        if (!$invoice->isEditable()) {
            throw new \DomainException('La fattura n. '.$invoice->label().' è emessa e non si può modificare: per correggerla serve una nota di credito.');
        }

        return $this->saveInvoice($invoice, $a);
    }

    private function saveInvoice(Invoice $invoice, array $a): array
    {
        $data = $this->documentData($invoice, $a) + [
            'paymentMethod' => (string) ($a['payment_method'] ?? $invoice->paymentMethod->value),
            'dueDate' => array_key_exists('due_date', $a) ? (string) $a['due_date'] : $invoice->dueDate?->format('Y-m-d'),
            'splitPayment' => $invoice->splitPayment,
            'cig' => array_key_exists('cig', $a) ? (string) $a['cig'] : $invoice->cig,
            'cup' => array_key_exists('cup', $a) ? (string) $a['cup'] : $invoice->cup,
            'orderNumber' => array_key_exists('order_number', $a) ? (string) $a['order_number'] : $invoice->orderNumber,
            'orderDate' => $invoice->orderDate?->format('Y-m-d'),
        ];
        if ($errors = $this->documents->handle($invoice, $data)) {
            $this->em->clear();
            throw new \DomainException('Fattura non salvata. '.implode(' ', $errors));
        }
        $this->workflow->refreshAfterEdit($invoice);
        $this->em->persist($invoice);
        $this->em->flush();

        return $this->invoice($invoice, true);
    }

    private function issueInvoice(array $a): array
    {
        $invoice = $this->find(Invoice::class, $a['invoice_id'] ?? 0, 'fattura');
        if (!$invoice->isDraft()) {
            throw new \DomainException('La fattura è già stata emessa con il n. '.$invoice->label().'.');
        }
        $this->workflow->issue($invoice);

        return $this->invoice($invoice, true);
    }

    private function sendInvoice(array $a): array
    {
        $invoice = $this->find(Invoice::class, $a['invoice_id'] ?? 0, 'fattura');
        $this->workflow->sendToSdi($invoice);

        return $this->invoice($invoice, false);
    }

    private function registerPayment(array $a): array
    {
        $invoice = $this->find(Invoice::class, $a['invoice_id'] ?? 0, 'fattura');
        $this->payments->register(
            $invoice, isset($a['amount']) ? $this->money($a['amount'], 2) : $invoice->residual(),
            $this->date($a['paid_on'] ?? null, 'paid_on') ?? new \DateTimeImmutable('today'),
            isset($a['method']) ? (PaymentMethod::tryFrom((string) $a['method']) ?? throw new \InvalidArgumentException('Metodo di pagamento non valido.')) : $invoice->paymentMethod,
            mb_substr(trim((string) ($a['transaction_id'] ?? '')), 0, 100) ?: null, trim((string) ($a['notes'] ?? '')) ?: null, $this->actor?->getName().' (assistente AI)',
        );

        return $this->invoice($invoice, false);
    }

    private function listPayments(array $a): array
    {
        $from = $this->date($a['from'] ?? null, 'from') ?? new \DateTimeImmutable('first day of january this year');
        $to = $this->date($a['to'] ?? null, 'to') ?? new \DateTimeImmutable('last day of december this year');
        $qb = $this->em->createQueryBuilder()->select('p', 'i', 'c')->from(Payment::class, 'p')->join('p.invoice', 'i')->join('i.customer', 'c')
            ->where('p.date BETWEEN :f AND :t')->setParameter('f', $from)->setParameter('t', $to)->orderBy('p.date', 'DESC')->setMaxResults(500);
        if (!empty($a['invoice_id'])) {
            $qb->andWhere('p.invoice = :i')->setParameter('i', (int) $a['invoice_id']);
        }
        $total = '0.00';
        $rows = [];
        foreach ($qb->getQuery()->getResult() as $p) {
            $total = bcadd($total, $p->amount, 2);
            $rows[] = ['date' => $p->date->format('Y-m-d'), 'amount' => $p->amount, 'method' => $p->method->label(), 'transaction_id' => $p->transactionId, 'notes' => $p->notes,
                'invoice' => ['id' => $p->invoice->getId(), 'number' => $p->invoice->label()], 'customer' => $p->invoice->customer->name];
        }

        return ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'total' => $total, 'payments' => $rows];
    }

    private function createCreditNote(array $a): array
    {
        $source = $this->find(Invoice::class, $a['invoice_id'] ?? 0, 'fattura');
        if ($source->isDraft() || $source->isCreditNote()) {
            throw new \DomainException('La nota di credito si crea solo da una fattura emessa.');
        }
        $note = $this->workflow->creditNote($source);
        $this->em->persist($note);
        $this->em->flush();

        return $this->invoice($note, true);
    }

    // ---- contratti e spese

    private function listContracts(array $a): array
    {
        $criteria = !empty($a['customer_id']) ? ['customer' => (int) $a['customer_id']] : [];

        return ['contracts' => array_map(fn (Contract $c) => $this->contract($c), $this->em->getRepository(Contract::class)->findBy($criteria, ['createdAt' => 'DESC'], 200))];
    }

    private function createContract(array $a): array
    {
        $contract = new Contract($this->find(Customer::class, $a['customer_id'] ?? 0, 'cliente'));
        $contract->title = mb_substr(trim((string) ($a['title'] ?? '')), 0, 200);
        $contract->reference = mb_substr(trim((string) ($a['reference'] ?? '')), 0, 60) ?: null;
        $contract->status = ContractStatus::tryFrom((string) ($a['status'] ?? 'bozza')) ?? throw new \InvalidArgumentException('Stato non valido: usa bozza, firmato o concluso.');
        $contract->signedAt = $this->date($a['signed_on'] ?? null, 'signed_on');
        $contract->startDate = $this->date($a['start_date'] ?? null, 'start_date');
        $contract->endDate = $this->date($a['end_date'] ?? null, 'end_date');
        $contract->notes = trim((string) ($a['notes'] ?? '')) ?: null;
        if ($contract->title === '') {
            throw new \InvalidArgumentException('Indica il titolo del contratto.');
        }
        if ($contract->status !== ContractStatus::Draft && !$contract->signedAt) {
            throw new \InvalidArgumentException('Per un contratto firmato o concluso indica signed_on.');
        }
        if ($contract->startDate && $contract->endDate && $contract->endDate < $contract->startDate) {
            throw new \InvalidArgumentException('La scadenza non può venire prima dell\'inizio.');
        }
        $this->em->persist($contract);
        $this->em->flush();

        return $this->contract($contract);
    }

    private function listExpenseCategories(): array
    {
        return ['categories' => array_map(fn (ExpenseCategory $c) => ['id' => $c->getId(), 'name' => $c->name, 'active' => $c->active], $this->em->getRepository(ExpenseCategory::class)->findBy([], ['name' => 'ASC']))];
    }

    private function listExpenses(array $a): array
    {
        $from = $this->date($a['from'] ?? null, 'from') ?? new \DateTimeImmutable('first day of january this year');
        $to = $this->date($a['to'] ?? null, 'to') ?? new \DateTimeImmutable('last day of december this year');
        $qb = $this->em->createQueryBuilder()->select('e')->from(Expense::class, 'e')->where('e.date BETWEEN :from AND :to')->setParameter('from', $from)->setParameter('to', $to)->orderBy('e.date', 'DESC');
        if (!empty($a['category_id'])) {
            $qb->andWhere('e.category = :cat')->setParameter('cat', (int) $a['category_id']);
        }
        if (!empty($a['customer_id'])) {
            $qb->andWhere('e.customer = :cu')->setParameter('cu', (int) $a['customer_id']);
        }
        $all = $qb->getQuery()->getResult();
        $total = '0';
        $byCategory = [];
        foreach ($all as $e) {
            $total = bcadd($total, $e->grossAmount, 2);
            $name = $e->category?->name ?? 'Senza categoria';
            $byCategory[$name] = bcadd($byCategory[$name] ?? '0', $e->grossAmount, 2);
        }

        return [
            'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'count' => count($all), 'total' => $total, 'by_category' => $byCategory,
            'expenses' => array_map(fn (Expense $e) => $this->expense($e), array_slice($all, 0, $this->limit($a, 100))),
        ];
    }

    private function createExpense(array $a): array
    {
        $expense = new Expense();
        $expense->date = $this->date($a['date'] ?? null, 'date') ?? throw new \InvalidArgumentException('Indica la data della spesa.');
        $expense->supplier = mb_substr(trim((string) ($a['supplier'] ?? '')), 0, 200) ?: null;
        $expense->description = mb_substr(trim((string) ($a['description'] ?? '')), 0, 300) ?: null;
        $expense->documentNumber = mb_substr(trim((string) ($a['document_number'] ?? '')), 0, 60) ?: null;
        $expense->notes = trim((string) ($a['notes'] ?? '')) ?: null;
        $expense->grossAmount = $this->money($a['total'] ?? null, 2);
        $expense->vatAmount = $this->money($a['vat'] ?? 0, 2);
        if (bccomp($expense->grossAmount, '0', 2) <= 0) {
            throw new \InvalidArgumentException('Indica il totale della spesa, maggiore di zero.');
        }
        if (bccomp($expense->vatAmount, '0', 2) < 0 || bccomp($expense->vatAmount, $expense->grossAmount, 2) > 0) {
            throw new \InvalidArgumentException('L\'IVA deve essere compresa tra zero e il totale.');
        }
        $expense->category = !empty($a['category_id']) ? $this->find(ExpenseCategory::class, $a['category_id'], 'categoria') : null;
        $expense->customer = !empty($a['customer_id']) ? $this->find(Customer::class, $a['customer_id'], 'cliente') : null;
        $this->em->persist($expense);
        $this->em->flush();

        return $this->expense($expense);
    }

    // ---- strumenti interni

    /**
     * Dati nel formato del modulo: i campi non indicati restano quelli già presenti nel documento.
     *
     * @return array<string, mixed>
     */
    private function documentData(AbstractDocument $doc, array $a): array
    {
        $vat = $this->company->get()->defaultVatRate;
        if (array_key_exists('lines', $a)) {
            if (!is_array($a['lines']) || !$a['lines']) {
                throw new \InvalidArgumentException('Indica almeno una riga in lines.');
            }
            $lines = [];
            foreach ($a['lines'] as $n => $row) {
                if (!is_array($row)) {
                    throw new \InvalidArgumentException('Ogni riga deve essere un oggetto.');
                }
                $service = !empty($row['service_id']) ? $this->find(Service::class, $row['service_id'], 'servizio del listino') : null;
                $price = $row['unit_price'] ?? $service?->unitPrice;
                if ($price === null) {
                    throw new \InvalidArgumentException(sprintf('Riga %d: indica unit_price oppure service_id.', $n + 1));
                }
                $lines[] = [
                    'description' => (string) ($row['description'] ?? $service?->description ?? ''),
                    'quantity' => $this->money($row['quantity'] ?? 1, 3),
                    'unit' => (string) ($row['unit'] ?? $service?->unit ?? ''),
                    'unitPrice' => $this->money($price, 4),
                    'discount' => $this->money($row['discount_percent'] ?? 0, 2),
                    'vatRate' => $this->money($row['vat_rate'] ?? $service?->vatRate ?? $vat, 2),
                    'nature' => (string) ($row['nature'] ?? ''),
                ];
            }
        } else {
            $lines = [];
            foreach ($doc->getLines() as $line) {
                $lines[] = ['description' => $line->description, 'quantity' => $line->quantity, 'unit' => (string) $line->unit, 'unitPrice' => $line->unitPrice, 'discount' => $line->discount, 'vatRate' => $line->vatRate, 'nature' => (string) $line->nature?->value];
            }
        }
        foreach (['date', 'valid_until', 'due_date'] as $key) {
            $this->date($a[$key] ?? null, $key);
        }

        return [
            'customer' => (int) ($a['customer_id'] ?? $doc->customer?->getId()),
            'date' => (string) ($a['date'] ?? $doc->date?->format('Y-m-d')),
            'subject' => array_key_exists('subject', $a) ? (string) $a['subject'] : $doc->subject,
            'notes' => array_key_exists('notes', $a) ? (string) $a['notes'] : $doc->notes,
            'lines' => $lines,
        ];
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function find(string $class, mixed $id, string $what): object
    {
        return $this->em->find($class, (int) $id) ?? throw new \InvalidArgumentException(sprintf('Nessun %s con identificativo %s.', $what, json_encode($id)));
    }

    private function date(mixed $value, string $field): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
        if (!$date || $date->format('Y-m-d') !== (string) $value) {
            throw new \InvalidArgumentException(sprintf('%s: la data deve essere nel formato AAAA-MM-GG.', $field));
        }

        return $date;
    }

    private function money(mixed $value, int $scale): string
    {
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException('Gli importi e le quantità devono essere numeri.');
        }

        return number_format((float) $value, $scale, '.', '');
    }

    private function limit(array $a, int $default): int
    {
        return max(1, min(200, (int) ($a['limit'] ?? $default)));
    }

    private function assertValid(object $entity): void
    {
        $errors = [];
        foreach ($this->validator->validate($entity) as $violation) {
            $errors[] = $violation->getPropertyPath().': '.$violation->getMessage();
        }
        if ($errors) {
            $this->em->clear();
            throw new \DomainException('Dati non validi. '.implode(' ', $errors));
        }
    }

    private function customer(Customer $c): array
    {
        return [
            'id' => $c->getId(), 'type' => $c->type->value, 'name' => $c->name, 'vat_number' => $c->vatNumber, 'tax_code' => $c->taxCode,
            'address' => $c->address, 'postal_code' => $c->postalCode, 'city' => $c->city, 'province' => $c->province, 'country' => $c->country,
            'sdi_code' => $c->sdiCode, 'pec' => $c->pec, 'email' => $c->email, 'phone' => $c->phone, 'contact_name' => $c->contactName,
            'split_payment' => $c->splitPayment, 'payment_days' => $c->paymentDays, 'notes' => $c->notes, 'url' => $this->appUrl.'/clienti/'.$c->getId(),
        ];
    }

    private function lines(AbstractDocument $doc): array
    {
        $out = [];
        foreach ($doc->getLines() as $l) {
            $out[] = ['description' => $l->description, 'quantity' => $l->quantity, 'unit' => $l->unit, 'unit_price' => $l->unitPrice, 'discount_percent' => $l->discount, 'vat_rate' => $l->vatRate, 'nature' => $l->nature?->value, 'net' => $l->net()];
        }

        return $out;
    }

    private function quote(Quote $q, bool $full): array
    {
        $data = [
            'id' => $q->getId(), 'number' => $q->label(), 'date' => $q->date?->format('Y-m-d'), 'customer' => ['id' => $q->customer->getId(), 'name' => $q->customer->name],
            'subject' => $q->subject, 'status' => $q->status->value, 'valid_until' => $q->validUntil?->format('Y-m-d'), 'expired' => $q->isExpired(),
            'net_total' => $q->netTotal, 'vat_total' => $q->vatTotal, 'gross_total' => $q->grossTotal,
            'url' => $this->appUrl.'/preventivi/'.$q->getId(), 'pdf_url' => $this->appUrl.'/preventivi/'.$q->getId().'/pdf',
        ];

        return $full ? $data + ['notes' => $q->notes, 'terms' => $q->terms, 'lines' => $this->lines($q)] : $data;
    }

    private function invoice(Invoice $i, bool $full): array
    {
        $data = [
            'id' => $i->getId(), 'number' => $i->label(), 'kind' => $i->isCreditNote() ? 'nota_di_credito' : 'fattura', 'credits_invoice_id' => $i->relatedInvoice?->getId(), 'status' => $i->isDraft() ? 'bozza' : 'emessa',
            'date' => $i->date?->format('Y-m-d'), 'customer' => ['id' => $i->customer->getId(), 'name' => $i->customer->name], 'subject' => $i->subject,
            'net_total' => $i->netTotal, 'vat_total' => $i->vatTotal, 'gross_total' => $i->grossTotal, 'amount_due' => $i->amountDue, 'paid' => $i->paidTotal(), 'credited' => $i->creditedTotal(), 'residual' => $i->isDraft() ? null : $i->residual(),
            'due_date' => $i->dueDate?->format('Y-m-d'), 'paid_on' => $i->paidAt?->format('Y-m-d'), 'overdue' => $i->isOverdue(),
            'sdi_status' => $i->isDraft() ? null : $i->sdiStatus->value, 'sdi_message' => $i->sdiMessage,
            'url' => $this->appUrl.'/fatture/'.$i->getId(), 'pdf_url' => $this->appUrl.'/fatture/'.$i->getId().'/pdf',
        ];
        if (!$full) {
            return $data;
        }

        return $data + [
            'payment_method' => $i->paymentMethod->value, 'split_payment' => $i->splitPayment, 'cig' => $i->cig, 'cup' => $i->cup, 'order_number' => $i->orderNumber,
            'notes' => $i->notes, 'lines' => $this->lines($i), 'problems_before_issue' => $i->isDraft() ? $this->workflow->problems($i) : [],
        ];
    }

    private function contract(Contract $c): array
    {
        return [
            'id' => $c->getId(), 'customer' => ['id' => $c->customer->getId(), 'name' => $c->customer->name], 'title' => $c->title, 'reference' => $c->reference, 'status' => $c->status->value,
            'signed_on' => $c->signedAt?->format('Y-m-d'), 'start_date' => $c->startDate?->format('Y-m-d'), 'end_date' => $c->endDate?->format('Y-m-d'),
            'expired' => $c->isExpired(), 'has_document' => $c->storedFile !== null, 'notes' => $c->notes, 'url' => $this->appUrl.'/contratti/'.$c->getId(),
        ];
    }

    private function expense(Expense $e): array
    {
        return [
            'id' => $e->getId(), 'date' => $e->date->format('Y-m-d'), 'supplier' => $e->supplier, 'description' => $e->description, 'document_number' => $e->documentNumber,
            'category' => $e->category?->name, 'customer' => $e->customer ? ['id' => $e->customer->getId(), 'name' => $e->customer->name] : null,
            'net' => $e->netAmount(), 'vat' => $e->vatAmount, 'total' => $e->grossAmount, 'has_document' => $e->storedFile !== null, 'to_review' => $e->toReview,
            'notes' => $e->notes, 'url' => $this->appUrl.'/spese/'.$e->getId(),
        ];
    }
}
