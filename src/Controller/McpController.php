<?php

namespace App\Controller;

use App\Entity\OAuthToken;
use App\Mcp\McpTools;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Server MCP (Model Context Protocol) su HTTP: un solo indirizzo che riceve messaggi JSON-RPC.
 * Ogni richiesta deve portare un token di accesso OAuth; senza, la risposta indica dove ottenerlo.
 */
class McpController extends AbstractController
{
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    /** Come raccontare nella campanella le operazioni fatte da un assistente. */
    private const ACTIONS = [
        'create_customer' => 'creato un cliente', 'update_customer' => 'modificato un cliente',
        'create_quote' => 'creato un preventivo', 'update_quote' => 'modificato un preventivo', 'set_quote_status' => 'cambiato lo stato di un preventivo',
        'create_invoice_draft' => 'creato una bozza di fattura', 'update_invoice_draft' => 'modificato una bozza di fattura',
        'issue_invoice' => 'emesso una fattura', 'send_invoice_to_sdi' => 'inviato una fattura a SDI',
        'register_payment' => 'registrato un pagamento', 'create_credit_note' => 'creato una nota di credito',
        'create_contract' => 'registrato un contratto', 'create_expense' => 'registrato una spesa',
    ];

    public function __construct(private EntityManagerInterface $em, private McpTools $tools, private LoggerInterface $logger, private string $appUrl, private \App\Service\Notifier $notifier)
    {
        $this->appUrl = rtrim($appUrl, '/');
    }

    #[Route('/mcp', name: 'mcp', methods: ['POST', 'GET', 'DELETE', 'OPTIONS'])]
    public function __invoke(Request $request): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->respond(null, 204);
        }
        $token = $this->authenticate($request);
        if ($token === null) {
            return $this->respond(['error' => 'invalid_token', 'error_description' => 'A valid access token is required.'], 401, [
                'WWW-Authenticate' => sprintf('Bearer resource_metadata="%s/.well-known/oauth-protected-resource", scope="gestionale"', $this->appUrl),
            ]);
        }
        if (!$request->isMethod('POST')) {
            // Nessun flusso di eventi dal server e nessuna sessione da chiudere
            return $this->respond(null, 405, ['Allow' => 'POST']);
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return $this->respond(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 400);
        }
        $batch = array_is_list($payload);
        $replies = [];
        foreach ($batch ? $payload : [$payload] as $message) {
            $reply = is_array($message) ? $this->handle($message, $token) : ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request']];
            if ($reply !== null) {
                $replies[] = $reply;
            }
        }
        if (!$replies) {
            return $this->respond(null, 202); // solo notifiche: niente da rispondere
        }

        return $this->respond($batch ? $replies : $replies[0]);
    }

    /** @return array<string, mixed>|null null per le notifiche */
    private function handle(array $message, OAuthToken $token): ?array
    {
        $method = (string) ($message['method'] ?? '');
        if (!array_key_exists('id', $message)) {
            return null;
        }
        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $ok = static fn (array|\stdClass $result) => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];

        switch ($method) {
            case 'initialize':
                $asked = (string) ($params['protocolVersion'] ?? '');

                return $ok([
                    'protocolVersion' => in_array($asked, self::VERSIONS, true) ? $asked : '2025-06-18',
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'adastra-gestionale', 'title' => 'Gestionale Adastra', 'version' => '1.0.0'],
                    'instructions' => 'Gestionale di Adastra: clienti, preventivi, fatture, contratti e spese. Importi in euro, date nel formato AAAA-MM-GG. '
                        .'Le fatture nascono in bozza: emetterle assegna il numero ed è definitivo, quindi fallo solo su richiesta esplicita dell\'utente. Le password della cassaforte non sono accessibili da qui.',
                ]);
            case 'ping':
                return $ok(new \stdClass());
            case 'tools/list':
                return $ok(['tools' => $this->tools->definitions()]);
            case 'tools/call':
                $name = (string) ($params['name'] ?? '');
                if (!$this->tools->has($name)) {
                    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Unknown tool: '.$name]];
                }
                $this->logger->info('MCP: strumento usato', ['tool' => $name, 'user' => $token->user->getEmail(), 'client' => $token->client->name]);
                try {
                    $result = $this->tools->call($name, is_array($params['arguments'] ?? null) ? $params['arguments'] : [], $token->user);
                    if ($this->tools->kind($name) !== 'read') {
                        $this->notifier->push(
                            \App\Entity\Notification::AI,
                            sprintf('%s ha %s', $token->client->name, self::ACTIONS[$name] ?? 'eseguito «'.$name.'»'),
                            'Assistente AI per conto di '.$token->user->getName(),
                            is_string($result['url'] ?? null) ? (parse_url($result['url'], PHP_URL_PATH) ?: null) : null,
                            null,
                            $token->client->name,
                            true,
                        );
                    }

                    return $ok(['content' => [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]], 'isError' => false]);
                } catch (\DomainException|\InvalidArgumentException $e) {
                    // Errore che il modello può correggere da solo (dato mancante, operazione non ammessa)
                    return $ok(['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
                } catch (\Throwable $e) {
                    $this->logger->error('MCP: errore nello strumento '.$name.': '.$e->getMessage(), ['exception' => $e]);

                    return $ok(['content' => [['type' => 'text', 'text' => 'Errore interno del gestionale: l\'operazione non è stata completata.']], 'isError' => true]);
                }
            default:
                return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found: '.$method]];
        }
    }

    private function authenticate(Request $request): ?OAuthToken
    {
        if (!preg_match('/^Bearer\s+([A-Fa-f0-9]{64})$/', (string) $request->headers->get('Authorization'), $m)) {
            return null;
        }
        $token = $this->em->getRepository(OAuthToken::class)->findOneBy(['accessHash' => hash('sha256', strtolower($m[1]))]);
        $now = new \DateTimeImmutable();
        if (!$token || !$token->isActive() || $token->accessExpiresAt <= $now) {
            return null;
        }
        if ($token->lastUsedAt === null || $token->lastUsedAt < $now->modify('-5 minutes')) {
            $token->lastUsedAt = $now;
            $this->em->flush();
        }

        return $token;
    }

    private function respond(mixed $data, int $status = 200, array $headers = []): Response
    {
        $headers += [
            'Cache-Control' => 'no-store',
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, MCP-Protocol-Version, Mcp-Session-Id',
            'Access-Control-Expose-Headers' => 'WWW-Authenticate',
        ];

        return $data === null ? new Response('', $status, $headers) : new JsonResponse($data, $status, $headers);
    }
}
