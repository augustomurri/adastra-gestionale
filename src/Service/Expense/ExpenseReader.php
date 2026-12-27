<?php

namespace App\Service\Expense;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;
use Psr\Log\LoggerInterface;

/**
 * Legge una ricevuta, uno scontrino o una fattura (PDF o foto) con Claude e ne ricava i dati della spesa.
 * Il documento viene inviato all'API di Anthropic; senza chiave (ANTHROPIC_API_KEY) la lettura è spenta
 * e i campi si compilano a mano.
 */
class ExpenseReader
{
    private const MODEL = 'claude-opus-5-6';
    /** Lato lungo massimo dell'immagine inviata: oltre non migliora la lettura e appesantisce la richiesta. */
    private const MAX_SIDE = 2000;

    public function __construct(private string $apiKey, private LoggerInterface $logger)
    {
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * @param string[] $categories nomi delle categorie tra cui scegliere
     * @return ExpenseDraft|string i dati letti, oppure il motivo per cui la lettura non è riuscita
     */
    public function read(string $path, string $mimeType, array $categories): ExpenseDraft|string
    {
        if (!$this->isConfigured()) {
            return 'La lettura automatica non è configurata.';
        }
        try {
            $document = $this->documentBlock($path, $mimeType);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        try {
            $message = (new Client(apiKey: $this->apiKey))->beta->messages->create(
                model: self::MODEL,
                maxTokens: 4000,
                system: $this->instructions($categories),
                messages: [[
                    'role' => 'user',
                    'content' => [$document, ['type' => 'text', 'text' => 'Estrai i dati di questa spesa.']],
                ]],
                outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $this->schema($categories)]],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (AuthenticationException $e) {
            $this->logger->error('Lettura spesa: chiave API non valida.');

            return 'La chiave dell\'AI non è valida: la lettura automatica è ferma.';
        } catch (RateLimitException $e) {
            return 'L\'AI è momentaneamente occupata: compila i campi a mano o riprova tra poco.';
        } catch (APIStatusException $e) {
            $this->logger->error('Lettura spesa non riuscita: '.$e->getMessage(), ['type' => $e->getType()]);

            return 'L\'AI non è riuscita a leggere il documento.';
        } catch (APIConnectionException $e) {
            return 'L\'AI non è raggiungibile in questo momento.';
        }

        // Solo una risposta conclusa normalmente contiene JSON valido secondo lo schema
        if ($message->stopReason !== 'end_turn') {
            $this->logger->warning('Lettura spesa interrotta.', ['stopReason' => $message->stopReason]);

            return 'L\'AI non ha completato la lettura del documento.';
        }
        foreach (array_reverse($message->content) as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);
                if (is_array($data)) {
                    return ExpenseDraft::fromArray($data);
                }
            }
        }

        return 'L\'AI non ha restituito dati leggibili.';
    }

    /** @return array<string, mixed> */
    private function documentBlock(string $path, string $mimeType): array
    {
        if ($mimeType === 'application/pdf') {
            return ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode((string) file_get_contents($path))]];
        }
        // Foto: ridotta e convertita in JPEG, così anche gli scatti del telefono restano entro i limiti dell'API
        $image = @imagecreatefromstring((string) file_get_contents($path));
        if ($image === false) {
            throw new \RuntimeException('L\'immagine non è leggibile.');
        }
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, self::MAX_SIDE / max($w, $h));
        if ($scale < 1) {
            $image = imagescale($image, (int) round($w * $scale), (int) round($h * $scale));
        }
        ob_start();
        imagejpeg($image, null, 85);
        $jpeg = (string) ob_get_clean();

        return ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => base64_encode($jpeg)]];
    }

    /** @param string[] $categories */
    private function instructions(array $categories): string
    {
        return <<<TXT
            Leggi documenti di spesa di un'azienda italiana (fatture, ricevute, scontrini, estratti di pagamenti online) per registrarli in contabilità. Chi li registra controllerà i dati prima di salvarli, quindi conta più l'esattezza della completezza: se un dato non è scritto nel documento o non si legge con certezza, lascialo vuoto invece di ricostruirlo.

            Per ogni documento restituisci:
            - supplier: chi ha emesso il documento, cioè chi è stato pagato (non il cliente intestatario).
            - date: la data del documento o del pagamento, nel formato AAAA-MM-GG. Nei documenti italiani le date sono scritte giorno/mese/anno. Stringa vuota se manca.
            - document_number: numero della fattura o della ricevuta; stringa vuota se non c'è.
            - description: in italiano, in poche parole, che cosa è stato acquistato (es. «Abbonamento annuale hosting», «Pranzo di lavoro», «Carburante»).
            - total: il totale pagato, IVA compresa. Usa il totale finale del documento, non i parziali. 0 se non si trova.
            - vat: l'importo complessivo dell'IVA, solo se indicato sul documento; altrimenti 0. Non calcolarlo tu.
            - currency: il codice della valuta (EUR, USD…).
            - category: la categoria più adatta tra quelle elencate qui sotto, scritta esattamente com'è; stringa vuota se nessuna è adatta.

            Categorie: {$this->list($categories)}
            TXT;
    }

    /** @param string[] $categories */
    private function list(array $categories): string
    {
        return $categories ? implode('; ', $categories) : '(nessuna)';
    }

    /**
     * @param string[] $categories
     * @return array<string, mixed>
     */
    private function schema(array $categories): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'supplier' => ['type' => 'string'],
                'date' => ['type' => 'string'],
                'document_number' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'total' => ['type' => 'number'],
                'vat' => ['type' => 'number'],
                'currency' => ['type' => 'string'],
                'category' => ['type' => 'string', 'enum' => array_values(array_unique([...$categories, '']))],
            ],
            'required' => ['supplier', 'date', 'document_number', 'description', 'total', 'vat', 'currency', 'category'],
            'additionalProperties' => false,
        ];
    }
}
