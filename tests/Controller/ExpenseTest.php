<?php

namespace App\Tests\Controller;

use App\Entity\Company;
use App\Entity\Customer;
use App\Entity\Expense;
use App\Entity\ExpenseCategory;
use App\Entity\User;
use App\Service\Expense\ExpenseDraft;
use App\Service\Expense\ExpenseReader;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Spese: caricamento con lettura automatica (simulata), controllo, filtri, esportazioni. */
class ExpenseTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConfiguration()->setUseSchemaEditorApi(true);
        $tool = new SchemaTool($this->em);
        self::assertStringEndsWith('_test', (string) $this->em->getConnection()->getDatabase());
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $company = new Company();
        $company->name = 'Soluzione Marketing e Innovazione s.r.l.';
        $user = (new User())->setEmail('staff@example.com')->setName('Staff')->setPassword('x');
        $customer = new Customer();
        $customer->name = 'Masseria Esempio';
        foreach ([$company, $user, $customer, new ExpenseCategory('Hosting e domini'), new ExpenseCategory('Ristoranti')] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();
        $this->client->loginUser($user);
    }

    private function token(): string
    {
        return $this->client->getCrawler()->filter('input[name="_token"]')->first()->attr('value');
    }

    private function pdf(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

        return new UploadedFile($path, 'fattura aruba.pdf', 'application/pdf', null, true);
    }

    public function testDraftKeepsOnlyReliableValues(): void
    {
        $d = ExpenseDraft::fromArray(['supplier' => ' Aruba S.p.A. ', 'date' => '2026-11-03', 'document_number' => '', 'description' => 'Hosting', 'total' => 121.999, 'vat' => 22, 'currency' => 'EUR', 'category' => 'Hosting e domini']);
        self::assertSame('Aruba S.p.A.', $d->supplier);
        self::assertSame('2026-11-03', $d->date->format('Y-m-d'));
        self::assertNull($d->documentNumber);
        self::assertSame('122.00', $d->total);
        self::assertSame('22.00', $d->vat);

        $bad = ExpenseDraft::fromArray(['date' => '03/11/2026', 'total' => 0, 'vat' => 50, 'supplier' => '']);
        self::assertNull($bad->date);
        self::assertNull($bad->total);
        self::assertNull($bad->supplier);
        self::assertNull(ExpenseDraft::fromArray(['total' => 10, 'vat' => 30])->vat, 'IVA maggiore del totale: scartata');
        self::assertNull(ExpenseDraft::fromArray(['date' => '2090-01-01'])->date, 'data nel futuro: scartata');
    }

    public function testUploadReadReviewAndExport(): void
    {
        $reader = new class('key', new NullLogger()) extends ExpenseReader {
            public array $seen = [];

            public function read(string $path, string $mimeType, array $categories): ExpenseDraft|string
            {
                $this->seen = [$mimeType, $categories, is_file($path)];

                return ExpenseDraft::fromArray(['supplier' => 'Aruba S.p.A.', 'date' => '2026-11-03', 'document_number' => 'FT-881', 'description' => 'Hosting annuale', 'total' => 122, 'vat' => 22, 'currency' => 'EUR', 'category' => 'hosting e domini']);
            }
        };
        static::getContainer()->set(ExpenseReader::class, $reader);

        $this->client->request('GET', '/spese');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#drop', 'letti in automatico');
        $this->client->request('POST', '/spese/carica', ['_token' => $this->token()], ['file' => $this->pdf()]);
        self::assertResponseRedirects();
        self::assertSame(['application/pdf', ['Hosting e domini', 'Ristoranti'], true], $reader->seen);

        $expense = $this->em->getRepository(Expense::class)->findOneBy([]);
        self::assertTrue($expense->toReview);
        self::assertSame('Aruba S.p.A.', $expense->supplier);
        self::assertSame('122.00', $expense->grossAmount);
        self::assertSame('100.00', $expense->netAmount());
        self::assertSame('Hosting e domini', $expense->category->name);
        self::assertSame('2026-11-03', $expense->date->format('Y-m-d'));

        // Scheda precompilata, con il documento accanto
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('122,00', $crawler->filter('#grossAmount')->attr('value'));
        self::assertCount(1, $crawler->filter('.doc-preview iframe'));
        $this->client->request('GET', '/spese/'.$expense->getId().'/documento');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

        // Correzione a mano e conferma
        $customer = $this->em->getRepository(Customer::class)->findOneBy([]);
        $this->client->request('GET', '/spese/'.$expense->getId());
        $this->client->request('POST', '/spese/'.$expense->getId(), [
            '_token' => $this->token(), 'date' => '2026-11-04', 'supplier' => 'Aruba S.p.A.', 'description' => 'Hosting annuale', 'documentNumber' => 'FT-881',
            'grossAmount' => '1.220,00', 'vatAmount' => '220', 'category' => $expense->category->getId(), 'customer' => $customer->getId(),
        ]);
        self::assertResponseRedirects('/spese');
        $this->em->clear();
        $expense = $this->em->getRepository(Expense::class)->findOneBy([]);
        self::assertFalse($expense->toReview);
        self::assertSame('1220.00', $expense->grossAmount);
        self::assertSame('Masseria Esempio', $expense->customer->name);

        // Spesa senza documento, importo mancante: errore
        $this->client->request('GET', '/spese/nuova');
        $this->client->request('POST', '/spese/nuova', ['_token' => $this->token(), 'date' => '2026-12-01', 'supplier' => 'Bar']);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/spese/nuova', ['_token' => $this->token(), 'date' => '2026-12-01', 'supplier' => 'Trattoria', 'grossAmount' => '45,50']);
        self::assertResponseRedirects('/spese');

        // Elenco filtrato e totali
        $this->client->request('GET', '/spese?dal=2026-11-01&al=2026-11-30');
        self::assertSelectorTextContains('tfoot', '1 spesa');
        self::assertSelectorTextContains('tfoot', '1.220,00');
        $this->client->request('GET', '/spese?dal=2026-01-01&al=2026-12-31&categoria=-1');
        self::assertSelectorTextContains('tbody', 'Trattoria');
        self::assertStringNotContainsString('Aruba', $this->client->getCrawler()->filter('tbody')->text());

        // Esportazioni per il commercialista
        $this->client->request('GET', '/spese/esporta.csv?dal=2026-01-01&al=2026-12-31');
        $csv = $this->client->getInternalResponse()->getContent();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Data;Fornitore', $csv);
        self::assertStringContainsString('04/11/2026;"Aruba S.p.A.";"Hosting annuale";FT-881;"Hosting e domini";"Masseria Esempio";1000,00;220,00;1220,00;2026-11-04_Aruba-S-p-A_1220,00_', $csv);
        $this->client->request('GET', '/spese/esporta.zip?dal=2026-01-01&al=2026-12-31');
        self::assertResponseIsSuccessful();
        $zip = new \ZipArchive();
        $archive = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($archive, $this->client->getInternalResponse()->getContent());
        self::assertTrue($zip->open($archive));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $names[] = $zip->getNameIndex($i);
        }
        self::assertContains('spese.csv', $names);
        self::assertCount(1, preg_grep('#^documenti/2026-11-04_Aruba-S-p-A_1220,00_\d+\.pdf$#', $names));

        // Categorie
        $this->client->request('GET', '/impostazioni/categorie-spese');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/impostazioni/categorie-spese', ['_token' => $this->token(), 'name' => 'Pubblicità']);
        self::assertResponseRedirects();
        self::assertNotNull($this->em->getRepository(ExpenseCategory::class)->findOneBy(['name' => 'Pubblicità']));
        $this->client->followRedirect();
        $this->client->request('POST', '/impostazioni/categorie-spese', ['_token' => $this->token(), 'id' => $expense->category->getId(), 'name' => 'Hosting e domini', 'delete' => '1']);
        $this->em->clear();
        self::assertFalse($this->em->getRepository(ExpenseCategory::class)->findOneBy(['name' => 'Hosting e domini'])->active, 'categoria usata: nascosta, non eliminata');

        // Eliminazione: sparisce anche il file
        $this->client->request('GET', '/spese/'.$expense->getId());
        $this->client->request('POST', '/spese/'.$expense->getId().'/elimina', ['_token' => $this->token()]);
        self::assertResponseRedirects('/spese');
        self::assertCount(1, $this->em->getRepository(Expense::class)->findAll());
    }

    public function testWithoutAiTheFormIsFilledByHand(): void
    {
        $this->client->request('GET', '/spese');
        self::assertSelectorTextContains('#drop', 'si compilano a mano');
        $this->client->request('POST', '/spese/carica', ['_token' => $this->token()], ['file' => $this->pdf()]);
        self::assertResponseRedirects();
        $expense = $this->em->getRepository(Expense::class)->findOneBy([]);
        self::assertFalse($expense->toReview);
        self::assertNotNull($expense->storedFile);
        // file non ammesso
        $bad = tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($bad, 'ciao');
        $this->client->request('GET', '/spese');
        $this->client->request('POST', '/spese/carica', ['_token' => $this->token()], ['file' => new UploadedFile($bad, 'nota.txt', 'text/plain', null, true)]);
        self::assertResponseRedirects('/spese');
        self::assertCount(1, $this->em->getRepository(Expense::class)->findAll());
    }
}
