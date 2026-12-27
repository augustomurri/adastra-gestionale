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
        $pending = $this->em->getRepository(Invoice::class)->findBy(['sdiStatus' => SdiStatus::Sent]);
        foreach ($pending as $invoice) {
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
