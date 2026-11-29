<?php

namespace App\Controller;

use App\Entity\User;
use App\Finance\Model\EntryType;
use App\Finance\Service\CategoryService;
use App\Finance\Service\EntryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Indicadores e gráficos -- visão individual, mensal e anual (ver
 * docs/finance/SCOPE.md § Indicadores e gráficos). Sem lib de gráfico: o
 * donut de categorias e as "barras" são CSS puro (conic-gradient() e divs,
 * ver public/css/pages/finance.css), pra não adicionar dependência nova só
 * pra isso.
 */
#[Route('/financas/indicadores')]
final class FinanceIndicatorController extends AbstractController
{
    /**
     * Paleta fixa usada para colorir o donut/legenda de categorias --
     * primeira cor é a cor de destaque do próprio Aether (ver favicon em
     * layout/app_base.html.twig), as demais são só pra distinguir fatias.
     */
    private const PALETA_CATEGORIAS = [
        '#FF8A1F', '#4F8EF7', '#2BB673', '#E5484D', '#B57EDC',
        '#F4C430', '#20B2AA', '#FF6FA5', '#8D6E63', '#6C7A89',
    ];

    public function __construct(
        private readonly EntryService $entries,
        private readonly CategoryService $categories,
    ) {
    }

    #[Route('', name: 'app_finance_indicadores', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $usuario = $this->usuarioAtual();
        $hoje = new \DateTimeImmutable('today');
        $ano = (int) $request->query->get('ano', $hoje->format('Y'));

        if ('anual' === $request->query->get('periodo')) {
            return $this->anual($usuario, $ano, (int) $request->query->get('mes', $hoje->format('n')));
        }

        return $this->mensal($usuario, $ano, (int) $request->query->get('mes', $hoje->format('n')));
    }

    private function mensal(User $usuario, int $ano, int $mes): Response
    {
        $lancamentos = $this->entries->listForMonth($usuario, $ano, $mes);
        $resumo = $this->entries->summarize($lancamentos);
        $realizado = $this->entries->summarizeRealizado($lancamentos);
        $status = $this->entries->countsByStatus($lancamentos);

        $categorias = [];
        foreach ($this->categories->listForUser($usuario, EntryType::Expense) as $categoria) {
            $categorias[$categoria->id] = $categoria;
        }

        $linhasCategoria = [];
        foreach ($this->entries->totalsByCategory($lancamentos, EntryType::Expense) as $categoriaId => $total) {
            $categoria = $categorias[$categoriaId] ?? null;
            $limite = null !== $categoria && null !== $categoria->budgetLimit ? (float) $categoria->budgetLimit : null;

            $linhasCategoria[] = [
                'nome' => null !== $categoria ? $categoria->name : '—',
                'total' => $total,
                'limite' => $limite,
                'percentual' => null !== $limite && $limite > 0 ? min(100, ($total / $limite) * 100) : null,
                'estourou' => null !== $limite && $total > $limite,
            ];
        }
        usort($linhasCategoria, static fn ($a, $b) => $b['total'] <=> $a['total']);
        $donut = $this->montarDonut($linhasCategoria);

        $evolucao = [];
        for ($i = 5; $i >= 0; --$i) {
            $referenciaMes = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $ano, $mes)))->modify("-{$i} months");
            $resumoMes = $this->entries->summarize(
                $this->entries->listForMonth($usuario, (int) $referenciaMes->format('Y'), (int) $referenciaMes->format('n')),
            );
            $evolucao[] = [
                'label' => $this->nomeMesCurto((int) $referenciaMes->format('n')).'/'.$referenciaMes->format('y'),
                'balance' => $resumoMes['balance'],
            ];
        }
        $maiorAbsoluto = max(array_map(static fn ($e) => abs($e['balance']), $evolucao) ?: [1]) ?: 1;

        $referencia = new \DateTimeImmutable(sprintf('%04d-%02d-01', $ano, $mes));

        return $this->render('finance/indicadores.html.twig', [
            'periodo' => 'mensal',
            'ano' => $ano,
            'mes' => $mes,
            'nomeMes' => $this->nomeMesLongo($mes),
            'referencia' => $referencia,
            'anterior' => $referencia->modify('-1 month'),
            'proximo' => $referencia->modify('+1 month'),
            'resumo' => $resumo,
            'realizado' => $realizado,
            'status' => $status,
            'donut' => $donut,
            'evolucao' => $evolucao,
            'maiorAbsoluto' => $maiorAbsoluto,
        ]);
    }

    private function anual(User $usuario, int $ano, int $mes): Response
    {
        $lancamentos = $this->entries->listForYear($usuario, $ano);
        $resumo = $this->entries->summarize($lancamentos);

        $meses = [];
        for ($m = 1; $m <= 12; ++$m) {
            $doMes = array_values(array_filter($lancamentos, static fn ($e) => (int) $e->referenceDate->format('n') === $m));
            $resumoMes = $this->entries->summarize($doMes);
            $meses[] = [
                'label' => $this->nomeMesCurto($m),
                'income' => $resumoMes['income'],
                'expense' => $resumoMes['expense'],
                'balance' => $resumoMes['balance'],
                'incomeLabel' => $this->formatoCompacto($resumoMes['income']),
                'expenseLabel' => $this->formatoCompacto($resumoMes['expense']),
            ];
        }
        $maiorValor = max(array_map(static fn ($m) => max($m['income'], $m['expense']), $meses) ?: [1]) ?: 1;

        $categorias = [];
        foreach ($this->categories->listForUser($usuario, EntryType::Expense) as $categoria) {
            $categorias[$categoria->id] = $categoria;
        }
        $linhasCategoria = [];
        foreach ($this->entries->totalsByCategory($lancamentos, EntryType::Expense) as $categoriaId => $total) {
            $categoria = $categorias[$categoriaId] ?? null;
            $linhasCategoria[] = [
                'nome' => null !== $categoria ? $categoria->name : '—',
                'total' => $total,
                'limite' => null,
                'percentual' => null,
                'estourou' => false,
            ];
        }
        usort($linhasCategoria, static fn ($a, $b) => $b['total'] <=> $a['total']);
        $donut = $this->montarDonut($linhasCategoria);

        $resumoAnoAnterior = $this->entries->summarize($this->entries->listForYear($usuario, $ano - 1));

        return $this->render('finance/indicadores.html.twig', [
            'periodo' => 'anual',
            'ano' => $ano,
            'mes' => $mes,
            'resumo' => $resumo,
            'meses' => $meses,
            'maiorValor' => $maiorValor,
            'donut' => $donut,
            'resumoAnoAnterior' => $resumoAnoAnterior,
        ]);
    }

    /**
     * Monta a sequência de cores do conic-gradient() do donut de categorias
     * e devolve as linhas já com 'cor' e 'fatiaPercentual' (% do total geral
     * de despesas -- diferente de 'percentual', que é % do limite da
     * própria categoria). Se não houver despesas, 'gradiente' vem null e o
     * template mostra a mensagem de "nenhuma despesa" no lugar do donut.
     *
     * @param array<int, array{nome: string, total: float, limite: ?float, percentual: ?float, estourou: bool}> $linhasCategoria
     *
     * @return array{linhas: array<int, array<string, mixed>>, gradiente: ?string}
     */
    private function montarDonut(array $linhasCategoria): array
    {
        $totalGeral = array_sum(array_column($linhasCategoria, 'total'));

        $linhas = [];
        $stops = [];
        $acumulado = 0.0;

        foreach ($linhasCategoria as $indice => $linha) {
            $cor = self::PALETA_CATEGORIAS[$indice % count(self::PALETA_CATEGORIAS)];
            $fatia = $totalGeral > 0 ? ($linha['total'] / $totalGeral) * 100 : 0.0;
            $inicio = $acumulado;
            $acumulado += $fatia;

            // Evita "buracos" no conic-gradient por arredondamento: a
            // última fatia sempre fecha em 100%.
            $fim = $indice === array_key_last($linhasCategoria) ? 100.0 : $acumulado;

            $stops[] = sprintf('%s %.3F%% %.3F%%', $cor, $inicio, $fim);

            $linha['cor'] = $cor;
            $linha['fatiaPercentual'] = $fatia;
            $linhas[] = $linha;
        }

        return [
            'linhas' => $linhas,
            'gradiente' => $totalGeral > 0 ? implode(', ', $stops) : null,
        ];
    }

    /**
     * Número curto pra caber em cima de uma barra estreita (12 colunas no
     * gráfico anual) -- ex: 1250.5 -> "1,3mil", 950 -> "950". Só usado pra
     * exibição; os valores completos continuam disponíveis em
     * mesItem.income/expense pra quem quiser o número exato.
     */
    private function formatoCompacto(float $valor): string
    {
        if (abs($valor) >= 1000) {
            return number_format($valor / 1000, 1, ',', '.').'mil';
        }

        return number_format($valor, 0, ',', '.');
    }

    private function usuarioAtual(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('Usuario nao autenticado.');
        }

        return $user;
    }

    private function nomeMesLongo(int $mes): string
    {
        static $nomes = [
            1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Marco', 4 => 'Abril',
            5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
            9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
        ];

        return $nomes[$mes] ?? (string) $mes;
    }

    private function nomeMesCurto(int $mes): string
    {
        static $nomes = [
            1 => 'Jan', 2 => 'Fev', 3 => 'Mar', 4 => 'Abr', 5 => 'Mai', 6 => 'Jun',
            7 => 'Jul', 8 => 'Ago', 9 => 'Set', 10 => 'Out', 11 => 'Nov', 12 => 'Dez',
        ];

        return $nomes[$mes] ?? (string) $mes;
    }
}
