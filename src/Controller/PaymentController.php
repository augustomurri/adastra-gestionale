<?php

namespace App\Controller;

use App\Entity\Payment;
use App\Enum\PaymentMethod;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Storico dei pagamenti ricevuti. */
#[Route('/pagamenti')]
class PaymentController extends StaffController
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    #[Route('', name: 'app_payments')]
    public function index(Request $request): Response
    {
        [$payments, $f] = $this->filtered($request);
        $total = '0.00';
        $byMethod = [];
        foreach ($payments as $p) {
            $total = bcadd($total, $p->amount, 2);
            $byMethod[$p->method->label()] = bcadd($byMethod[$p->method->label()] ?? '0', $p->amount, 2);
        }
        arsort($byMethod, SORT_NUMERIC);

        return $this->render('payment/index.html.twig', $f + ['payments' => $payments, 'total' => $total, 'byMethod' => $byMethod, 'methods' => PaymentMethod::cases()]);
    }

    #[Route('/esporta.csv', name: 'app_payments_csv')]
    public function csv(Request $request): Response
    {
        [$payments, $f] = $this->filtered($request);
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Data', 'Fattura', 'Cliente', 'Metodo', 'ID transazione', 'Note', 'Importo'], ';', '"', '');
        foreach ($payments as $p) {
            fputcsv($out, [$p->date->format('d/m/Y'), $p->invoice->label(), $p->invoice->customer->name, $p->method->label(), $p->transactionId, $p->notes, number_format((float) $p->amount, 2, ',', '')], ';', '"', '');
        }
        rewind($out);

        return new Response(stream_get_contents($out), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', sprintf('pagamenti_%s_%s.csv', $f['from']->format('Y-m-d'), $f['to']->format('Y-m-d'))),
        ]);
    }

    /** @return array{0: Payment[], 1: array<string, mixed>} */
    private function filtered(Request $request): array
    {
        $q = $request->query;
        $date = static fn (string $k, string $default) => \DateTimeImmutable::createFromFormat('!Y-m-d', $q->getString($k)) ?: new \DateTimeImmutable($default);
        $from = $date('dal', 'first day of january this year');
        $to = $date('al', 'last day of december this year');
        $method = PaymentMethod::tryFrom($q->getString('metodo'));
        $search = trim($q->getString('q'));

        $qb = $this->em->createQueryBuilder()->select('p', 'i', 'c')->from(Payment::class, 'p')->join('p.invoice', 'i')->join('i.customer', 'c')
            ->where('p.date BETWEEN :from AND :to')->setParameter('from', $from)->setParameter('to', $to)
            ->orderBy('p.date', 'DESC')->addOrderBy('p.id', 'DESC');
        if ($method) {
            $qb->andWhere('p.method = :m')->setParameter('m', $method);
        }
        if ($search !== '') {
            $qb->andWhere('c.name LIKE :q OR p.transactionId LIKE :q OR p.notes LIKE :q OR i.number = :n')->setParameter('q', '%'.addcslashes($search, '%_').'%')->setParameter('n', (int) $search);
        }

        return [$qb->getQuery()->getResult(), ['from' => $from, 'to' => $to, 'method' => $method, 'q' => $search]];
    }
}
