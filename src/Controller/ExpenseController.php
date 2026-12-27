<?php

namespace App\Controller;

use App\Entity\Customer;
use App\Entity\Expense;
use App\Entity\ExpenseCategory;
use App\Service\Expense\ExpenseDraft;
use App\Service\Expense\ExpenseFiles;
use App\Service\Expense\ExpenseReader;
use App\Util\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/spese')]
class ExpenseController extends StaffController
{
    public function __construct(private EntityManagerInterface $em, private ExpenseFiles $files, private ExpenseReader $reader)
    {
    }

    #[Route('', name: 'app_expenses')]
    public function index(Request $request): Response
    {
        $filters = $this->filters($request);
        $expenses = $this->query($filters);
        $byCategory = [];
        $gross = $vat = '0';
        foreach ($expenses as $e) {
            $name = $e->category?->name ?? 'Senza categoria';
            $byCategory[$name] = bcadd($byCategory[$name] ?? '0', $e->grossAmount, 2);
            $gross = bcadd($gross, $e->grossAmount, 2);
            $vat = bcadd($vat, $e->vatAmount, 2);
        }
        arsort($byCategory, SORT_NUMERIC);

        return $this->render('expense/index.html.twig', [
            'expenses' => $expenses,
            'filters' => $filters,
            'query' => array_filter($request->query->all(), 'is_scalar'),
            'gross' => $gross,
            'vat' => $vat,
            'byCategory' => $byCategory,
            'categories' => $this->categories(false),
            'customers' => $this->em->getRepository(Customer::class)->findBy([], ['name' => 'ASC']),
            'aiReady' => $this->reader->isConfigured(),
        ]);
    }

    /** Carica il documento: l'AI lo legge e si apre la scheda già compilata, da controllare. */
    #[Route('/carica', name: 'app_expense_upload', methods: ['POST'])]
    public function upload(Request $request): Response
    {
        $this->checkToken($request);
        $file = $request->files->get('file');
        $expense = new Expense();
        if (!$file instanceof UploadedFile) {
            $this->addFlash('error', 'Scegli un documento da caricare.');

            return $this->redirectToRoute('app_expenses');
        }
        if ($error = $this->files->attach($expense, $file)) {
            $this->addFlash('error', $error);

            return $this->redirectToRoute('app_expenses');
        }
        $customerId = $request->request->getInt('customer');
        $expense->customer = $customerId ? $this->em->getRepository(Customer::class)->find($customerId) : null;

        if ($this->reader->isConfigured()) {
            $categories = $this->categories(true);
            $result = $this->reader->read($this->files->path($expense), (string) $expense->mimeType, array_map(fn (ExpenseCategory $c) => $c->name, $categories));
            if ($result instanceof ExpenseDraft) {
                $this->apply($expense, $result, $categories);
                $expense->toReview = true;
                $note = $result->currency && $result->currency !== 'EUR' ? ' Attenzione: il documento è in '.$result->currency.', controlla l\'importo in euro.' : '';
                $this->addFlash('success', 'Documento letto: controlla i dati compilati e salva.'.$note);
            } else {
                $this->addFlash('error', $result.' Compila i campi a mano.');
            }
        } else {
            $this->addFlash('success', 'Documento caricato. Compila i dati della spesa.');
        }
        $this->em->persist($expense);
        $this->em->flush();

        return $this->redirectToRoute('app_expense_edit', ['id' => $expense->getId()]);
    }

    #[Route('/nuova', name: 'app_expense_new')]
    public function new(Request $request): Response
    {
        return $this->form(new Expense(), $request);
    }

    #[Route('/{id<\d+>}', name: 'app_expense_edit')]
    public function edit(Expense $expense, Request $request): Response
    {
        return $this->form($expense, $request);
    }

    #[Route('/{id<\d+>}/documento', name: 'app_expense_file')]
    public function document(Expense $expense, Request $request): Response
    {
        return $this->files->response($expense, $request->query->has('download'));
    }

    #[Route('/{id<\d+>}/elimina', name: 'app_expense_delete', methods: ['POST'])]
    public function delete(Expense $expense, Request $request): Response
    {
        $this->checkToken($request);
        $this->files->remove($expense);
        $this->em->remove($expense);
        $this->em->flush();
        $this->addFlash('success', 'Spesa eliminata.');

        return $this->redirectToRoute('app_expenses');
    }

    /** Elenco per il commercialista: un CSV che Excel apre direttamente. */
    #[Route('/esporta.csv', name: 'app_expenses_csv')]
    public function csv(Request $request): Response
    {
        $expenses = $this->query($this->filters($request));
        $response = new StreamedResponse(function () use ($expenses) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Data', 'Fornitore', 'Descrizione', 'N. documento', 'Categoria', 'Cliente', 'Imponibile', 'IVA', 'Totale', 'Documento allegato', 'Note'], ';', '"', '');
            $n = static fn (string $v) => str_replace('.', ',', $v);
            foreach ($expenses as $e) {
                fputcsv($out, [
                    $e->date->format('d/m/Y'), $e->supplier, $e->description, $e->documentNumber, $e->category?->name, $e->customer?->name,
                    $n($e->netAmount()), $n($e->vatAmount), $n($e->grossAmount), $this->files->exists($e) ? $this->files->exportName($e) : '', $e->notes,
                ], ';', '"', '');
            }
            fclose($out);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition('attachment', 'spese_'.$this->label($request).'.csv'));

        return $response;
    }

    /** Archivio con l'elenco e tutti i documenti delle spese filtrate. */
    #[Route('/esporta.zip', name: 'app_expenses_zip')]
    public function zip(Request $request): Response
    {
        $expenses = $this->query($this->filters($request));
        $tmp = tempnam(sys_get_temp_dir(), 'spese');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $n = static fn (string $v) => str_replace('.', ',', $v);
        $rows = [['Data', 'Fornitore', 'Descrizione', 'N. documento', 'Categoria', 'Cliente', 'Imponibile', 'IVA', 'Totale', 'Documento allegato', 'Note']];
        foreach ($expenses as $e) {
            $name = '';
            if ($this->files->exists($e)) {
                $name = $this->files->exportName($e);
                $zip->addFile($this->files->path($e), 'documenti/'.$name);
            }
            $rows[] = [$e->date->format('d/m/Y'), $e->supplier, $e->description, $e->documentNumber, $e->category?->name, $e->customer?->name, $n($e->netAmount()), $n($e->vatAmount), $n($e->grossAmount), $name, $e->notes];
        }
        $mem = fopen('php://temp', 'w+');
        fwrite($mem, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($mem, $row, ';', '"', '');
        }
        rewind($mem);
        $zip->addFromString('spese.csv', (string) stream_get_contents($mem));
        $zip->close();

        $response = $this->file($tmp, 'spese_'.$this->label($request).'.zip');
        $response->deleteFileAfterSend(true);

        return $response;
    }

    private function form(Expense $expense, Request $request): Response
    {
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $date = self::date($request, 'date');
            $expense->supplier = self::text($request, 'supplier', 200);
            $expense->description = self::text($request, 'description', 300);
            $expense->documentNumber = self::text($request, 'documentNumber', 60);
            $expense->notes = self::text($request, 'notes', 3000);
            $expense->grossAmount = Money::parse($request->request->get('grossAmount'), 2);
            $expense->vatAmount = Money::parse($request->request->get('vatAmount'), 2);
            $categoryId = $request->request->getInt('category');
            $expense->category = $categoryId ? $this->em->getRepository(ExpenseCategory::class)->find($categoryId) : null;
            $customerId = $request->request->getInt('customer');
            $expense->customer = $customerId ? $this->em->getRepository(Customer::class)->find($customerId) : null;

            if (!$date) {
                $errors[] = 'Indica la data della spesa.';
            } else {
                $expense->date = $date;
            }
            if (bccomp($expense->grossAmount, '0', 2) <= 0) {
                $errors[] = 'Indica l\'importo totale della spesa.';
            }
            if (bccomp($expense->vatAmount, '0', 2) < 0 || bccomp($expense->vatAmount, $expense->grossAmount, 2) > 0) {
                $errors[] = 'L\'IVA deve essere compresa tra zero e il totale.';
            }
            $file = $request->files->get('file');
            if (!$errors && $file instanceof UploadedFile && ($error = $this->files->attach($expense, $file))) {
                $errors[] = $error;
            }
            if (!$errors) {
                $expense->toReview = false;
                $this->em->persist($expense);
                $this->em->flush();
                $this->addFlash('success', 'Spesa salvata.');

                return $this->redirectToRoute('app_expenses');
            }
        }

        return $this->render('expense/form.html.twig', [
            'expense' => $expense,
            'errors' => $errors,
            'hasFile' => $this->files->exists($expense),
            'categories' => $this->categories(true, $expense->category),
            'customers' => $this->em->getRepository(Customer::class)->findBy([], ['name' => 'ASC']),
        ], new Response(null, $errors ? 422 : 200));
    }

    /** @param ExpenseCategory[] $categories */
    private function apply(Expense $expense, ExpenseDraft $draft, array $categories): void
    {
        $expense->supplier = $draft->supplier;
        $expense->description = $draft->description;
        $expense->documentNumber = $draft->documentNumber;
        $expense->date = $draft->date ?? $expense->date;
        $expense->grossAmount = $draft->total ?? '0.00';
        $expense->vatAmount = $draft->total !== null && $draft->vat !== null ? $draft->vat : '0.00';
        foreach ($categories as $category) {
            if ($draft->category !== null && mb_strtolower($category->name) === mb_strtolower($draft->category)) {
                $expense->category = $category;
            }
        }
    }

    /** @return ExpenseCategory[] */
    private function categories(bool $onlyActive, ?ExpenseCategory $keep = null): array
    {
        $all = $this->em->getRepository(ExpenseCategory::class)->findBy([], ['name' => 'ASC']);

        return $onlyActive ? array_values(array_filter($all, fn (ExpenseCategory $c) => $c->active || $c === $keep)) : $all;
    }

    /** @return array{from: \DateTimeImmutable, to: \DateTimeImmutable, category: int, customer: int, q: string} */
    private function filters(Request $request): array
    {
        $parse = static function (string $value, string $fallback): \DateTimeImmutable {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            return $d && $d->format('Y-m-d') === $value ? $d : new \DateTimeImmutable($fallback);
        };

        return [
            'from' => $parse($request->query->getString('dal'), 'first day of january this year'),
            'to' => $parse($request->query->getString('al'), 'last day of december this year'),
            'category' => (int) filter_var($request->query->get('categoria'), FILTER_VALIDATE_INT),
            'customer' => (int) filter_var($request->query->get('cliente'), FILTER_VALIDATE_INT),
            'q' => trim($request->query->getString('q')),
        ];
    }

    /** @return Expense[] */
    private function query(array $f): array
    {
        $qb = $this->em->createQueryBuilder()->select('e', 'c', 'cu')->from(Expense::class, 'e')
            ->leftJoin('e.category', 'c')->leftJoin('e.customer', 'cu')
            ->where('e.date BETWEEN :from AND :to')->setParameter('from', $f['from'])->setParameter('to', $f['to'])
            ->orderBy('e.date', 'DESC')->addOrderBy('e.id', 'DESC');
        if ($f['category'] === -1) {
            $qb->andWhere('e.category IS NULL');
        } elseif ($f['category']) {
            $qb->andWhere('e.category = :cat')->setParameter('cat', $f['category']);
        }
        if ($f['customer']) {
            $qb->andWhere('e.customer = :cu')->setParameter('cu', $f['customer']);
        }
        if ($f['q'] !== '') {
            $qb->andWhere('e.supplier LIKE :q OR e.description LIKE :q OR e.documentNumber LIKE :q')->setParameter('q', '%'.addcslashes($f['q'], '%_').'%');
        }

        return $qb->getQuery()->getResult();
    }

    private function label(Request $request): string
    {
        $f = $this->filters($request);

        return $f['from']->format('Y-m-d').'_'.$f['to']->format('Y-m-d');
    }
}
