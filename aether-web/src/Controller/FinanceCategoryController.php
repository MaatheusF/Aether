<?php

namespace App\Controller;

use App\Entity\User;
use App\Finance\Model\EntryType;
use App\Finance\Service\CategoryService;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Categorias do módulo Finanças (ver docs/finance/SCOPE.md § Categorias).
 */
#[Route('/financas/categorias')]
final class FinanceCategoryController extends AbstractController
{
    public function __construct(private readonly CategoryService $categories)
    {
    }

    #[Route('', name: 'app_finance_categorias', methods: ['GET'])]
    public function lista(): Response
    {
        return $this->render('finance/categorias.html.twig', $this->telaPadrao());
    }

    #[Route('/novo', name: 'app_finance_categoria_novo', methods: ['POST'])]
    public function novo(Request $request): Response
    {
        $this->validarCsrfOuFalhar($request);
        $usuario = $this->usuarioAtual();

        try {
            $tipo = EntryType::from((string) $request->request->get('type'));
            $this->categories->create($usuario, (string) $request->request->get('name'), $tipo);
        } catch (\InvalidArgumentException|\ValueError $e) {
            return $this->render('finance/categorias.html.twig', $this->telaPadrao($e->getMessage()));
        }

        return $this->redirectToRoute('app_finance_categorias');
    }

    #[Route('/{id<\d+>}/editar', name: 'app_finance_categoria_editar', methods: ['POST'])]
    public function editar(Request $request, int $id): Response
    {
        $this->validarCsrfOuFalhar($request);
        $usuario = $this->usuarioAtual();

        try {
            $this->categories->rename($usuario, $id, (string) $request->request->get('name'));

            $limite = trim(str_replace(',', '.', (string) $request->request->get('budget_limit')));
            $this->categories->setBudgetLimit($usuario, $id, '' !== $limite ? $limite : null);
        } catch (\InvalidArgumentException $e) {
            return $this->render('finance/categorias.html.twig', $this->telaPadrao($e->getMessage()));
        }

        return $this->redirectToRoute('app_finance_categorias');
    }

    #[Route('/{id<\d+>}/excluir', name: 'app_finance_categoria_excluir', methods: ['POST'])]
    public function excluir(Request $request, int $id): Response
    {
        $this->validarCsrfOuFalhar($request);

        try {
            $this->categories->delete($this->usuarioAtual(), $id);
        } catch (ForeignKeyConstraintViolationException) {
            return $this->render('finance/categorias.html.twig', $this->telaPadrao(
                'Esta categoria esta em uso em lancamentos ou recorrencias e nao pode ser excluida.',
            ));
        }

        return $this->redirectToRoute('app_finance_categorias');
    }

    // --- helpers privados ---

    /**
     * @return array{receitas: array, despesas: array, error: string|null}
     */
    private function telaPadrao(?string $error = null): array
    {
        $usuario = $this->usuarioAtual();

        return [
            'receitas' => $this->categories->listForUser($usuario, EntryType::Income),
            'despesas' => $this->categories->listForUser($usuario, EntryType::Expense),
            'error' => $error,
        ];
    }

    private function usuarioAtual(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('Usuario nao autenticado.');
        }

        return $user;
    }

    private function validarCsrfOuFalhar(Request $request): void
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalido.');
        }
    }
}
