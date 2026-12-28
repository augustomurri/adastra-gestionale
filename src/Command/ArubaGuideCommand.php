<?php

namespace App\Command;

use App\Service\AppMailer;
use App\Service\CompanyProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Twig\Environment;

#[AsCommand('app:email:aruba-guide', 'Invia la guida per recuperare le credenziali di Aruba Fatturazione Elettronica')]
class ArubaGuideCommand extends Command
{
    public function __construct(private AppMailer $mailer, private Environment $twig, private CompanyProvider $company)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('to', InputArgument::IS_ARRAY, 'Destinatari')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Mittente, se diverso dall\'email aziendale')
            ->addOption('reply-to', null, InputOption::VALUE_REQUIRED, 'Indirizzo a cui arrivano le risposte')
            ->addOption('preview', null, InputOption::VALUE_REQUIRED, 'Non invia: scrive l\'anteprima HTML nel file indicato');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $subject = 'Fatturazione elettronica: servono le credenziali Aruba';
        if ($file = $input->getOption('preview')) {
            file_put_contents($file, $this->twig->render('email/aruba_credentials.html.twig', ['company' => $this->company->get(), 'subject' => $subject]));
            $output->writeln('Anteprima scritta in '.$file);

            return Command::SUCCESS;
        }
        if (!$input->getArgument('to')) {
            $output->writeln('Indica almeno un destinatario.');

            return Command::INVALID;
        }
        $sent = $this->mailer->send(
            $input->getArgument('to'),
            $subject,
            'aruba_credentials',
            [],
            $input->getOption('from'),
            $input->getOption('reply-to'),
        );
        $output->writeln($sent ? 'Email inviata.' : 'Email NON inviata: vedi il log.');

        return $sent ? Command::SUCCESS : Command::FAILURE;
    }
}
