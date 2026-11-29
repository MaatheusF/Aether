<?php

namespace App\Controller;

use App\Entity\User;
use App\Finance\Model\EntryStatus;
use App\Finance\Model\EntryType;
use App\Finance\Service\EntryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Balancete: extrato de conferência do mês, com todas as entradas e
 * saídas lado a lado, subtotais e saldo final (ver docs/finance/SCOPE.md
 * § Balancete) -- tela separada da lista de lançamentos, pensada pra
 * conferência rápida. Lançamentos cancelados não entram.
 */
#[Route('/financas/balancete')]
final class FinanceBalanceteController extends AbstractController
{
    public function __construct(private readonly EntryService $entries)
    {
    }

    #[Route('', name: 'app_finance_balancete', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $usuario = $this->usuarioAtual();
        $hoje = new \DateTimeImmutable('today');
        $ano = (int) $request->query->get('ano', $hoje->format('Y'));
        $mes = (int) $request->query->get('mes', $hoje->format('n'));

        $lancamentos = $this->entries->listForMonth($usuario, $ano, $mes);
        $ativos = array_values(array_filter($lancamentos, static fn ($e) => EntryStatus::Cancelled !== $e->status));

        $entradas = array_values(array_filter($ativos, static fn ($e) => EntryType::Income === $e->type));
        $saidas = array_values(array_filter($ativos, static fn ($e) => EntryType::Expense === $e->type));

        $resumo = $this->entries->summarize($lancamentos);
        $referencia = new \DateTimeImmutable(sprintf('%04d-%02d-01', $ano, $mes));

        return $this->render('finance/balancete.html.twig', [
            'entradas' => $entradas,
            'saidas' => $saidas,
            'resumo' => $resumo,
            'ano' => $ano,
            'mes' => $mes,
            'nomeMes' => $this->nomeDoMes($mes),
            'referencia' => $referencia,
            'anterior' => $referencia->modify('-1 month'),
            'proximo' => $referencia->modify('+1 month'),
        ]);
    }

    private function usuarioAtual(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('Usuario nao autenticado.');
        }

        return $user;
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
