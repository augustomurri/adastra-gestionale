<?php

namespace App\Tests\Controller;

use App\Entity\Company;
use App\Entity\User;
use App\Security\Totp;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Verifica in due passaggi: invito, attivazione con QR, codice all'accesso, codici di riserva, disattivazione. */
class TwoFactorTest extends WebTestCase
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
        $company->name = 'Adastra';
        $company->email = 'info@adastradesign.it';
        $user = (new User())->setEmail('staff@example.com')->setName('Staff');
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'password-staff'));
        $this->em->persist($company);
        $this->em->persist($user);
        $this->em->flush();
    }

    private function login(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Accedi', ['_username' => 'staff@example.com', '_password' => 'password-staff'], 'POST', ['HTTP_ORIGIN' => 'http://localhost']);
    }

    private function token(): string
    {
        return $this->client->getCrawler()->filter('input[name=_token]')->first()->attr('value');
    }

    public function testInviteSetupLoginAndRecovery(): void
    {
        $totp = static::getContainer()->get(Totp::class);
        // Vettore di prova RFC 6238 (SHA-1, segreto "12345678901234567890")
        self::assertSame('287082', $totp->codeAt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1));

        $this->login();
        $this->client->followRedirect();
        $this->client->followRedirect();
        self::assertSelectorTextContains('.tf-invite', 'verifica in due passaggi');

        // Attivazione: QR, codice sbagliato, codice giusto, codici di riserva
        $this->client->request('GET', '/sicurezza');
        $this->client->request('POST', '/sicurezza/attiva', ['_token' => $this->token()]);
        $this->client->followRedirect();
        self::assertSelectorExists('.tf-qr-img svg');
        $secret = str_replace(' ', '', $this->client->getCrawler()->filter('.tf-key')->text());
        $token = $this->token();
        $this->client->request('POST', '/sicurezza/conferma', ['_token' => $token, 'code' => '000000']);
        self::assertResponseRedirects('/sicurezza');
        $step = intdiv(time(), 30);
        $this->client->request('POST', '/sicurezza/conferma', ['_token' => $token, 'code' => $totp->codeAt($secret, $step)]);
        self::assertResponseIsSuccessful();
        $codes = $this->client->getCrawler()->filter('.tf-codes code')->each(fn ($n) => $n->text());
        self::assertCount(8, $codes);
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'staff@example.com']);
        self::assertTrue($user->hasTotp());
        self::assertStringNotContainsString($secret, (string) $user->totpSecret);

        // Nuovo accesso: finché manca il codice non si apre nulla
        $this->client->request('GET', '/logout');
        $this->login();
        $this->client->followRedirect();
        self::assertResponseRedirects('/verifica');
        $this->client->request('GET', '/clienti');
        self::assertResponseRedirects('/verifica');
        $this->client->request('GET', '/verifica');
        $token = $this->token();
        $this->client->request('POST', '/verifica', ['_token' => $token, 'code' => '123456']);
        self::assertResponseStatusCodeSame(422);
        // il codice già usato per l'attivazione non vale una seconda volta
        $this->client->request('POST', '/verifica', ['_token' => $token, 'code' => $totp->codeAt($secret, $step)]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/verifica', ['_token' => $token, 'code' => $totp->codeAt($secret, $step + 1)]);
        self::assertResponseRedirects('/entra');
        $this->client->request('GET', '/clienti');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.tf-invite');

        // Codice di riserva: vale una volta sola
        $this->client->request('GET', '/logout');
        $this->login();
        $this->client->request('GET', '/verifica');
        $token = $this->token();
        $this->client->request('POST', '/verifica', ['_token' => $token, 'code' => $codes[0]]);
        self::assertResponseRedirects('/entra');
        $this->client->request('GET', '/sicurezza');
        self::assertSelectorTextContains('.card', '7');

        // Disattivazione: serve la password
        $token = $this->token();
        $this->client->request('POST', '/sicurezza/disattiva', ['_token' => $token, 'password' => 'sbagliata']);
        $this->em->clear();
        self::assertTrue($this->em->getRepository(User::class)->findOneBy(['email' => 'staff@example.com'])->hasTotp());
        $this->client->request('POST', '/sicurezza/disattiva', ['_token' => $token, 'password' => 'password-staff']);
        $this->em->clear();
        self::assertFalse($this->em->getRepository(User::class)->findOneBy(['email' => 'staff@example.com'])->hasTotp());
    }

    public function testSmtpSettings(): void
    {
        $this->client->loginUser($this->em->getRepository(User::class)->findOneBy(['email' => 'staff@example.com']));
        $this->client->request('GET', '/impostazioni/posta');
        self::assertResponseIsSuccessful();
        $token = $this->token();
        $this->client->request('POST', '/impostazioni/posta', ['_token' => $token, 'host' => 'http://sbagliato', 'encryption' => 'ssl', 'port' => 465]);
        self::assertResponseStatusCodeSame(422);

        // Salvataggio con prova: su un server che non risponde l'errore si vede, la password resta cifrata
        $this->client->request('POST', '/impostazioni/posta', ['_token' => $token, 'host' => '127.0.0.1', 'encryption' => 'none', 'port' => 9, 'username' => 'posta@example.com', 'password' => 'S3greta-smtp', 'fromEmail' => 'posta@example.com', 'fromName' => 'Adastra Studio', 'test' => 1]);
        self::assertResponseRedirects('/impostazioni/posta');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.error', 'non è partita');
        self::assertSelectorTextContains('.badge', 'In uso');
        self::assertStringNotContainsString('S3greta-smtp', $this->client->getResponse()->getContent());
        $this->em->clear();
        $company = $this->em->getRepository(Company::class)->findOneBy([]);
        self::assertSame('127.0.0.1', $company->smtpHost);
        self::assertNotEmpty($company->smtpPassword);
        self::assertStringNotContainsString('S3greta-smtp', $company->smtpPassword);

        // Password vuota = resta quella salvata; poi rimozione
        $this->client->request('POST', '/impostazioni/posta', ['_token' => $token, 'host' => '127.0.0.1', 'encryption' => 'none', 'port' => 9, 'username' => 'posta@example.com', 'password' => '']);
        $this->em->clear();
        self::assertNotEmpty($this->em->getRepository(Company::class)->findOneBy([])->smtpPassword);
        $this->client->request('POST', '/impostazioni/posta', ['_token' => $token, 'host' => '127.0.0.1', 'remove' => 1]);
        $this->em->clear();
        self::assertFalse($this->em->getRepository(Company::class)->findOneBy([])->hasSmtp());
    }
}
