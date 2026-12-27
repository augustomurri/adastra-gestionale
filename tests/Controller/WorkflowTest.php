<?php

namespace App\Tests\Controller;

use App\Entity\Company;
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\Quote;
use App\Entity\User;
use App\Enum\InvoiceStatus;
use App\Enum\SdiStatus;
use App\Service\FatturaPaXmlBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Percorso completo: cliente, preventivo, fattura, emissione, XML, PDF, incasso, nota di credito. */
class WorkflowTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConfiguration()->setUseSchemaEditorApi(true);
        $tool = new SchemaTool($this->em);
        $meta = $this->em->getMetadataFactory()->getAllMetadata();
        self::assertStringEndsWith('_test', (string) $this->em->getConnection()->getDatabase());
        $tool->dropDatabase();
        $tool->createSchema($meta);

        $company = new Company();
        $company->name = 'Soluzione Marketing e Innovazione s.r.l.';
        $company->vatNumber = $company->taxCode = '03142900731';
        $company->address = 'Via Regina Elena 50';
        $company->postalCode = '74121';
        $company->city = 'Taranto';
        $company->province = 'TA';
        $company->reaOffice = 'TA';
        $company->reaNumber = '378954';
        $company->shareCapital = '10000.00';
        $company->iban = 'IT60X0542811101000000123456';
        $company->phone = '0421 325683';
        $company->email = 'info@adastradesign.it';
        $user = (new User())->setEmail('test@example.com')->setName('Test')->setPassword('x');
        $this->em->persist($company);
        $this->em->persist($user);
        $this->em->flush();
        $this->client->loginUser($user);
    }

    private function token(): string
    {
        $crawler = $this->client->getCrawler();

        return $crawler->filter('input[name="_token"]')->first()->attr('value');
    }

    public function testLoginIsRequired(): void
    {
        $this->client->getCookieJar()->clear();
        static::ensureKernelShutdown();
        $anonymous = static::createClient();
        $anonymous->request('GET', '/fatture');
        self::assertResponseRedirects('/login');
        $anonymous->request('GET', '/login');
        self::assertResponseIsSuccessful();
    }

    public function testFullFlow(): void
    {
        // Pagine vuote
        foreach (['/', '/clienti', '/preventivi', '/fatture', '/impostazioni', '/impostazioni/numerazione', '/impostazioni/utenti', '/impostazioni/utenti/nuovo'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }

        // Cliente (PA con scissione dei pagamenti)
        $this->client->request('GET', '/clienti/nuovo');
        $this->client->submitForm('Salva cliente', [
            'customer[type]' => 'pa',
            'customer[name]' => 'Comune di Esempio',
            'customer[taxCode]' => '00339370272',
            'customer[address]' => 'Piazza Municipio 1',
            'customer[postalCode]' => '30027',
            'customer[city]' => 'San Donà di Piave',
            'customer[province]' => 've',
            'customer[sdiCode]' => 'ufabcd',
            'customer[splitPayment]' => true,
            'customer[paymentDays]' => 60,
        ]);
        self::assertResponseRedirects();
        $customer = $this->em->getRepository(Customer::class)->findOneBy([]);
        self::assertSame('VE', $customer->province);
        self::assertSame('UFABCD', $customer->sdiCode);
        self::assertSame([], $customer->invoicingProblems());
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Preventivo
        $this->client->request('GET', '/preventivi/nuovo?cliente='.$customer->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/preventivi/nuovo', [
            '_token' => $this->token(),
            'customer' => $customer->getId(),
            'date' => date('Y-m-d'),
            'validUntil' => date('Y-m-d', strtotime('+30 days')),
            'subject' => 'Ricerca e mappatura sottoservizi – via Roma',
            'lines' => [
                ['description' => "Indagine georadar “GPR”\ncon restituzione cartografica", 'quantity' => '2,5', 'unit' => 'giorni', 'unitPrice' => '1.200,00', 'discount' => '10', 'vatRate' => '22'],
                ['description' => 'Rilievo topografico', 'quantity' => '', 'unit' => 'a corpo', 'unitPrice' => '850', 'discount' => '', 'vatRate' => '22'],
                ['description' => '', 'quantity' => '1', 'unitPrice' => '', 'vatRate' => '22'],
            ],
        ]);
        self::assertResponseRedirects();
        $quote = $this->em->getRepository(Quote::class)->findOneBy([]);
        self::assertSame(1, $quote->number);
        self::assertCount(2, $quote->getLines());
        self::assertSame('3550.00', $quote->netTotal);
        self::assertSame('4331.00', $quote->grossTotal);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/preventivi/'.$quote->getId().'/pdf');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF', $this->client->getResponse()->getContent());

        // Preventivo senza righe: errore, niente salvataggio
        $this->client->request('GET', '/preventivi/nuovo');
        $this->client->request('POST', '/preventivi/nuovo', ['_token' => $this->token(), 'customer' => $customer->getId(), 'date' => date('Y-m-d')]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.flash.error', 'Aggiungi almeno una riga');

        // Fattura dal preventivo
        $crawler = $this->client->request('GET', '/fatture/nuova?preventivo='.$quote->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('#lines tbody tr'));
        self::assertNotNull($crawler->filter('#splitPayment')->attr('checked'));
        $form = $crawler->selectButton('Salva bozza')->form();
        $form['cig'] = 'B1234567AB';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em->clear();
        $invoice = $this->em->getRepository(Invoice::class)->findOneBy([]);
        self::assertNull($invoice->number);
        self::assertSame('3550.00', $invoice->amountDue, 'con la scissione dei pagamenti il cliente paga solo l\'imponibile');
        self::assertSame($quote->getId(), $invoice->quote->getId());
        $id = $invoice->getId();

        $this->client->request('GET', "/fatture/$id/xml");
        self::assertResponseStatusCodeSame(404);

        // Emissione
        $this->client->request('GET', "/fatture/$id");
        $this->client->request('POST', "/fatture/$id/emetti", ['_token' => $this->token()]);
        self::assertResponseRedirects("/fatture/$id");
        $this->em->clear();
        $invoice = $this->em->find(Invoice::class, $id);
        self::assertSame(InvoiceStatus::Issued, $invoice->status);
        self::assertSame(1, $invoice->number);
        self::assertSame('Comune di Esempio', $invoice->customerSnapshot['name']);

        // XML valido per lo schema dell'Agenzia delle Entrate
        $this->client->request('GET', "/fatture/$id/xml");
        self::assertResponseIsSuccessful();
        $xml = $this->client->getResponse()->getContent();
        self::assertSame([], static::getContainer()->get(FatturaPaXmlBuilder::class)->validate($xml));
        self::assertStringContainsString('versione="FPA12"', $xml);
        self::assertStringContainsString('<CodiceDestinatario>UFABCD</CodiceDestinatario>', $xml);
        self::assertStringContainsString('<EsigibilitaIVA>S</EsigibilitaIVA>', $xml);
        self::assertStringContainsString('<CodiceCIG>B1234567AB</CodiceCIG>', $xml);
        self::assertStringContainsString('<ImportoTotaleDocumento>4331.00</ImportoTotaleDocumento>', $xml);
        self::assertStringContainsString('<ImportoPagamento>3550.00</ImportoPagamento>', $xml);
        self::assertStringContainsString('<Numero>1/'.date('Y').'</Numero>', $xml);
        self::assertStringContainsString('Indagine georadar "GPR" con restituzione', $xml);
        self::assertMatchesRegularExpression('/filename="?IT03142900731_[0-9A-Z]{5}\.xml/', $this->client->getResponse()->headers->get('Content-Disposition'));

        $this->client->request('GET', "/fatture/$id/pdf");
        self::assertStringStartsWith('%PDF', $this->client->getResponse()->getContent());

        // Una fattura emessa non si modifica né si elimina
        $this->client->request('GET', "/fatture/$id/modifica");
        self::assertResponseRedirects("/fatture/$id");
        $this->client->request('GET', "/fatture/$id");
        self::assertResponseIsSuccessful();
        $token = $this->token();
        $this->client->request('POST', "/fatture/$id/elimina", ['_token' => $token]);
        self::assertNotNull($this->em->getRepository(Invoice::class)->find($id));

        // Senza intermediario l'invio dà errore e lo stato si registra a mano
        $this->client->request('POST', "/fatture/$id/invia", ['_token' => $token]);
        $this->em->clear();
        self::assertSame(SdiStatus::Error, $this->em->find(Invoice::class, $id)->sdiStatus);
        $this->client->request('POST', "/fatture/$id/esito", ['_token' => $token, 'status' => 'consegnata']);
        $this->em->clear();
        self::assertSame(SdiStatus::Delivered, $this->em->find(Invoice::class, $id)->sdiStatus);

        // Incasso
        $this->client->request('POST', "/fatture/$id/pagamento", ['_token' => $token, 'amount' => '1.000,00', 'date' => date('Y-m-d'), 'method' => 'MP05', 'transactionId' => 'TRN123', 'notes' => 'acconto']);
        $this->em->clear();
        $partial = $this->em->find(Invoice::class, $id);
        self::assertFalse($partial->isPaid());
        self::assertSame('2550.00', $partial->residual());
        $this->client->request('POST', "/fatture/$id/pagamento", ['_token' => $token, 'amount' => '9999', 'date' => date('Y-m-d')]);
        $this->em->clear();
        self::assertCount(1, $this->em->find(Invoice::class, $id)->getPayments(), 'oltre il residuo: rifiutato');
        $this->client->request('POST', "/fatture/$id/pagamento", ['_token' => $token, 'amount' => '2550', 'date' => date('Y-m-d'), 'method' => 'MP08']);
        $this->em->clear();
        self::assertTrue($this->em->find(Invoice::class, $id)->isPaid());
        $this->client->request('GET', '/pagamenti');
        self::assertSelectorTextContains('tbody', 'TRN123');
        self::assertSelectorTextContains('tfoot', '3.550,00');
        $this->client->request('GET', '/pagamenti/esporta.csv');
        self::assertStringContainsString('TRN123;acconto;1000,00', $this->client->getResponse()->getContent());

        // Nota di credito: prende il numero successivo
        $this->client->request('POST', "/fatture/$id/nota-di-credito", ['_token' => $token]);
        self::assertResponseRedirects();
        $this->em->clear();
        $note = $this->em->getRepository(Invoice::class)->findOneBy(['relatedInvoice' => $id]);
        $this->client->request('POST', '/fatture/'.$note->getId().'/emetti', ['_token' => $token]);
        $this->em->clear();
        $note = $this->em->find(Invoice::class, $note->getId());
        self::assertSame(2, $note->number);
        $xml = static::getContainer()->get(FatturaPaXmlBuilder::class)->build($note);
        self::assertStringContainsString('<TipoDocumento>TD04</TipoDocumento>', $xml);
        self::assertStringContainsString('<DatiFattureCollegate>', $xml);
        self::assertSame([], static::getContainer()->get(FatturaPaXmlBuilder::class)->validate($xml));
        $this->client->request('GET', '/fatture/note-di-credito');
        self::assertSelectorTextContains('tbody', 'n. 1/');
        $this->client->request('GET', '/fatture');
        self::assertCount(1, $this->client->getCrawler()->filter('table.list tbody tr'), 'le note di credito hanno il loro elenco');

        // Esportazione di gruppo
        $crawler = $this->client->request('GET', '/utilita/esporta');
        $this->client->request('POST', '/utilita/esporta', ['_token' => $crawler->filter('input[name="_token"]')->attr('value'), 'types' => ['fatture', 'note', 'preventivi', 'spese', 'pagamenti', 'clienti'], 'xml' => '1', 'from' => date('Y-01-01'), 'to' => date('Y-12-31')]);
        self::assertResponseIsSuccessful();
        $zip = new \ZipArchive();
        $archive = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($archive, $this->client->getInternalResponse()->getContent());
        self::assertTrue($zip->open($archive));
        $names = [];
        for ($k = 0; $k < $zip->numFiles; ++$k) {
            $names[] = $zip->getNameIndex($k);
        }
        self::assertCount(1, preg_grep('#^fatture/Fattura_\d{4}_0001_.+\.pdf$#', $names));
        self::assertCount(1, preg_grep('#^note-di-credito/Nota_di_credito_\d{4}_0002_.+\.pdf$#', $names));
        self::assertCount(1, preg_grep('#^fatture/xml/.+\.xml$#', $names));
        self::assertCount(1, preg_grep('#^preventivi/Preventivo_.+\.pdf$#', $names));
        foreach (['fatture/elenco.csv', 'spese/elenco.csv', 'pagamenti.csv', 'clienti.csv', 'LEGGIMI.txt'] as $expected) {
            self::assertContains($expected, $names);
        }
        self::assertStringStartsWith('%PDF', $zip->getFromName(current(preg_grep('#^fatture/Fattura_#', $names))));
        self::assertStringContainsString('TRN123', $zip->getFromName('pagamenti.csv'));
        $this->client->request('POST', '/utilita/esporta', ['_token' => $crawler->filter('input[name="_token"]')->attr('value'), 'from' => '2026-12-31', 'to' => '2026-01-01', 'types' => ['spese']]);
        self::assertSelectorTextContains('.flash.error', 'dopo quella di fine');

        // Elenchi e riepilogo con dati
        foreach (['/', '/fatture', '/fatture?filtro=da-incassare', '/fatture?filtro=scadute', '/fatture?filtro=da-inviare&q=comune', '/preventivi?stato=bozza&q=1', '/clienti?q=esempio', '/clienti/'.$customer->getId()] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
    }

    public function testCustomerWithMissingDataBlocksIssue(): void
    {
        $customer = new Customer();
        $customer->name = 'Mario Rossi';
        $this->em->persist($customer);
        $this->em->flush();

        $this->client->request('GET', '/fatture/nuova');
        $this->client->request('POST', '/fatture/nuova', [
            '_token' => $this->token(), 'customer' => $customer->getId(), 'date' => date('Y-m-d'), 'paymentMethod' => 'MP05',
            'lines' => [['description' => 'Consulenza', 'quantity' => '1', 'unitPrice' => '100', 'vatRate' => '0']],
        ]);
        self::assertResponseStatusCodeSame(422, 'IVA 0% senza natura');

        $this->client->request('POST', '/fatture/nuova', [
            '_token' => $this->token(), 'customer' => $customer->getId(), 'date' => date('Y-m-d'), 'paymentMethod' => 'MP05',
            'lines' => [['description' => 'Consulenza', 'quantity' => '1', 'unitPrice' => '100', 'vatRate' => '0', 'nature' => 'N4']],
        ]);
        self::assertResponseRedirects();
        $invoice = $this->em->getRepository(Invoice::class)->findOneBy([]);
        self::assertTrue($invoice->stampDuty);

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.notice', 'partita IVA o codice fiscale');
        self::assertCount(0, $crawler->selectButton('Emetti fattura'));
        $this->client->request('POST', '/fatture/'.$invoice->getId().'/emetti', ['_token' => $this->token()]);
        $this->em->clear();
        self::assertNull($this->em->find(Invoice::class, $invoice->getId())->number);
    }
}
