<?php

namespace App\Command;

use App\Entity\Invoice;
use App\Enum\SdiStatus;
use App\Service\InvoiceWorkflow;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:sdi:sync', 'Aggiorna gli esiti SDI delle fatture inviate (da eseguire con cron)')]
class SdiSyncCommand extends Command
{
    public function __construct(private EntityManagerInterface $em, private InvoiceWorkflow $workflow)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Le fatture consegnate si ricontrollano per 20 giorni: una PA può ancora accettarle o rifiutarle.
        $pending = $this->em->createQuery(
            'SELECT i FROM '.Invoice::class.' i WHERE i.sdiId IS NOT NULL AND (i.sdiStatus = :sent OR (i.sdiStatus = :delivered AND i.sdiSentAt > :since)) ORDER BY i.sdiUpdatedAt ASC'
        )->setParameters(['sent' => SdiStatus::Sent, 'delivered' => SdiStatus::Delivered, 'since' => new \DateTimeImmutable('-20 days')])->getResult();
        foreach ($pending as $n => $invoice) {
            if ($n > 0 && count($pending) > 10) {
                sleep(6); // l'intermediario accetta poche richieste al minuto
            }
            try {
                if ($this->workflow->refreshSdiStatus($invoice)) {
                    $output->writeln(sprintf('Fattura %s: %s', $invoice->label(), $invoice->sdiStatus->label()));
                }
            } catch (\Throwable $e) {
                $output->writeln(sprintf('<error>Fattura %s: %s</error>', $invoice->label(), $e->getMessage()));
            }
        }

        return Command::SUCCESS;
    }
}
