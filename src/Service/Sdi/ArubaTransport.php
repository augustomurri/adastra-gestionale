<?php

namespace App\Service\Sdi;

use App\Enum\SdiStatus;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Aruba Fatturazione Elettronica (API v1, https://fatturazioneelettronica.aruba.it/apidoc/docs.html).
 *
 * Aruba firma e inoltra il file a SDI, e gli assegna il nome definitivo: quel nome è l'identificativo
 * con cui si chiede poi lo stato. Il login è limitato a una richiesta al minuto, quindi il token resta in cache.
 */
class ArubaTransport implements SdiTransportInterface
{
    /** Codice fiscale di Aruba PEC: va indicato come trasmittente, altrimenti l'invio è rifiutato (errore 0094). */
    private const TRANSMITTER = '01879020517';

    public function __construct(
        private HttpClientInterface $http,
        private CacheInterface $cache,
        private string $username,
        private string $password,
        private bool $demo,
    ) {
    }

    public function name(): string
    {
        return $this->demo ? 'Aruba (ambiente di prova)' : 'Aruba';
    }

    public function isConfigured(): bool
    {
        return $this->username !== '' && $this->password !== '';
    }

    public function transmitterTaxCode(): ?string
    {
        return $this->isConfigured() ? self::TRANSMITTER : null;
    }

    public function send(string $fileName, string $xml): string
    {
        $data = $this->call('POST', '/services/invoice/upload', ['json' => ['dataFile' => base64_encode($xml)]]);
        $code = (string) ($data['errorCode'] ?? '');
        if ($code !== '' && $code !== '0000') {
            throw new SdiException(sprintf('Aruba ha rifiutato il file (%s): %s', $code, $data['errorDescription'] ?? 'errore non specificato'));
        }
        $assigned = (string) ($data['uploadFileName'] ?? '');
        if ($assigned === '') {
            throw new SdiException('Aruba non ha restituito il nome del file inviato.');
        }

        return $assigned;
    }

    public function status(string $sdiId): ?SdiUpdate
    {
        $data = $this->call('GET', '/services/invoice/out/getByFilename', [
            'query' => ['filename' => $sdiId, 'includeFile' => 'false'],
        ]);
        $code = (string) ($data['errorCode'] ?? '');
        if ($code !== '' && $code !== '0000') {
            throw new SdiException(sprintf('Aruba (%s): %s', $code, $data['errorDescription'] ?? 'errore non specificato'));
        }
        $row = $data['invoices'][0] ?? null;
        if (!is_array($row) || empty($row['status'])) {
            return null;
        }
        $detail = trim((string) ($row['statusDescription'] ?? '')) ?: null;

        return match (mb_strtolower(trim((string) $row['status']))) {
            'presa in carico' => new SdiUpdate(SdiStatus::Sent, 'Presa in carico da Aruba, in attesa di inoltro a SDI.'),
            'inviata' => new SdiUpdate(SdiStatus::Sent, $detail),
            'errore elaborazione' => new SdiUpdate(SdiStatus::Error, $detail ?? 'Aruba non è riuscita a elaborare il file.'),
            'scartata' => new SdiUpdate(SdiStatus::Rejected, $detail ?? 'Scartata da SDI: il motivo è nella notifica di scarto, sul pannello Aruba.'),
            'non consegnata' => new SdiUpdate(SdiStatus::NotDelivered, $detail ?? 'SDI non è riuscito a consegnarla: resta a disposizione del cliente nel suo cassetto fiscale.'),
            'recapito impossibile' => new SdiUpdate(SdiStatus::NotDelivered, $detail ?? 'Recapito impossibile: SDI non farà altri tentativi.'),
            'consegnata' => new SdiUpdate(SdiStatus::Delivered, $detail),
            'accettata' => new SdiUpdate(SdiStatus::Accepted, $detail),
            'rifiutata' => new SdiUpdate(SdiStatus::Declined, $detail),
            'decorrenza termini' => new SdiUpdate(SdiStatus::Delivered, 'Decorrenza termini: l\'ente non ha risposto entro 15 giorni.'),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function call(string $method, string $path, array $options, bool $retry = true): array
    {
        if (!$this->isConfigured()) {
            throw new SdiException('Le credenziali Aruba non sono configurate.');
        }
        $base = $this->demo ? 'https://demows.fatturazioneelettronica.aruba.it' : 'https://ws.fatturazioneelettronica.aruba.it';
        try {
            $response = $this->http->request($method, $base.$path, $options + [
                'auth_bearer' => $this->token(),
                'headers' => ['Accept' => 'application/json'],
                'timeout' => 30,
            ]);
            $status = $response->getStatusCode();
            if ($status === 401 && $retry) {
                $this->cache->delete($this->cacheKey('token'));

                return $this->call($method, $path, $options, false);
            }
            if ($status === 429) {
                throw new SdiException('Troppe richieste ad Aruba: riprova tra qualche minuto.');
            }
            $data = json_decode($response->getContent(false), true);
            if (!is_array($data)) {
                throw new SdiException(sprintf('Risposta non valida da Aruba (HTTP %d).', $status));
            }

            return $data;
        } catch (ExceptionInterface $e) {
            throw new SdiException('Aruba non è raggiungibile: '.$e->getMessage(), 0, $e);
        }
    }

    private function token(): string
    {
        return $this->cache->get($this->cacheKey('token'), function (ItemInterface $item): string {
            $refreshKey = $this->cacheKey('refresh');
            $refresh = $this->cache->get($refreshKey, static function (ItemInterface $i): ?string {
                $i->expiresAfter(1);

                return null;
            });
            $data = $refresh ? $this->signIn(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]) : null;
            $data ??= $this->signIn(['grant_type' => 'password', 'username' => $this->username, 'password' => $this->password]);
            if ($data === null) {
                throw new SdiException('Accesso ad Aruba non riuscito: controlla nome utente e password.');
            }

            $this->cache->delete($refreshKey);
            if (!empty($data['refresh_token'])) {
                $this->cache->get($refreshKey, static function (ItemInterface $i) use ($data): string {
                    $i->expiresAfter(50 * 60);

                    return (string) $data['refresh_token'];
                });
            }
            $item->expiresAfter(max(60, (int) ($data['expires_in'] ?? 1800) - 300));

            return (string) $data['access_token'];
        });
    }

    /** @return array<string, mixed>|null null se le credenziali (o il refresh token) non sono accettate */
    private function signIn(array $fields): ?array
    {
        $base = $this->demo ? 'https://demoauth.fatturazioneelettronica.aruba.it' : 'https://auth.fatturazioneelettronica.aruba.it';
        $response = $this->http->request('POST', $base.'/auth/signin', ['body' => $fields, 'timeout' => 30]);
        $status = $response->getStatusCode();
        if ($status === 429) {
            throw new SdiException('Aruba accetta un solo accesso al minuto: riprova tra poco.');
        }
        $data = json_decode($response->getContent(false), true);
        if ($status !== 200 || !is_array($data) || empty($data['access_token'])) {
            return null;
        }

        return $data;
    }

    private function cacheKey(string $kind): string
    {
        return 'aruba_sdi_'.$kind.'_'.($this->demo ? 'demo_' : '').md5($this->username);
    }
}
