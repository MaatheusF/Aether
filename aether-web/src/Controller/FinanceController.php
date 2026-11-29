<?php

namespace App\Controller;

use App\Entity\User;
use App\Finance\Service\CategoryService;
use App\Finance\Service\EntryService;
use App\Finance\Service\RecurringTemplateService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Módulo Finanças — lançamentos de renda/despesa por mês (ver
 * docs/finance/SCOPE.md). 100% Symfony, sem o Core: dados em
 * App\Finance\Repository via SQL puro, sem Doctrine ORM (ver §
 * Arquitetura).
 */
#[Route('/financas')]
final class FinanceController extends AbstractController
{
    public function __construct(
        private readonly EntryService $entries,
        private readonly CategoryService $categories,
        private readonly RecurringTemplateService $recurring,
    ) {
    }

    #[Route('', name: 'app_finance', methods: ['GET'])]
    public function lista(Request $request): Response
    {
        $usuario = $this->usuarioAtual();
        [$ano, $mes] = $this->mesDaQuery($request);

        // Gera os lancamentos de modelos de recorrencia (inclusive o
        // salario padrao, que e um caso particular) que ainda faltam
        // neste mes -- idempotente, seguro de rodar em toda visita (ver
        // docs/finance/SCOPE.md § Recorrencia).
        $this->recurring->generateMissingForMonth($usuario, $ano, $mes);

        $lancamentos = $this->entries->listForMonth($usuario, $ano, $mes);
        $resumo = $this->entries->summarize($lancamentos);
        $referencia = new \DateTimeImmutable(sprintf('%04d-%02d-01', $ano, $mes));

        return $this->render('finance/lista.html.twig', [
            'lancamentos' => $lancamentos,
            'resumo' => $resumo,
            'ano' => $ano,
            'mes' => $mes,
            'nomeMes' => $this->nomeDoMes($mes),
            'referencia' => $referencia,
            'anterior' => $referencia->modify('-1 month'),
            'proximo' => $referencia->modify('+1 month'),
            'hoje' => new \DateTimeImmutable('today'),
        ]);
    }

    #[Route('/novo', name: 'app_finance_novo', methods: ['GET', 'POST'])]
    public function novo(Request $request): Response
    {
        $usuario = $this->usuarioAtual();
        [$ano, $mes] = $this->mesDaQuery($request);
        $template = $this->templateDoFormulario($request);

        if ($request->isMethod('POST')) {
            $this->validarCsrfOuFalhar($request);

            try {
                $this->entries->create(
                    $usuario,
                    (int) $request->request->get('category_id'),
                    (string) $request->request->get('description'),
                    $this->valorDoFormulario($request),
                    $this->dataDoFormulario($request),
                );

                return $this->respostaDeSucesso($request, 'app_finance', ['ano' => $ano, 'mes' => $mes]);
            } catch (\InvalidArgumentException $e) {
                return $this->render($template, [
                    'lancamento' => null,
                    'categorias' => $this->categories->listForUser($usuario),
                    'error' => $e->getMessage(),
                    'valores' => $request->request->all(),
                    'ano' => $ano,
                    'mes' => $mes,
                ]);
            }
        }

        return $this->render($template, [
            'lancamento' => null,
            'categorias' => $this->categories->listForUser($usuario),
            'error' => null,
            'valores' => ['reference_date' => sprintf('%04d-%02d-%02d', $ano, $mes, min(15, 28))],
            'ano' => $ano,
            'mes' => $mes,
        ]);
    }

    #[Route('/{id<\d+>}/editar', name: 'app_finance_editar', methods: ['GET', 'POST'])]
    public function editar(Request $request, int $id): Response
    {
        $usuario = $this->usuarioAtual();
        $lancamento = $this->entries->findOrFail($usuario, $id);
        [$ano, $mes] = $this->mesDaQuery($request);
        $template = $this->templateDoFormulario($request);

        if ($request->isMethod('POST')) {
            $this->validarCsrfOuFalhar($request);

            try {
                $this->entries->update(
                    $usuario,
                    $id,
                    (int) $request->request->get('category_id'),
                    (string) $request->request->get('description'),
                    $this->valorDoFormulario($request),
                    $this->dataDoFormulario($request),
                );

                return $this->respostaDeSucesso($request, 'app_finance', ['ano' => $ano, 'mes' => $mes]);
            } catch (\InvalidArgumentException $e) {
                return $this->render($template, [
                    'lancamento' => $lancamento,
                    'categorias' => $this->categories->listForUser($usuario),
                    'error' => $e->getMessage(),
                    'valores' => $request->request->all(),
                    'ano' => $ano,
                    'mes' => $mes,
                ]);
            }
        }

        return $this->render($template, [
            'lancamento' => $lancamento,
            'categorias' => $this->categories->listForUser($usuario),
            'error' => null,
            'valores' => [
                'category_id' => $lancamento->categoryId,
                'description' => $lancamento->description,
                'amount' => $lancamento->amount,
                'reference_date' => $lancamento->referenceDate->format('Y-m-d'),
            ],
            'ano' => $ano,
            'mes' => $mes,
        ]);
    }

    #[Route('/{id<\d+>}/excluir', name: 'app_finance_excluir', methods: ['POST'])]
    public function excluir(Request $request, int $id): Response
    {
        $this->validarCsrfOuFalhar($request);
        $this->entries->delete($this->usuarioAtual(), $id);

        return $this->redirectToRoute('app_finance', $this->mesDoPost($request));
    }

    #[Route('/{id<\d+>}/pagar', name: 'app_finance_pagar', methods: ['POST'])]
    public function pagar(Request $request, int $id): Response
    {
        $this->validarCsrfOuFalhar($request);
        $this->entries->markAsPaid($this->usuarioAtual(), $id);

        return $this->redirectToRoute('app_finance', $this->mesDoPost($request));
    }

    #[Route('/{id<\d+>}/cancelar', name: 'app_finance_cancelar', methods: ['POST'])]
    public function cancelar(Request $request, int $id): Response
    {
        $this->validarCsrfOuFalhar($request);
        $this->entries->markAsCancelled($this->usuarioAtual(), $id);

        return $this->redirectToRoute('app_finance', $this->mesDoPost($request));
    }

    #[Route('/{id<\d+>}/planejar', name: 'app_finance_planejar', methods: ['POST'])]
    public function planejar(Request $request, int $id): Response
    {
        $this->validarCsrfOuFalhar($request);
        $this->entries->markAsPlanned($this->usuarioAtual(), $id);

        return $this->redirectToRoute('app_finance', $this->mesDoPost($request));
    }

    // --- helpers privados ---

    private function usuarioAtual(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            // access_control (security.yaml) ja exige ROLE_USER em toda
            // rota -- isso so dispara se a configuracao de seguranca
            // mudar e deixar de proteger /financas por engano.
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
     * Novo lançamento/editar lançamento abrem como modal (ver
     * public/js/components/modal.js) -- o JS manda o header X-Modal pra
     * pedir só o fragmento, sem o layout inteiro. Sem o header (acesso
     * direto pela URL, sem JS), cai na página cheia de sempre.
     */
    private function ehRequisicaoModal(Request $request): bool
    {
        return '1' === $request->headers->get('X-Modal');
    }

    private function templateDoFormulario(Request $request): string
    {
        return $this->ehRequisicaoModal($request) ? 'finance/formulario_modal.html.twig' : 'finance/formulario.html.twig';
    }

    /**
     * Numa requisição de modal, o JS trata um redirect HTTP normal como
     * "conteúdo da própria resposta" (ele faz fetch()), então ao invés de
     * redirecionar devolvemos 204 com a URL de destino num header -- o JS
     * lê o header e navega de verdade pra lá, recarregando a tela com os
     * dados atualizados.
     *
     * @param array<string, mixed> $parametrosRota
     */
    private function respostaDeSucesso(Request $request, string $rota, array $parametrosRota): Response
    {
        if ($this->ehRequisicaoModal($request)) {
            return new Response('', Response::HTTP_NO_CONTENT, [
                'X-Modal-Redirect' => $this->generateUrl($rota, $parametrosRota),
            ]);
        }

        return $this->redirectToRoute($rota, $parametrosRota);
    }

    private function valorDoFormulario(Request $request): string
    {
        return trim(str_replace(',', '.', (string) $request->request->get('amount')));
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

    /**
     * @return array{0: int, 1: int}
     */
    private function mesDaQuery(Request $request): array
    {
        $hoje = new \DateTimeImmutable('today');

        return [
            (int) $request->query->get('ano', $hoje->format('Y')),
            (int) $request->query->get('mes', $hoje->format('n')),
        ];
    }

    /**
     * @return array{ano: int, mes: int}
     */
    private function mesDoPost(Request $request): array
    {
        $hoje = new \DateTimeImmutable('today');

        return [
            'ano' => (int) $request->request->get('ano', $hoje->format('Y')),
            'mes' => (int) $request->request->get('mes', $hoje->format('n')),
        ];
    }

    private function nomeDoMes(int $mes): string
    {
        static $nomes = [
            1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Marco', 4 => 'Abril',
            5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
            9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
        ];

        return $nomes[$mes] ?? (string) $mes;
    }
}
