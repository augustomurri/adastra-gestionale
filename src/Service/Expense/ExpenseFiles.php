<?php

namespace App\Service\Expense;

use App\Entity\Expense;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Documenti delle spese: fuori dalla cartella pubblica, con nome casuale. */
class ExpenseFiles
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private string $dir)
    {
    }

    /** @return string|null messaggio di errore, null se il file è stato salvato */
    public function attach(Expense $expense, UploadedFile $file): ?string
    {
        if (!$file->isValid()) {
            return 'Caricamento non riuscito: '.$file->getErrorMessage();
        }
        if ($file->getSize() > self::MAX_BYTES) {
            return 'Il file supera i 10 MB.';
        }
        $mime = (string) $file->getMimeType();
        if (!isset(self::TYPES[$mime])) {
            return 'Carica un PDF oppure una foto in formato JPG, PNG o WebP.';
        }
        $this->remove($expense);
        $name = bin2hex(random_bytes(20)).'.'.self::TYPES[$mime];
        $expense->originalFile = mb_substr($file->getClientOriginalName(), 0, 200);
        $expense->mimeType = $mime;
        $file->move($this->dir, $name);
        $expense->storedFile = $name;

        return null;
    }

    public function remove(Expense $expense): void
    {
        if ($expense->storedFile) {
            @unlink($this->path($expense));
            $expense->storedFile = $expense->originalFile = $expense->mimeType = null;
        }
    }

    public function path(Expense $expense): string
    {
        return $this->dir.'/'.basename((string) $expense->storedFile);
    }

    public function exists(Expense $expense): bool
    {
        return $expense->storedFile !== null && is_file($this->path($expense));
    }

    public function response(Expense $expense, bool $download): BinaryFileResponse
    {
        if (!$this->exists($expense)) {
            throw new NotFoundHttpException();
        }
        $response = new BinaryFileResponse($this->path($expense), 200, ['Content-Type' => $expense->mimeType, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        $response->setContentDisposition($download ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE, $this->exportName($expense));

        return $response;
    }

    /** Nome parlante per il commercialista: data, fornitore, importo. */
    public function exportName(Expense $expense): string
    {
        $supplier = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) $expense->supplier)), '-') ?: 'spesa';

        return sprintf('%s_%s_%s_%d.%s', $expense->date->format('Y-m-d'), mb_substr($supplier, 0, 40), str_replace('.', ',', $expense->grossAmount), $expense->getId(), pathinfo((string) $expense->storedFile, PATHINFO_EXTENSION));
    }
}
