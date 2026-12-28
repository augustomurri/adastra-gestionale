<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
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
        private ?Vault\VaultCipher $cipher = null,
        private ?EventDispatcherInterface $dispatcher = null,
    ) {
    }

    /** Perché l'ultimo invio non è riuscito, in parole adatte a chi configura la posta. */
    public ?string $lastError = null;

    /** Da dove partono le email in questo momento: smtp (impostazioni), server (posta del server) oppure none. */
    public function mode(): string
    {
        if ($this->company->get()->hasSmtp()) {
            return 'smtp';
        }

        return $this->dsn === '' || $this->dsn === 'null://null' ? 'none' : 'server';
    }

    public function encryptPassword(string $plain): string
    {
        return $this->cipher->encrypt($plain, 'smtp');
    }

    private function smtpDsn(\App\Entity\Company $c): string
    {
        $auth = '';
        if ((string) $c->smtpUsername !== '') {
            $password = $c->smtpPassword ? $this->cipher->decrypt($c->smtpPassword, 'smtp') : '';
            $auth = rawurlencode($c->smtpUsername).':'.rawurlencode($password).'@';
        }
        $port = $c->smtpPort ?: ($c->smtpEncryption === 'ssl' ? 465 : 587);

        return match ($c->smtpEncryption) {
            'ssl' => sprintf('smtps://%s%s:%d', $auth, $c->smtpHost, $port),
            'none' => sprintf('smtp://%s%s:%d?auto_tls=false', $auth, $c->smtpHost, $port),
            default => sprintf('smtp://%s%s:%d?require_tls=true', $auth, $c->smtpHost, $port),
        };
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
        $this->lastError = null;
        $mode = $this->mode();
        if ($mode === 'none') {
            // Posta non configurata: meglio dirlo che far credere che l'email sia partita
            $this->lastError = 'La posta in uscita non è configurata.';
            $this->logger->warning('Email non inviata: la posta in uscita non è configurata.', ['subject' => $subject]);

            return false;
        }
        if ($mode === 'smtp') {
            $from = $from ?: ($company->smtpFromEmail ?: null);
        } else {
            // Senza SMTP dell'azienda si spedisce dalla casella del server e le risposte vanno all'azienda
            $from = $from ?: ($this->mailFrom ?: null);
        }
        $email = (new TemplatedEmail())
            ->from(new Address($from ?: $company->email, $mode === 'smtp' && $company->smtpFromName ? $company->smtpFromName : 'Adastra'))
            ->replyTo($replyTo ?: $company->email)
            ->to(...$to)
            ->subject($subject)
            ->htmlTemplate('email/'.$template.'.html.twig')
            ->context($context + ['company' => $company, 'appUrl' => rtrim($this->appUrl, '/'), 'subject' => $subject])
            ->embedFromPath($this->projectDir.'/public/img/logo-white.png', 'logo', 'image/png');
        try {
            if ($mode === 'smtp') {
                Transport::fromDsn($this->smtpDsn($company), $this->dispatcher)->send($email);
            } else {
                $this->mailer->send($email);
            }

            return true;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->logger->error('Email non inviata: '.$e->getMessage(), ['subject' => $subject]);

            return false;
        }
    }
}
