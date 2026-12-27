<?php

namespace App\Service;

use App\Entity\Contract;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/** I PDF dei contratti stanno fuori dalla cartella pubblica, con un nome casuale: si scaricano solo passando dai controlli di accesso. */
class ContractFiles
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(private string $dir)
    {
    }

    /** @return string|null messaggio di errore, null se il file è stato salvato */
    public function attach(Contract $contract, UploadedFile $file): ?string
    {
        if (!$file->isValid()) {
            return 'Caricamento non riuscito: '.$file->getErrorMessage();
        }
        if ($file->getSize() > self::MAX_BYTES) {
            return 'Il file supera i 10 MB.';
        }
        if ($file->getMimeType() !== 'application/pdf') {
            return 'Il contratto va caricato in formato PDF.';
        }
        $old = $contract->storedFile;
        $name = bin2hex(random_bytes(20)).'.pdf';
        $contract->originalFile = mb_substr($file->getClientOriginalName(), 0, 200);
        $file->move($this->dir, $name);
        $contract->storedFile = $name;
        if ($old) {
            @unlink($this->dir.'/'.$old);
        }

        return null;
    }

    public function remove(Contract $contract): void
    {
        if ($contract->storedFile) {
            @unlink($this->dir.'/'.$contract->storedFile);
            $contract->storedFile = $contract->originalFile = null;
        }
    }

    public function response(Contract $contract, bool $download): BinaryFileResponse
    {
        $path = $this->dir.'/'.basename((string) $contract->storedFile);
        if (!$contract->storedFile || !is_file($path)) {
            throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
        }
        $response = new BinaryFileResponse($path, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store']);
        $name = $contract->originalFile ?: 'contratto.pdf';
        $response->setContentDisposition(
            $download ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
            $name,
            preg_replace('/[^A-Za-z0-9._-]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: 'contratto.pdf') ?: 'contratto.pdf',
        );

        return $response;
    }
}
