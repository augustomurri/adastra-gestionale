<?php

namespace App\Tests\Service;

use App\Enum\SdiStatus;
use App\Service\Sdi\ArubaTransport;
use App\Service\Sdi\SdiException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ArubaTransportTest extends TestCase
{
    private array $requests = [];

    private function transport(array $responses, string $user = 'utente'): ArubaTransport
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses) {
            $this->requests[] = [$method, $url, $options];

            return array_shift($responses) ?? new MockResponse('{}', ['http_code' => 500]);
        });

        return new ArubaTransport($http, new ArrayAdapter(), $user, $user === '' ? '' : 'segreta', true);
    }

    private function json(array $data, int $code = 200): MockResponse
    {
        return new MockResponse(json_encode($data), ['http_code' => $code]);
    }

    public function testSendsFileAndReusesToken(): void
    {
        $t = $this->transport([
            $this->json(['access_token' => 'tok', 'refresh_token' => 'ref', 'expires_in' => 1800]),
            $this->json(['errorCode' => '0000', 'errorDescription' => 'Operazione effettuata', 'uploadFileName' => 'IT04251560274_abcde.xml.p7m']),
            $this->json(['errorCode' => '0000', 'invoices' => [['status' => 'Consegnata', 'statusDescription' => null]]]),
        ]);

        self::assertSame('01879020517', $t->transmitterTaxCode());
        self::assertSame('IT04251560274_abcde.xml.p7m', $t->send('IT04251560274_00001.xml', '<xml/>'));
        self::assertSame(SdiStatus::Delivered, $t->status('IT04251560274_abcde.xml.p7m')->status);

        self::assertCount(3, $this->requests, 'un solo login per due chiamate');
        self::assertSame('https://demoauth.fatturazioneelettronica.aruba.it/auth/signin', $this->requests[0][1]);
        self::assertStringContainsString('grant_type=password', $this->requests[0][2]['body']);
        self::assertSame('https://demows.fatturazioneelettronica.aruba.it/services/invoice/upload', $this->requests[1][1]);
        self::assertSame(base64_encode('<xml/>'), json_decode($this->requests[1][2]['body'], true)['dataFile']);
        self::assertContains('Authorization: Bearer tok', $this->requests[1][2]['headers']);
        self::assertStringContainsString('filename=IT04251560274_abcde.xml.p7m', $this->requests[2][1]);
    }

    public function testUploadErrorIsReported(): void
    {
        $t = $this->transport([
            $this->json(['access_token' => 'tok']),
            $this->json(['errorCode' => '0094', 'errorDescription' => 'Trasmittente non valido']),
        ]);
        $this->expectException(SdiException::class);
        $this->expectExceptionMessage('0094');
        $t->send('x.xml', '<xml/>');
    }

    public function testWrongCredentials(): void
    {
        $t = $this->transport([$this->json(['error' => 'invalid_grant'], 400)]);
        $this->expectException(SdiException::class);
        $this->expectExceptionMessage('nome utente e password');
        $t->status('x');
    }

    public function testStatusMapping(): void
    {
        $t = $this->transport([
            $this->json(['access_token' => 'tok']),
            $this->json(['invoices' => [['status' => 'Scartata', 'statusDescription' => '']]]),
            $this->json(['invoices' => [['status' => 'Presa in carico']]]),
            $this->json(['invoices' => [['status' => 'Errore Elaborazione', 'statusDescription' => 'FATRSM212']]]),
            $this->json(['invoices' => []]),
        ]);
        self::assertSame(SdiStatus::Rejected, $t->status('a')->status);
        self::assertSame(SdiStatus::Sent, $t->status('a')->status);
        $error = $t->status('a');
        self::assertSame(SdiStatus::Error, $error->status);
        self::assertSame('FATRSM212', $error->message);
        self::assertNull($t->status('a'));
    }

    public function testNotConfigured(): void
    {
        $t = $this->transport([], '');
        self::assertFalse($t->isConfigured());
        self::assertNull($t->transmitterTaxCode());
        $this->expectException(SdiException::class);
        $t->send('x.xml', '<xml/>');
    }
}
