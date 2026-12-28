<?php

namespace App\Command;

use App\Entity\User;
use App\Security\Totp;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:user:2fa-reset', 'Toglie la verifica in due passaggi a un utente che ha perso telefono e codici di riserva')]
class TwoFactorResetCommand extends Command
{
    public function __construct(private EntityManagerInterface $em, private Totp $totp)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => mb_strtolower($input->getArgument('email'))]);
        if (!$user) {
            $output->writeln('Utente non trovato.');

            return Command::FAILURE;
        }
        $this->totp->disable($user);
        $this->em->flush();
        $output->writeln('Verifica in due passaggi tolta a '.$user->getEmail().'.');

        return Command::SUCCESS;
    }
}
