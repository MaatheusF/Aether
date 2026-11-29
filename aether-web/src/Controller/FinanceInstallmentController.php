<?php

namespace App\Controller;

use App\Entity\User;
use App\Finance\Service\CategoryService;
use App\Finance\Service\InstallmentService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Compra parcelada do módulo Finanças (ver docs/finance/SCOPE.md § Compra
 * parcelada).
 */
#[Route('/financas/parcelamentos')]
final class FinanceInstallmentController extends AbstractController
{
    public function __construct(
        private readonly InstallmentService $installments,
        private readonly CategoryService $categories,
    ) {
    }

    #[Route('/novo', name: 'app_finance_parcelamento_novo', methods: ['GET', 'POST'])]
    public function novo(Request $request): Response
    {
        $usuario = $this->usuarioAtual();
        $template = $this->ehRequisicaoModal($request) ? 'finance/parcelamento_novo_modal.html.twig' : 'finance/parcelamento_novo.html.twig';

        if ($request->isMethod('POST')) {
            $this->validarCsrfOuFalhar($request);

            try {
                $grupo = $this->installments->create(
                    $usuario,
                    (int) $request->request->get('category_id'),
                    (string) $request->request->get('description'),
                    str_replace(',', '.', (string) $request->request->get('total_amount')),
                    (int) $request->request->get('total_installments'),
                    $this->dataDoFormulario($request),
                );

                if ($this->ehRequisicaoModal($request)) {
                    return new Response('', Response::HTTP_NO_CONTENT, [
                        'X-Modal-Redirect' => $this->generateUrl('app_finance_parcelamento', ['id' => $grupo->id]),
                    ]);
                }

                return $this->redirectToRoute('app_finance_parcelamento', ['id' => $grupo->id]);
            } catch (\InvalidArgumentException $e) {
                return $this->render($template, [
                    'categorias' => $this->categories->listForUser($usuario),
                    'error' => $e->getMessage(),
                    'valores' => $request->request->all(),
                ]);
            }
        }

        return $this->render($template, [
            'categorias' => $this->categories->listForUser($usuario),
            'error' => null,
            'valores' => ['reference_date' => (new \DateTimeImmutable('today'))->format('Y-m-d')],
        ]);
    }

    #[Route('/{id<\d+>}', name: 'app_finance_parcelamento', methods: ['GET'])]
    public function detalhe(int $id): Response
    {
        $usuario = $this->usuarioAtual();
        $grupo = $this->installments->findGroupOrFail($usuario, $id);

        return $this->render('finance/parcelamento_detalhe.html.twig', [
            'grupo' => $grupo,
            'parcelas' => $this->installments->listEntries($grupo),
        ]);
    }

    #[Route('/{id<\d+>}/excluir', name: 'app_finance_parcelamento_excluir', methods: ['POST'])]
    public function excluir(Request $request, int $id): Response
    {
        $this->validarCsrfOuFalhar($request);
        $this->installments->delete($this->usuarioAtual(), $id);

        return $this->redirectToRoute('app_finance');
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

    /**
     * Ver nota equivalente em FinanceController::ehRequisicaoModal().
     */
    private function ehRequisicaoModal(Request $request): bool
    {
        return '1' === $request->headers->get('X-Modal');
    }

    private function dataDoFormulario(Request $request): \DateTimeImmutable
    {
        $data = (string) $request->request->get('reference_date');

        try {
            return new \DateTimeImmutable('' !== $data ? $data : 'today');
        } catch (\Exception) {
            return new \DateTimeImmutable('today');
        }
    }
}
