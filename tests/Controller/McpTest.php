<?php

namespace App\Tests\Controller;

use App\Entity\Company;
use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\OAuthToken;
use App\Entity\Service;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Server MCP: scoperta, registrazione del client, consenso, PKCE, token, strumenti, revoca. */
class McpTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $staff;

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
        $this->staff = (new User())->setEmail('staff@example.com')->setName('Staff')->setPassword('x');
        $service = new Service();
        $service->name = 'Sito vetrina';
        $service->description = 'Realizzazione sito vetrina';
        $service->unitPrice = '1500.0000';
        foreach ([$company, $this->staff, $service] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();
    }

    private function rpc(string $method, array $params = [], ?string $token = null, int $id = 1): array
    {
        $this->client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json'] + ($token ? ['HTTP_AUTHORIZATION' => 'Bearer '.$token] : []),
            content: json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]));

        return json_decode($this->client->getResponse()->getContent(), true) ?? [];
    }

    private function tool(string $name, array $args, string $token): array
    {
        $r = $this->rpc('tools/call', ['name' => $name, 'arguments' => $args], $token)['result'];
        $text = $r['content'][0]['text'];

        return ['error' => $r['isError'], 'text' => $text, 'data' => json_decode($text, true)];
    }

    /** @return array{0: string, 1: string, 2: string} access, refresh, client_id */
    private function connect(): array
    {
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]));
        self::assertResponseStatusCodeSame(201);
        $clientId = json_decode($this->client->getResponse()->getContent(), true)['client_id'];
        $verifier = bin2hex(random_bytes(32));
        $query = http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'state' => 'abc',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256']);

        // senza login: si passa dalla pagina di accesso
        $this->client->request('GET', '/oauth/authorize?'.$query);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', $this->client->getResponse()->headers->get('Location'));

        $this->client->loginUser($this->staff);
        $crawler = $this->client->request('GET', '/oauth/authorize?'.$query);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Claude');
        $this->client->request('POST', '/oauth/authorize?'.$query, ['_token' => $crawler->filter('input[name="_token"]')->attr('value'), 'approve' => '1']);
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://claude.ai/api/mcp/auth_callback?code=', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $back);
        self::assertSame('abc', $back['state']);

        $form = ['grant_type' => 'authorization_code', 'code' => $back['code'], 'client_id' => $clientId, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback'];
        $this->client->request('POST', '/oauth/token', $form + ['code_verifier' => str_repeat('a', 64)]);
        self::assertResponseStatusCodeSame(400, 'verificatore PKCE sbagliato');
        $this->client->request('POST', '/oauth/token', $form + ['code_verifier' => $verifier]);
        self::assertResponseStatusCodeSame(400, 'il codice vale una volta sola, anche dopo un tentativo fallito');

        // secondo giro, corretto
        $this->client->request('POST', '/oauth/authorize?'.$query, ['_token' => $crawler->filter('input[name="_token"]')->attr('value'), 'approve' => '1']);
        parse_str(parse_url($this->client->getResponse()->headers->get('Location'), PHP_URL_QUERY), $back);
        $this->client->request('POST', '/oauth/token', ['code' => $back['code'], 'code_verifier' => $verifier] + $form);
        self::assertResponseIsSuccessful();
        $t = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame('Bearer', $t['token_type']);

        return [$t['access_token'], $t['refresh_token'], $clientId];
    }

    public function testDiscoveryAndUnauthenticated(): void
    {
        $this->rpc('tools/list');
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('resource_metadata="https://adastra.opentag.hr/.well-known/oauth-protected-resource"', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->rpc('tools/list', [], str_repeat('a', 64));
        self::assertResponseStatusCodeSame(401);

        $this->client->request('GET', '/.well-known/oauth-protected-resource/mcp');
        self::assertSame(['https://adastra.opentag.hr'], json_decode($this->client->getResponse()->getContent(), true)['authorization_servers']);
        $this->client->request('GET', '/.well-known/oauth-authorization-server');
        $meta = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame('https://adastra.opentag.hr/oauth/register', $meta['registration_endpoint']);
        self::assertSame(['S256'], $meta['code_challenge_methods_supported']);

        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['redirect_uris' => ['http://evil.example/cb']]));
        self::assertResponseStatusCodeSame(400);
        // indirizzo di ritorno non registrato: nessun reindirizzamento
        $this->client->loginUser($this->staff);
        $this->client->request('GET', '/oauth/authorize?client_id=nope&redirect_uri=https://evil.example/cb&response_type=code');
        self::assertResponseStatusCodeSame(400);
    }

    public function testFullFlowAndTools(): void
    {
        [$access, $refresh, $clientId] = $this->connect();

        $init = $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']], $access);
        self::assertSame('2025-06-18', $init['result']['protocolVersion']);
        $this->client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$access], content: json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        self::assertResponseStatusCodeSame(202);
        $tools = array_column($this->rpc('tools/list', [], $access)['result']['tools'], null, 'name');
        self::assertArrayHasKey('search', $tools);
        self::assertArrayHasKey('fetch', $tools);
        self::assertTrue($tools['issue_invoice']['annotations']['destructiveHint']);
        self::assertTrue($tools['list_customers']['annotations']['readOnlyHint']);
        self::assertEmpty(preg_grep('/vault|password|cassaforte/i', array_keys($tools)), 'la cassaforte non è esposta');

        // cliente
        $c = $this->tool('create_customer', ['name' => 'Masseria Esempio srl', 'vat_number' => '03142900731', 'address' => 'Via Roma 1', 'postal_code' => '74121', 'city' => 'Taranto', 'province' => 'ta', 'sdi_code' => 'ABC1234'], $access);
        self::assertFalse($c['error'], $c['text']);
        $cid = $c['data']['id'];
        self::assertSame('TA', $c['data']['province']);
        self::assertTrue($this->tool('create_customer', ['name' => ''], $access)['error']);
        self::assertSame('Masseria Esempio srl', $this->tool('list_customers', ['query' => 'masseria'], $access)['data']['customers'][0]['name']);

        // preventivo dal listino
        $sid = $this->tool('list_services', [], $access)['data']['services'][0]['id'];
        $q = $this->tool('create_quote', ['customer_id' => $cid, 'subject' => 'Nuovo sito', 'lines' => [['service_id' => $sid], ['description' => 'Manutenzione', 'quantity' => 12, 'unit' => 'mesi', 'unit_price' => 50]]], $access);
        self::assertFalse($q['error'], $q['text']);
        self::assertSame('2100.00', $q['data']['net_total']);
        self::assertSame('2562.00', $q['data']['gross_total']);
        self::assertSame('Realizzazione sito vetrina', $q['data']['lines'][0]['description']);
        $q2 = $this->tool('update_quote', ['quote_id' => $q['data']['id'], 'subject' => 'Sito e manutenzione'], $access);
        self::assertSame('Sito e manutenzione', $q2['data']['subject']);
        self::assertCount(2, $q2['data']['lines'], 'le righe non indicate restano');
        self::assertSame($q['data']['number'], $q2['data']['number']);
        self::assertSame('accettato', $this->tool('set_quote_status', ['quote_id' => $q['data']['id'], 'status' => 'accettato'], $access)['data']['status']);
        self::assertTrue($this->tool('create_quote', ['customer_id' => $cid, 'lines' => [['description' => 'x']]], $access)['error']);

        // fattura: bozza dal preventivo, emissione, incasso
        $i = $this->tool('create_invoice_draft', ['quote_id' => $q['data']['id']], $access);
        self::assertFalse($i['error'], $i['text']);
        self::assertSame('bozza', $i['data']['status']);
        self::assertSame('2562.00', $i['data']['gross_total']);
        self::assertNotEmpty($i['data']['problems_before_issue'], 'mancano i dati dell\'azienda');
        $issue = $this->tool('issue_invoice', ['invoice_id' => $i['data']['id']], $access);
        self::assertTrue($issue['error']);
        self::assertStringContainsString('azienda', $issue['text']);
        $this->em->clear();
        self::assertTrue($this->em->find(Invoice::class, $i['data']['id'])->isDraft());
        self::assertTrue($this->tool('register_payment', ['invoice_id' => $i['data']['id']], $access)['error']);
        self::assertTrue($this->tool('create_credit_note', ['invoice_id' => $i['data']['id']], $access)['error']);
        self::assertSame([], $this->tool('list_payments', [], $access)['data']['payments']);

        // spese, contratti, ricerca, riepilogo
        $e = $this->tool('create_expense', ['date' => '2026-12-01', 'supplier' => 'Aruba', 'total' => 122, 'vat' => 22, 'customer_id' => $cid], $access);
        self::assertSame('100.00', $e['data']['net']);
        self::assertTrue($this->tool('create_expense', ['date' => '01/12/2026', 'total' => 5], $access)['error']);
        self::assertSame('122.00', $this->tool('list_expenses', ['from' => '2026-01-01', 'to' => '2026-12-31'], $access)['data']['total']);
        self::assertTrue($this->tool('create_contract', ['customer_id' => $cid, 'title' => 'Hosting', 'status' => 'firmato'], $access)['error']);
        self::assertSame('firmato', $this->tool('create_contract', ['customer_id' => $cid, 'title' => 'Hosting', 'status' => 'firmato', 'signed_on' => '2026-12-01'], $access)['data']['status']);
        $found = $this->tool('search', ['query' => 'Masseria'], $access)['data']['results'];
        self::assertContains('cliente:'.$cid, array_column($found, 'id'));
        self::assertStringContainsString('03142900731', $this->tool('fetch', ['id' => 'cliente:'.$cid], $access)['data']['text']);
        self::assertSame(1, $this->tool('get_summary', [], $access)['data']['customers']);
        self::assertSame(-32602, $this->rpc('tools/call', ['name' => 'reveal_password'], $access)['error']['code']);

        // rinnovo: il vecchio token smette di valere
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $clientId]);
        self::assertResponseIsSuccessful();
        $new = json_decode($this->client->getResponse()->getContent(), true);
        $this->rpc('ping', [], $access);
        self::assertResponseStatusCodeSame(401);
        $this->rpc('ping', [], $new['access_token']);
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $clientId]);
        self::assertResponseStatusCodeSame(400);

        // revoca dal gestionale
        $crawler = $this->client->request('GET', '/impostazioni/collegamenti');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.list', 'Claude');
        $this->client->request('POST', '/impostazioni/collegamenti', ['_token' => $crawler->filter('input[name="_token"]')->attr('value'), 'id' => $this->em->getRepository(OAuthToken::class)->findOneBy([])->getId()]);
        $this->rpc('ping', [], $new['access_token']);
        self::assertResponseStatusCodeSame(401);
    }
}
