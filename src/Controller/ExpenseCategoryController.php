<?php

namespace App\Controller;

use App\Entity\Expense;
use App\Entity\ExpenseCategory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/impostazioni/categorie-spese')]
class ExpenseCategoryController extends StaffController
{
    #[Route('', name: 'app_settings_expense_categories')]
    public function index(Request $request, EntityManagerInterface $em): Response
    {
        $repo = $em->getRepository(ExpenseCategory::class);
        if ($request->isMethod('POST')) {
            $this->checkToken($request);
            $name = (string) self::text($request, 'name', 80);
            $id = $request->request->getInt('id');
            $category = $id ? $repo->find($id) : null;
            $twin = $name !== '' ? $repo->findOneBy(['name' => $name]) : null;
            if ($request->request->has('delete') && $category) {
                $used = $em->getRepository(Expense::class)->count(['category' => $category]);
                if ($used > 0) {
                    $category->active = false;
                    $this->addFlash('success', sprintf('«%s» è usata da %d spese: l\'ho nascosta invece di eliminarla.', $category->name, $used));
                } else {
                    $em->remove($category);
                    $this->addFlash('success', 'Categoria eliminata.');
                }
            } elseif ($name === '') {
                $this->addFlash('error', 'Indica il nome della categoria.');
            } elseif ($twin && $twin !== $category) {
                $this->addFlash('error', 'Esiste già una categoria «'.$name.'».');
            } else {
                $category ??= new ExpenseCategory();
                $category->name = $name;
                $category->active = !$id || $request->request->getBoolean('active');
                $em->persist($category);
                $this->addFlash('success', 'Categoria salvata.');
            }
            $em->flush();

            return $this->redirectToRoute('app_settings_expense_categories');
        }

        return $this->render('settings/expense_categories.html.twig', ['categories' => $repo->findBy([], ['name' => 'ASC'])]);
    }
}
