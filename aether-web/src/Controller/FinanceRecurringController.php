<?php

namespace App\Controller;

use App\Entity\User;
use App\Finance\Model\EntryType;
use App\Finance\Service\CategoryService;
use App\Finance\Service\RecurringTemplateService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Modelos de recorrência do módulo Finanças, incluindo a tela dedicada do
 * salário mensal padrão (ver docs/finance/SCOPE.md § Recorrência e §
 * Configuração: salário mensal padrão).
 */
#[Route('/financas/recorrencias')]
final class FinanceRecurringController extends AbstractController
{
    public function __construct(
        private readonly RecurringTemplateService $recurring,
        private readonly CategoryService $categories,
    ) {
    }

    #[Route('', name: 'app_finance_recorrencias', methods: ['GET'])]
    public function lista(): Response
    {
        return $this->render('finance/recorrencias.html.twig', $this->telaPadrao());
    }

    #[Route('/novo', name: 'app_finance_recorrencia_novo', methods: ['POST'])]
    public function novo(Request $request): Response
    {
        $this->validarCsrfOuFalhar($request);
        $usuario = $this->usuarioAtual();

        try {
            $this->recurring->create(
                $usuario,
                (int) $request->request->get('category_id'),
                (string) $request->request->get('description'),
                str_replace(',', '.', (string) $request->request->get('default_amount')),
                (int) $request->request->get('day_of_month'),
                $this->mesDeInicioDoFormulario($request),
            );
        } catch (\InvalidArgumentException $e) {
            return $this->render('finance/recorrencias.html.twig', $this->telaPadrao($e->getMessage()));
        }

        return $this->redirectToRoute('app_finance_recorrencias');
    }

    /**
     * Para de gerar novos lançamentos a partir deste modelo, sem apagar o
     * modelo nem nenhum lançamento já gerado (ver
     * RecurringTemplateService::finalize()).
     */
    #[Route('/{id<\d+>}/finalizar', name: 'app_finance_recorrencia_finalizar', methods: ['POST'])]
    public function finalizar(Request $request, int $id): Response
    {
        $this->validarCsrfOuFalhar($request);
        $this->recurring->finalize($this->usuarioAtual(), $id);

        return $this->redirectToRoute('app_finance_recorrencias');
    }

    #[Route('/{id<\d+>}/editar', name: 'app_finance_recorrencia_editar', methods: ['POST'])]
    public function editar(Request $request, int $id): Response
    {
        $this->validarCsrfOuFalhar($request);
        $usuario = $this->usuarioAtual();

        try {
            $this->recurring->update(
                $usuario,
                $id,
                (int) $request->request->get('category_id'),
                (string) $request->request->get('description'),
                str_replace(',', '.', (string) $request->request->get('default_amount')),
                (int) $request->request->get('day_of_month'),
                null !== $request->request->get('active'),
            );
        } catch (\InvalidArgumentException $e) {
            return $this->render('finance/recorrencias.html.twig', $this->telaPadrao($e->getMessage()));
        }

        return $this->redirectToRoute('app_finance_recorrencias');
    }

    #[Route('/{id<\d+>}/excluir', name: 'app_finance_recorrencia_excluir', methods: ['POST'])]
    public function excluir(Request $request, int $id): Response
    {
        $this->validarCsrfOuFalhar($request);
        $this->recurring->delete($this->usuarioAtual(), $id);

        return $this->redirectToRoute('app_finance_recorrencias');
    }

    #[Route('/salario', name: 'app_finance_salario', methods: ['GET', 'POST'])]
    public function salario(Request $request): Response
    {
        $usuario = $this->usuarioAtual();

        if ($request->isMethod('POST')) {
            $this->validarCsrfOuFalhar($request);

            try {
                $this->recurring->saveSalaryDefault(
                    $usuario,
                    (int) $request->request->get('category_id'),
                    str_replace(',', '.', (string) $request->request->get('default_amount')),
                    (int) $request->request->get('day_of_month'),
                );

                return $this->redirectToRoute('app_finance_salario');
            } catch (\InvalidArgumentException $e) {
                return $this->render('finance/salario.html.twig', $this->telaSalario($e->getMessage()));
            }
        }

        return $this->render('finance/salario.html.twig', $this->telaSalario());
    }

    // --- helpers privados ---

    /**
     * @return array{modelos: array, categorias: array, error: string|null}
     */
    private function telaPadrao(?string $error = null): array
    {
        $usuario = $this->usuarioAtual();

        $modelos = array_filter(
            $this->recurring->listActiveForUser($usuario),
            static fn ($template) => !$template->isSalaryDefault,
        );

        return [
            'modelos' => $modelos,
            'categorias' => $this->categories->listForUser($usuario),
            'error' => $error,
        ];
    }

    /**
     * @return array{salario: mixed, categorias: array, error: string|null}
     */
    private function telaSalario(?string $error = null): array
    {
        $usuario = $this->usuarioAtual();

        return [
            'salario' => $this->recurring->salaryDefaultForUser($usuario),
            'categorias' => $this->categories->listForUser($usuario, EntryType::Income),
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

    /**
     * Lê o campo "Mês de início" (<input type="month">, formato "AAAA-MM")
     * -- se vier vazio ou num formato inesperado, cai pro mês atual (mesmo
     * padrão de antes, quando o campo não existia).
     */
    private function mesDeInicioDoFormulario(Request $request): \DateTimeImmutable
    {
        $valor = (string) $request->request->get('start_month');

        if (1 === preg_match('/^(\d{4})-(\d{2})$/', $valor, $m)) {
            try {
                return new \DateTimeImmutable(sprintf('%04d-%02d-01', (int) $m[1], (int) $m[2]));
            } catch (\Exception) {
                // cai pro padrao abaixo
            }
        }

        return new \DateTimeImmutable('first day of this month');
    }
}
