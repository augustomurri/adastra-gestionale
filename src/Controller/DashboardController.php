<?php

namespace App\Controller;

use App\Entity\Invoice;
use App\Entity\Quote;
use App\Enum\DocumentType;
use App\Enum\InvoiceStatus;
use App\Enum\QuoteStatus;
use App\Enum\SdiStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class DashboardController extends AbstractController
{
    #[Route('/', name: 'app_dashboard')]
    public function index(EntityManagerInterface $em): Response
    {
        $year = (int) date('Y');
        $today = new \DateTimeImmutable('today');

        // Fatturato per mese: fatture meno note di credito, al netto dell'IVA
        $rows = $em->getConnection()->fetchAllAssociative(
            'SELECT MONTH(date) m, SUM(CASE WHEN type = :nc THEN -net_total ELSE net_total END) total
             FROM invoice WHERE status = :issued AND year = :y GROUP BY MONTH(date)',
            ['nc' => DocumentType::CreditNote->value, 'issued' => InvoiceStatus::Issued->value, 'y' => $year],
        );
        $months = array_fill(1, 12, 0.0);
        foreach ($rows as $r) {
            $months[(int) $r['m']] = (float) $r['total'];
        }

        $unpaid = $em->createQuery(
            'SELECT i, c FROM '.Invoice::class.' i JOIN i.customer c
             WHERE i.status = :issued AND i.type = :inv AND i.paidAt IS NULL ORDER BY i.dueDate ASC'
        )->setParameters(['issued' => InvoiceStatus::Issued, 'inv' => DocumentType::Invoice])->getResult();
        $due = $overdue = '0.00';
        foreach ($unpaid as $i) {
            $due = bcadd($due, $i->residual(), 2);
            if ($i->isOverdue()) {
                $overdue = bcadd($overdue, $i->residual(), 2);
            }
        }

        $openQuotes = $em->createQuery(
            'SELECT q, c FROM '.Quote::class.' q JOIN q.customer c WHERE q.status IN (:s) ORDER BY q.date DESC, q.number DESC'
        )->setParameter('s', [QuoteStatus::Draft, QuoteStatus::Sent])->getResult();

        $sdiAttention = $em->createQuery(
            'SELECT i, c FROM '.Invoice::class.' i JOIN i.customer c WHERE i.status = :issued AND i.sdiStatus IN (:s) ORDER BY i.date ASC'
        )->setParameters(['issued' => InvoiceStatus::Issued, 's' => [SdiStatus::None, SdiStatus::Rejected, SdiStatus::Error, SdiStatus::NotDelivered]])
            ->setMaxResults(20)->getResult();

        return $this->render('dashboard/index.html.twig', [
            'year' => $year,
            'months' => $months,
            'revenue' => array_sum($months),
            'due' => $due,
            'overdue' => $overdue,
            'unpaid' => $unpaid,
            'openQuotes' => $openQuotes,
            'openQuotesTotal' => array_reduce($openQuotes, fn (string $c, Quote $q) => bcadd($c, $q->netTotal, 2), '0.00'),
            'drafts' => $em->getRepository(Invoice::class)->count(['status' => InvoiceStatus::Draft]),
            'sdiAttention' => $sdiAttention,
            'today' => $today,
        ]);
    }
}
