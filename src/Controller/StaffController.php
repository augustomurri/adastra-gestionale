<?php

namespace App\Controller;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;

abstract class StaffController extends AbstractController
{
    protected function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('action', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Sessione scaduta: ricarica la pagina.');
        }
    }

    protected function me(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }

    protected static function text(Request $request, string $key, int $max): ?string
    {
        $value = mb_substr(trim($request->request->getString($key)), 0, $max);

        return $value === '' ? null : $value;
    }

    protected static function date(Request $request, string $key): ?\DateTimeImmutable
    {
        $value = $request->request->getString($key);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }
}
