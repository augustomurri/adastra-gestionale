<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;

/** Chi apre una pagina che non gli spetta torna alla propria area, se la richiesta è una normale navigazione. */
class AccessDeniedHandler implements AccessDeniedHandlerInterface
{
    public function __construct(private Security $security, private UrlGeneratorInterface $urls)
    {
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): ?Response
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$request->isMethod('GET') || $request->isXmlHttpRequest()) {
            return null;
        }
        $home = $user->isStaff() ? 'app_dashboard' : 'portal_home';
        if ($request->attributes->get('_route') === $home) {
            return null;
        }

        return new RedirectResponse($this->urls->generate($home));
    }
}
