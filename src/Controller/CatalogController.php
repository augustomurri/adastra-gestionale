<?php

namespace App\Controller;

use App\Entity\Service;
use App\Service\CompanyProvider;
use App\Util\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Listino dei servizi preimpostati, da richiamare nelle righe di preventivi e fatture. */
#[Route('/impostazioni/servizi')]
class CatalogController extends StaffController
{
    #[Route('', name: 'app_settings_services')]
    public function index(EntityManagerInterface $em): Response
    {
        return $this->render('settings/services.html.twig', [
            'services' => $em->getRepository(Service::class)->findBy([], ['category' => 'ASC', 'name' => 'ASC']),
        ]);
    }

    #[Route('/nuovo', name: 'app_settings_service_new')]
    #[Route('/{id<\d+>}', name: 'app_settings_service_edit')]
    public function form(Request $request, EntityManagerInterface $em, CompanyProvider $company, ?Service $service = null): Response
    {
        $new = $service === null;
        if ($new) {
            $service = new Service();
            $service->vatRate = $company->get()->defaultVatRate;
        }
        $errors = [];
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $service->name = (string) self::text($request, 'name', 120);
            $service->category = self::text($request, 'category', 60);
            $service->description = (string) (self::text($request, 'description', 1000) ?? $service->name);
            $service->unit = self::text($request, 'unit', 10);
            $service->unitPrice = Money::parse($request->request->get('unitPrice'), 4);
            $service->vatRate = Money::parse($request->request->get('vatRate'), 2);
            $service->active = $request->request->getBoolean('active');
            if ($service->name === '') {
                $errors[] = 'Indica il nome del servizio.';
            }
            if (bccomp($service->unitPrice, '0', 4) < 0) {
                $errors[] = 'Il prezzo non può essere negativo.';
            }
            if (bccomp($service->vatRate, '0', 2) < 0 || bccomp($service->vatRate, '100', 2) > 0) {
                $errors[] = 'L\'aliquota IVA deve essere tra 0 e 100.';
            }
            if (!$errors) {
                $em->persist($service);
                $em->flush();
                $this->addFlash('success', 'Servizio salvato.');

                return $this->redirectToRoute('app_settings_services');
            }
        }

        return $this->render('settings/service.html.twig', ['service' => $service, 'new' => $new, 'errors' => $errors], new Response(null, $errors ? 422 : 200));
    }

    #[Route('/{id<\d+>}/elimina', name: 'app_settings_service_delete', methods: ['POST'])]
    public function delete(Service $service, Request $request, EntityManagerInterface $em): Response
    {
        $this->checkToken($request);
        $em->remove($service);
        $em->flush();
        $this->addFlash('success', 'Servizio eliminato dal listino. I documenti già compilati non cambiano.');

        return $this->redirectToRoute('app_settings_services');
    }
}
