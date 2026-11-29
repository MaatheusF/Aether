<?php

namespace App\Finance\Service;

use App\Entity\User;
use App\Finance\Model\Entry;
use App\Finance\Model\EntryStatus;
use App\Finance\Model\EntryType;
use App\Finance\Repository\CategoryRepository;
use App\Finance\Repository\EntryRepository;

/**
 * Regras de negócio de lançamentos (ver docs/finance/SCOPE.md §
 * Lançamentos) -- validação e orquestração em cima do EntryRepository
 * (SQL puro, ver docs/finance/SCOPE.md § Arquitetura).
 */
final class EntryService
{
    public function __construct(
        private readonly EntryRepository $entries,
        private readonly CategoryRepository $categories,
    ) {
    }

    /**
     * @return Entry[]
     */
    public function listForMonth(User $user, int $year, int $month): array
    {
        return $this->entries->findForUserInMonth($user->getId(), $year, $month);
    }

    /**
     * @return Entry[]
     */
    public function listForYear(User $user, int $year): array
    {
        return $this->entries->findForUserInYear($user->getId(), $year);
    }

    public function findOrFail(User $user, int $id): Entry
    {
        $entry = $this->entries->findOneForUser($user->getId(), $id);

        if (null === $entry) {
            throw new \RuntimeException('Lancamento nao encontrado.');
        }

        return $entry;
    }

    public function create(User $user, int $categoryId, string $description, string $amount, \DateTimeImmutable $referenceDate): Entry
    {
        $category = $this->requireCategory($user, $categoryId);
        $this->validate($description, $amount);

        $id = $this->entries->insert(
            $user->getId(),
            $category->id,
            $category->type,
            trim($description),
            $amount,
            $referenceDate,
        );

        return $this->findOrFail($user, $id);
    }

    public function update(User $user, int $id, int $categoryId, string $description, string $amount, \DateTimeImmutable $referenceDate): Entry
    {
        $this->findOrFail($user, $id);
        $this->requireCategory($user, $categoryId);
        $this->validate($description, $amount);

        $this->entries->update($id, $categoryId, trim($description), $amount, $referenceDate);

        return $this->findOrFail($user, $id);
    }

    public function markAsPaid(User $user, int $id): void
    {
        $this->findOrFail($user, $id);
        $this->entries->markAsPaid($id);
    }

    public function markAsCancelled(User $user, int $id): void
    {
        $this->findOrFail($user, $id);
        $this->entries->markAsCancelled($id);
    }

    public function markAsPlanned(User $user, int $id): void
    {
        $this->findOrFail($user, $id);
        $this->entries->markAsPlanned($id);
    }

    public function delete(User $user, int $id): void
    {
        $this->findOrFail($user, $id);
        $this->entries->delete($id);
    }

    /**
     * Soma receitas/despesas/saldo de um conjunto de lançamentos (ex: de
     * um mês) -- lançamentos cancelados não entram na conta (ver
     * docs/finance/SCOPE.md § Projeção de saldo do mês).
     *
     * @param Entry[] $entries
     *
     * @return array{income: float, expense: float, balance: float}
     */
    public function summarize(array $entries): array
    {
        $income = 0.0;
        $expense = 0.0;

        foreach ($entries as $entry) {
            if (EntryStatus::Cancelled === $entry->status) {
                continue;
            }

            if (EntryType::Income === $entry->type) {
                $income += (float) $entry->amount;
            } else {
                $expense += (float) $entry->amount;
            }
        }

        return ['income' => $income, 'expense' => $expense, 'balance' => $income - $expense];
    }

    /**
     * Igual a summarize(), mas só conta o que já foi efetivamente pago/
     * recebido (status Paid) -- "saldo já realizado" vs. summarize(), que
     * é o "saldo projetado" incluindo planejados (ver docs/finance/
     * SCOPE.md § Projeção de saldo do mês).
     *
     * @param Entry[] $entries
     *
     * @return array{income: float, expense: float, balance: float}
     */
    public function summarizeRealizado(array $entries): array
    {
        $income = 0.0;
        $expense = 0.0;

        foreach ($entries as $entry) {
            if (EntryStatus::Paid !== $entry->status) {
                continue;
            }

            if (EntryType::Income === $entry->type) {
                $income += (float) $entry->amount;
            } else {
                $expense += (float) $entry->amount;
            }
        }

        return ['income' => $income, 'expense' => $expense, 'balance' => $income - $expense];
    }

    /**
     * Soma de lançamentos de um tipo, agrupada por categoria -- base do
     * "despesas por categoria" dos indicadores (ver docs/finance/SCOPE.md
     * § Indicadores e gráficos). Cancelados não entram.
     *
     * @param Entry[] $entries
     *
     * @return array<int, float> total por category_id
     */
    public function totalsByCategory(array $entries, EntryType $type = EntryType::Expense): array
    {
        $totals = [];

        foreach ($entries as $entry) {
            if ($type !== $entry->type || EntryStatus::Cancelled === $entry->status) {
                continue;
            }

            $totals[$entry->categoryId] = ($totals[$entry->categoryId] ?? 0.0) + (float) $entry->amount;
        }

        return $totals;
    }

    /**
     * Quantidade e valor total por status -- "planejada vs paga vs
     * atrasada" dos indicadores mensais (ver docs/finance/SCOPE.md §
     * Indicadores e gráficos). Atrasada é um recorte de Planned
     * (isOverdue()), não um status à parte (ver EntryStatus).
     *
     * @param Entry[] $entries
     *
     * @return array{counts: array<string, int>, totals: array<string, float>}
     */
    public function countsByStatus(array $entries): array
    {
        $counts = ['planned' => 0, 'paid' => 0, 'overdue' => 0, 'cancelled' => 0];
        $totals = ['planned' => 0.0, 'paid' => 0.0, 'overdue' => 0.0, 'cancelled' => 0.0];

        foreach ($entries as $entry) {
            if ($entry->isOverdue()) {
                ++$counts['overdue'];
                $totals['overdue'] += (float) $entry->amount;

                continue;
            }

            $chave = $entry->status->value;
            ++$counts[$chave];
            $totals[$chave] += (float) $entry->amount;
        }

        return ['counts' => $counts, 'totals' => $totals];
    }

    private function requireCategory(User $user, int $categoryId): \App\Finance\Model\Category
    {
        $category = $this->categories->findOneForUser($user->getId(), $categoryId);

        if (null === $category) {
            throw new \InvalidArgumentException('Categoria invalida.');
        }

        return $category;
    }

    private function validate(string $description, string $amount): void
    {
        if ('' === trim($description)) {
            throw new \InvalidArgumentException('Informe uma descricao.');
        }

        if (!is_numeric($amount) || (float) $amount <= 0) {
            throw new \InvalidArgumentException('Informe um valor valido, maior que zero.');
        }
    }
}
