<?php

namespace App\Controller;

use App\Entity\OAuthClient;
use App\Entity\OAuthCode;
use App\Entity\OAuthToken;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Server di autorizzazione OAuth 2.1 per il server MCP: registrazione dinamica dei client (RFC 7591),
 * codice di autorizzazione con PKCE, token di accesso a breve durata e token di rinnovo a rotazione.
 */
class OAuthController extends StaffController
{
    private const SCOPE = 'gestionale';

    public function __construct(private EntityManagerInterface $em, private string $appUrl)
    {
        $this->appUrl = rtrim($appUrl, '/');
    }

    #[Route('/.well-known/oauth-protected-resource{suffix}', name: 'oauth_resource_metadata', requirements: ['suffix' => '.*'], methods: ['GET', 'OPTIONS'])]
    public function resourceMetadata(): Response
    {
        return $this->json([
            'resource' => $this->appUrl.'/mcp',
            'authorization_servers' => [$this->appUrl],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Gestionale Adastra',
        ]);
    }

    #[Route('/.well-known/oauth-authorization-server{suffix}', name: 'oauth_server_metadata', requirements: ['suffix' => '.*'], methods: ['GET', 'OPTIONS'])]
    #[Route('/.well-known/openid-configuration{suffix}', name: 'oauth_openid_metadata', requirements: ['suffix' => '.*'], methods: ['GET', 'OPTIONS'])]
    public function serverMetadata(): Response
    {
        return $this->json([
            'issuer' => $this->appUrl,
            'authorization_endpoint' => $this->appUrl.'/oauth/authorize',
            'token_endpoint' => $this->appUrl.'/oauth/token',
            'registration_endpoint' => $this->appUrl.'/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'scopes_supported' => [self::SCOPE],
        ]);
    }

    #[Route('/oauth/register', name: 'oauth_register', methods: ['POST', 'OPTIONS'])]
    public function register(Request $request): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->json(null, 204);
        }
        $data = json_decode($request->getContent(), true);
        $uris = is_array($data) && is_array($data['redirect_uris'] ?? null) ? array_values(array_unique($data['redirect_uris'])) : [];
        if (!$uris || count($uris) > 10) {
            return $this->error('invalid_redirect_uri', 'redirect_uris is required (1 to 10 entries).');
        }
        foreach ($uris as $uri) {
            $p = is_string($uri) && strlen($uri) <= 500 ? parse_url($uri) : false;
            $local = $p && ($p['scheme'] ?? '') === 'http' && in_array($p['host'] ?? '', ['localhost', '127.0.0.1'], true);
            if (!$p || isset($p['fragment']) || !(($p['scheme'] ?? '') === 'https' && !empty($p['host']) || $local)) {
                return $this->error('invalid_redirect_uri', 'Each redirect URI must be https, or http on localhost.');
            }
        }
        $ip = (string) $request->getClientIp();
        $recent = (int) $this->em->createQuery('SELECT COUNT(c.id) FROM '.OAuthClient::class.' c WHERE c.registeredFrom = :ip AND c.createdAt > :since')
            ->setParameters(['ip' => $ip, 'since' => new \DateTimeImmutable('-1 hour')])->getSingleScalarResult();
        if ($recent >= 20) {
            return $this->error('too_many_requests', 'Too many registrations from this address.', 429);
        }
        // Le registrazioni rimaste senza alcun collegamento autorizzato si eliminano dopo un giorno
        $this->em->createQuery('DELETE FROM '.OAuthClient::class.' c WHERE c.createdAt < :old AND NOT EXISTS (SELECT t.id FROM '.OAuthToken::class.' t WHERE t.client = c)')
            ->setParameter('old', new \DateTimeImmutable('-1 day'))->execute();

        $client = new OAuthClient();
        $client->name = mb_substr(trim((string) ($data['client_name'] ?? '')), 0, 120) ?: 'Applicazione senza nome';
        $client->redirectUris = $uris;
        $client->registeredFrom = $ip;
        $method = in_array($data['token_endpoint_auth_method'] ?? 'none', ['client_secret_post', 'client_secret_basic'], true) ? $data['token_endpoint_auth_method'] : 'none';
        $secret = null;
        if ($method !== 'none') {
            $secret = bin2hex(random_bytes(32));
            $client->secretHash = hash('sha256', $secret);
        }
        $this->em->persist($client);
        $this->em->flush();

        return $this->json(array_filter([
            'client_id' => $client->clientId,
            'client_secret' => $secret,
            'client_secret_expires_at' => $secret ? 0 : null,
            'client_id_issued_at' => $client->createdAt->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
            'scope' => self::SCOPE,
        ], fn ($v) => $v !== null), 201);
    }

    /** Schermata di consenso: la vede solo un utente di Adastra già collegato (altrimenti passa prima dal login). */
    #[Route('/oauth/authorize', name: 'oauth_authorize', methods: ['GET', 'POST'])]
    public function authorize(Request $request): Response
    {
        $q = $request->query;
        $client = $this->em->getRepository(OAuthClient::class)->findOneBy(['clientId' => $q->getString('client_id')]);
        $redirect = $q->getString('redirect_uri');
        // Client o indirizzo di ritorno non validi: mai reindirizzare, si mostra l'errore qui
        if (!$client || !$client->allowsRedirect($redirect)) {
            return $this->render('oauth/error.html.twig', ['message' => 'L\'applicazione che chiede l\'accesso non è riconosciuta, oppure il suo indirizzo di ritorno non è quello registrato.'], new Response(null, 400));
        }
        $back = static fn (array $params) => new \Symfony\Component\HttpFoundation\RedirectResponse(
            $redirect.(str_contains($redirect, '?') ? '&' : '?').http_build_query(array_filter($params + ['state' => $q->get('state')], fn ($v) => $v !== null && $v !== ''))
        );
        if ($q->getString('response_type') !== 'code') {
            return $back(['error' => 'unsupported_response_type']);
        }
        $challenge = $q->getString('code_challenge');
        if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $challenge) || $q->getString('code_challenge_method') !== 'S256') {
            return $back(['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required.']);
        }

        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            if (!$request->request->has('approve')) {
                return $back(['error' => 'access_denied']);
            }
            $code = bin2hex(random_bytes(32));
            $row = new OAuthCode($client, $this->me());
            $row->codeHash = hash('sha256', $code);
            $row->redirectUri = $redirect;
            $row->codeChallenge = $challenge;
            $this->em->persist($row);
            $this->em->flush();

            return $back(['code' => $code]);
        }

        return $this->render('oauth/authorize.html.twig', ['client' => $client, 'host' => parse_url($redirect, PHP_URL_HOST)]);
    }

    #[Route('/oauth/token', name: 'oauth_token', methods: ['POST', 'OPTIONS'])]
    public function token(Request $request): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->json(null, 204);
        }
        $p = $request->request;
        $clientId = $p->getString('client_id');
        $secret = $p->getString('client_secret');
        if (preg_match('/^Basic\s+(.+)$/i', (string) $request->headers->get('Authorization'), $m) && str_contains($decoded = (string) base64_decode($m[1], true), ':')) {
            [$basicId, $basicSecret] = explode(':', $decoded, 2);
            $clientId = urldecode($basicId);
            $secret = urldecode($basicSecret);
        }
        $client = $this->em->getRepository(OAuthClient::class)->findOneBy(['clientId' => $clientId]);
        if (!$client || ($client->secretHash !== null && !hash_equals($client->secretHash, hash('sha256', $secret)))) {
            return $this->error('invalid_client', 'Unknown client or wrong credentials.', 401);
        }

        $now = new \DateTimeImmutable();
        if ($p->getString('grant_type') === 'authorization_code') {
            $code = $this->em->getRepository(OAuthCode::class)->findOneBy(['codeHash' => hash('sha256', $p->getString('code'))]);
            if ($code) {
                $this->em->remove($code); // una volta sola, comunque vada
                $this->em->flush();
            }
            $verifier = $p->getString('code_verifier');
            $valid = $code && $code->client === $client && $code->expiresAt > $now && hash_equals($code->redirectUri, $p->getString('redirect_uri'))
                && preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)
                && hash_equals($code->codeChallenge, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='))
                && $code->user->isActive() && $code->user->isStaff();
            if (!$valid) {
                return $this->error('invalid_grant', 'The authorization code is invalid, expired or already used.');
            }
            $token = new OAuthToken($client, $code->user);
            $this->em->persist($token);
        } elseif ($p->getString('grant_type') === 'refresh_token') {
            $token = $this->em->getRepository(OAuthToken::class)->findOneBy(['refreshHash' => hash('sha256', $p->getString('refresh_token'))]);
            if (!$token || $token->client !== $client || !$token->isActive()) {
                return $this->error('invalid_grant', 'The refresh token is invalid, expired or revoked.');
            }
        } else {
            return $this->error('unsupported_grant_type', 'Use authorization_code or refresh_token.');
        }
        [$access, $refresh] = $token->rotate();
        $this->em->flush();

        return $this->json(['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => OAuthToken::ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => self::SCOPE]);
    }

    private function error(string $code, string $description, int $status = 400): JsonResponse
    {
        return $this->json(['error' => $code, 'error_description' => $description], $status);
    }

    protected function json(mixed $data, int $status = 200, array $headers = [], array $context = []): JsonResponse
    {
        $response = new JsonResponse($status === 204 ? null : $data, $status, $headers + [
            'Cache-Control' => 'no-store',
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, MCP-Protocol-Version, Mcp-Session-Id',
        ]);
        if ($status === 204) {
            $response->setContent('');
        }

        return $response;
    }
}
