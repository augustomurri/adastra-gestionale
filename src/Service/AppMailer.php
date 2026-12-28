<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/** Tutte le email partono da qui, con la stessa grafica (templates/email/base.html.twig) e il logo allegato in linea. */
class AppMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private CompanyProvider $company,
        private LoggerInterface $logger,
        private string $projectDir,
        private string $appUrl,
        private string $mailFrom = '',
        private string $dsn = '',
    ) {
    }

    /**
     * @param string|string[] $to
     * @return bool false se l'invio non è riuscito (l'errore finisce nel log, l'operazione in corso non si interrompe)
     */
    public function send(string|array $to, string $subject, string $template, array $context = [], ?string $from = null, ?string $replyTo = null): bool
    {
        $to = array_values(array_filter((array) $to));
        $company = $this->company->get();
        if (!$to || !$company->email) {
            return false;
        }
        if ($this->dsn === '' || $this->dsn === 'null://null') {
            // Posta non configurata: meglio dirlo che far credere che l'email sia partita
            $this->logger->warning('Email non inviata: la posta in uscita non è configurata (MAILER_DSN).', ['subject' => $subject]);

            return false;
        }
        // Finché non c'è la casella dell'azienda, si spedisce da quella del server e le risposte vanno all'azienda
        $from = $from ?: ($this->mailFrom ?: null);
        $email = (new TemplatedEmail())
            ->from(new Address($from ?: $company->email, 'Adastra'))
            ->replyTo($replyTo ?: $company->email)
            ->to(...$to)
            ->subject($subject)
            ->htmlTemplate('email/'.$template.'.html.twig')
            ->context($context + ['company' => $company, 'appUrl' => rtrim($this->appUrl, '/'), 'subject' => $subject])
            ->embedFromPath($this->projectDir.'/public/img/logo-white.png', 'logo', 'image/png');
        try {
            $this->mailer->send($email);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Email non inviata: '.$e->getMessage(), ['subject' => $subject]);

            return false;
        }
    }
}
