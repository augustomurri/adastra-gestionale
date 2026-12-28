<?php

namespace App\Tests\Controller;

use App\Entity\Company;
use App\Entity\Contract;
use App\Entity\Customer;
use App\Entity\Service;
use App\Entity\User;
use App\Entity\VaultAccessLog;
use App\Entity\VaultEntry;
use App\Security\PasswordLink;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Contratti, listino, cassaforte con registro e area riservata del cliente. */
class PortalVaultTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $staff;
    private Customer $customer;
    private Customer $other;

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

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $company = new Company();
        $company->name = 'Soluzione Marketing e Innovazione s.r.l.';
        $company->vatNumber = $company->taxCode = '03142900731';
        $company->address = 'Via Regina Elena 50';
        $company->postalCode = '74121';
        $company->city = 'Taranto';
        $company->province = 'TA';
        $company->email = 'info@adastradesign.it';
        $this->staff = (new User())->setEmail('staff@example.com')->setName('Staff');
        $this->staff->setPassword($hasher->hashPassword($this->staff, 'password-staff'));
        $this->customer = new Customer();
        $this->customer->name = 'Masseria Esempio';
        $this->other = new Customer();
        $this->other->name = 'Altro Cliente';
        foreach ([$company, $this->staff, $this->customer, $this->other] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();
        $this->client->loginUser($this->staff);
    }

    private function token(): string
    {
        return $this->client->getCrawler()->filter('input[name="_token"]')->first()->attr('value');
    }

    private function json(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true);
    }

    public function testCatalogFillsQuoteForm(): void
    {
        $this->client->request('GET', '/impostazioni/servizi/nuovo');
        $this->client->request('POST', '/impostazioni/servizi/nuovo', [
            '_token' => $this->token(), 'name' => 'Sito web vetrina', 'category' => 'Siti web',
            'description' => "Progettazione e sviluppo sito vetrina\nfino a 6 pagine", 'unit' => 'a corpo', 'unitPrice' => '1.800,00', 'vatRate' => '22', 'active' => '1',
        ]);
        self::assertResponseRedirects('/impostazioni/servizi');
        $service = $this->em->getRepository(Service::class)->findOneBy([]);
        self::assertSame('1800.0000', $service->unitPrice);

        $crawler = $this->client->request('GET', '/preventivi/nuovo');
        self::assertResponseIsSuccessful();
        $option = $crawler->filter('#service-pick option[value="'.$service->getId().'"]');
        self::assertCount(1, $option);
        self::assertSame('1800', $option->attr('data-price'));
        self::assertStringContainsString('fino a 6 pagine', $option->attr('data-description'));
        self::assertCount(1, $this->client->request('GET', '/fatture/nuova')->filter('#service-pick'));
    }

    public function testContractsVaultAndPortal(): void
    {
        $id = $this->customer->getId();

        // Contratto firmato con PDF
        $pdf = tempnam(sys_get_temp_dir(), 'ctr');
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
        $this->client->request('GET', "/clienti/$id/contratti/nuovo");
        self::assertResponseIsSuccessful();
        $this->client->request('POST', "/clienti/$id/contratti/nuovo", [
            '_token' => $this->token(), 'title' => 'Gestione social 2027', 'status' => 'firmato', 'signedAt' => '2026-12-01', 'startDate' => '2027-01-01', 'endDate' => '2027-12-31',
        ], ['file' => new UploadedFile($pdf, 'Contratto social.pdf', 'application/pdf', null, true)]);
        self::assertResponseRedirects("/clienti/$id");
        $contract = $this->em->getRepository(Contract::class)->findOneBy([]);
        self::assertNotNull($contract->storedFile);
        // Bozza: il cliente non la deve vedere
        $this->client->request('GET', "/clienti/$id/contratti/nuovo");
        $this->client->request('POST', "/clienti/$id/contratti/nuovo", ['_token' => $this->token(), 'title' => 'Bozza interna', 'status' => 'bozza']);
        self::assertResponseRedirects();

        // Accesso in cassaforte: nel database c'è solo testo cifrato
        $this->client->request('GET', "/clienti/$id/cassaforte/nuovo");
        self::assertResponseIsSuccessful();
        $this->client->request('POST', "/clienti/$id/cassaforte/nuovo", [
            '_token' => $this->token(), 'category' => 'hosting', 'title' => 'cPanel sito principale', 'url' => 'https://cpanel.example.com',
            'username' => 'masseria', 'secret' => 'S3greta!cPanel', 'notes' => 'PIN assistenza 4471',
        ]);
        self::assertResponseRedirects("/clienti/$id");
        $entry = $this->em->getRepository(VaultEntry::class)->findOneBy([]);
        $row = $this->em->getConnection()->fetchAssociative('SELECT * FROM vault_entry');
        self::assertStringNotContainsString('S3greta', implode('|', array_map('strval', $row)));
        self::assertStringNotContainsString('4471', implode('|', array_map('strval', $row)));
        $foreign = new VaultEntry($this->em->getRepository(Customer::class)->findOneBy(['name' => 'Altro Cliente']));
        $foreign->title = 'Di un altro cliente';
        $foreign->secretCipher = 'x';
        $this->em->persist($foreign);
        $this->em->flush();

        // La scheda del cliente non contiene mai la password
        $this->client->request('GET', "/clienti/$id");
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('S3greta', $this->client->getResponse()->getContent());
        self::assertSelectorTextContains('body', 'Gestione social 2027');
        $staffToken = $this->token();

        // Staff: serve la conferma della propria password
        $this->client->request('POST', '/cassaforte/'.$entry->getId().'/mostra', ['_token' => $staffToken]);
        self::assertResponseStatusCodeSame(401);
        $this->client->request('POST', '/cassaforte/'.$entry->getId().'/mostra', ['_token' => $staffToken, 'password' => 'password-staff'], [], ['REMOTE_ADDR' => '198.51.100.7']);
        self::assertResponseIsSuccessful();
        self::assertSame('S3greta!cPanel', $this->json()['secret']);
        self::assertSame('PIN assistenza 4471', $this->json()['notes']);
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));

        // Accesso all'area riservata, creato dalla scheda cliente
        $this->client->request('POST', "/clienti/$id/utenti", ['_token' => $staffToken, 'name' => 'Anna Verdi', 'email' => 'Anna@Masseria.example']);
        self::assertResponseRedirects("/clienti/$id");
        $portalUser = $this->em->getRepository(User::class)->findOneBy(['email' => 'anna@masseria.example']);
        self::assertSame($id, $portalUser->getCustomer()->getId());
        self::assertContains('ROLE_CUSTOMER', $portalUser->getRoles());
        self::assertNotContains('ROLE_STAFF', $portalUser->getRoles());
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailHtmlBodyContains($email, 'Scegli la password ed entra');
        self::assertEmailHtmlBodyContains($email, 'cid:logo');

        // Il collegamento dell'invito fa scegliere la password, una volta sola
        $link = static::getContainer()->get(PasswordLink::class)->create($portalUser);
        $path = substr($link, strlen('https://adastra.opentag.hr'));
        $this->client->request('GET', '/logout');
        $this->client->request('GET', $path.'x');
        self::assertResponseStatusCodeSame(410);
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        $this->client->request('POST', $path, ['new' => 'password-cliente', 'repeat' => 'password-cliente']);
        self::assertResponseRedirects('/login');
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(410);

        // Il cliente entra: vede la sua area e non il gestionale
        $this->em->clear();
        $portalUser = $this->em->getRepository(User::class)->findOneBy(['email' => 'anna@masseria.example']);
        $this->client->loginUser($portalUser);
        $this->client->request('GET', '/entra');
        self::assertResponseRedirects('/area');
        foreach (['/area', '/area/preventivi', '/area/fatture', '/area/contratti', '/area/accessi', '/area/password'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
        foreach (['/', '/clienti', "/clienti/$id", '/cassaforte', '/fatture', '/impostazioni', '/contratti'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseRedirects('/area', null, $url);
        }
        $this->client->request('POST', '/cassaforte/'.$entry->getId().'/mostra', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);

        // Contratti: solo quello firmato, con il suo PDF
        $this->client->request('GET', '/area/contratti');
        self::assertSelectorTextContains('table', 'Gestione social 2027');
        self::assertStringNotContainsString('Bozza interna', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/area/contratti/'.$contract->getId().'/file');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

        // Cassaforte del cliente
        $this->client->request('GET', '/area/accessi');
        self::assertSelectorTextContains('table', 'cPanel sito principale');
        self::assertStringNotContainsString('S3greta', $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Di un altro cliente', $this->client->getResponse()->getContent());
        $token = $this->client->getCrawler()->filter('[data-vault]')->attr('data-token');
        $url = '/area/accessi/'.$entry->getId().'/mostra';

        $this->client->request('POST', $url, ['_token' => $token]);
        self::assertResponseStatusCodeSame(401);
        self::assertTrue($this->json()['needPassword']);
        $this->client->request('POST', $url, ['_token' => $token, 'password' => 'sbagliata']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $url, ['_token' => $token, 'password' => 'password-cliente'], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'TestBrowser/1.0']);
        self::assertResponseIsSuccessful();
        self::assertSame('S3greta!cPanel', $this->json()['secret']);
        // conferma ancora valida: non serve ripetere la password
        $this->client->request('POST', $url, ['_token' => $token]);
        self::assertResponseIsSuccessful();
        // l'accesso di un altro cliente non esiste, per lui
        $this->client->request('POST', '/area/accessi/'.$foreign->getId().'/mostra', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);

        // Registro: chi, cosa, da dove
        $logs = $this->em->getRepository(VaultAccessLog::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(['creata', 'vista', 'conferma_fallita', 'vista', 'vista'], array_map(fn ($l) => $l->action, $logs));
        self::assertSame('198.51.100.7', $logs[1]->ip);
        self::assertTrue($logs[1]->staff);
        self::assertSame('203.0.113.9', $logs[3]->ip);
        self::assertSame('TestBrowser/1.0', $logs[3]->userAgent);
        self::assertFalse($logs[3]->staff);
        self::assertSame('anna@masseria.example', $logs[3]->userEmail);
        self::assertSame('cPanel sito principale', $logs[3]->entryTitle);
        self::assertSame('Hosting / cPanel', $logs[3]->category);
        self::assertNull($logs[3]->seenAt);

        // Il cliente esce davvero: dopo «Esci» l'area non si apre più
        $this->client->request('GET', '/logout');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/area');
        self::assertResponseRedirects('/login');

        // Lo staff vede l'avviso, e aprendo il registro le righe risultano viste
        $this->em->clear();
        $this->client->loginUser($this->em->getRepository(User::class)->findOneBy(['email' => 'staff@example.com']));
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('.nav .count', '3');
        // Campanella: contratto aperto, conferma fallita e tre consultazioni
        self::assertSelectorTextContains('.bell-count', '5');
        $panel = $this->client->getCrawler()->filter('.bell-panel')->text();
        self::assertStringContainsString('Anna Verdi ha visualizzato la password «cPanel sito principale»', $panel);
        self::assertStringContainsString('ha provato ad aprire la password', $panel);
        self::assertStringContainsString('ha aperto il contratto', $panel);
        $bell = $this->client->getCrawler()->filter('details.bell');
        $this->client->request('POST', $bell->attr('data-seen-url'), ['_token' => $bell->attr('data-token')]);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('GET', '/notifiche');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.bell-count');
        self::assertSelectorTextContains('.nt-page', '203.0.113.9');
        $this->client->request('GET', '/');
        $this->client->request('GET', '/cassaforte');
        self::assertResponseIsSuccessful();
        self::assertCount(3, $this->client->getCrawler()->filter('tr.new-row'));
        self::assertSelectorTextContains('table', '203.0.113.9');
        $this->client->request('GET', '/cassaforte');
        self::assertCount(0, $this->client->getCrawler()->filter('tr.new-row'));
        self::assertCount(0, $this->client->getCrawler()->filter('.nav .count'));
        $this->client->request('GET', '/contratti');
        self::assertResponseIsSuccessful();
    }
}
