<?php

namespace App\Command;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand('app:user:create', 'Crea un utente o ne reimposta la password')]
class CreateUserCommand extends Command
{
    public function __construct(private EntityManagerInterface $em, private UserPasswordHasherInterface $hasher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED)
            ->addArgument('name', InputArgument::OPTIONAL, 'Nome mostrato', 'Amministratore')
            ->addArgument('password', InputArgument::OPTIONAL, 'Se manca, ne viene generata una');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = mb_strtolower($input->getArgument('email'));
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        $created = $user === null;
        $user ??= (new User())->setEmail($email)->setName($input->getArgument('name'));
        $password = $input->getArgument('password') ?: rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
        $user->setPassword($this->hasher->hashPassword($user, $password))->setActive(true);
        $this->em->persist($user);
        $this->em->flush();
        $io->success(sprintf('%s %s. Password: %s', $created ? 'Creato' : 'Aggiornato', $email, $password));

        return Command::SUCCESS;
    }
}
