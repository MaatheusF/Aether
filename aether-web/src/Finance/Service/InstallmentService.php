<?php

namespace App\Finance\Service;

use App\Entity\User;
use App\Finance\Model\Entry;
use App\Finance\Model\InstallmentGroup;
use App\Finance\Repository\CategoryRepository;
use App\Finance\Repository\EntryRepository;
use App\Finance\Repository\InstallmentGroupRepository;

/**
 * Regras de negócio de compra parcelada (ver docs/finance/SCOPE.md §
 * Compra parcelada): cria o grupo e todas as N parcelas de uma vez, cada
 * uma como um Entry vinculado ao grupo -- diferente de uma recorrência, o
 * número de parcelas é fixo e decidido na criação, nunca "em aberto".
 */
final class InstallmentService
{
    public function __construct(
        private readonly InstallmentGroupRepository $groups,
        private readonly EntryRepository $entries,
        private readonly CategoryRepository $categories,
    ) {
    }

    public function findGroupOrFail(User $user, int $id): InstallmentGroup
    {
        $group = $this->groups->findOneForUser($user->getId(), $id);

        if (null === $group) {
            throw new \RuntimeException('Parcelamento nao encontrado.');
        }

        return $group;
    }

    /**
     * @return Entry[]
     */
    public function listEntries(InstallmentGroup $group): array
    {
        return $this->entries->findByInstallmentGroup($group->id);
    }

    /**
     * Cria o grupo e as N parcelas, uma por mês a partir de
     * $firstReferenceDate. O valor total é dividido igualmente entre as
     * parcelas; a última absorve o resto do arredondamento, pra soma
     * bater certinho com o valor total informado.
     */
    public function create(
        User $user,
        int $categoryId,
        string $description,
        string $totalAmount,
        int $totalInstallments,
        \DateTimeImmutable $firstReferenceDate,
    ): InstallmentGroup {
        $category = $this->categories->findOneForUser($user->getId(), $categoryId);

        if (null === $category) {
            throw new \InvalidArgumentException('Categoria invalida.');
        }

        $description = trim($description);

        if ('' === $description) {
            throw new \InvalidArgumentException('Informe uma descricao.');
        }

        if (!is_numeric($totalAmount) || (float) $totalAmount <= 0) {
            throw new \InvalidArgumentException('Informe um valor total valido, maior que zero.');
        }

        if ($totalInstallments < 2 || $totalInstallments > 60) {
            throw new \InvalidArgumentException('Numero de parcelas precisa estar entre 2 e 60.');
        }

        $group = $this->findGroupOrFail($user, $this->groups->insert($user->getId(), $description, $totalInstallments));

        foreach ($this->dividirEmParcelas($totalAmount, $totalInstallments) as $numero => $valorParcela) {
            $this->entries->insert(
                $user->getId(),
                $category->id,
                $category->type,
                sprintf('%s (%d/%d)', $description, $numero + 1, $totalInstallments),
                $valorParcela,
                $firstReferenceDate->modify(sprintf('+%d months', $numero)),
                installmentGroupId: $group->id,
                installmentNumber: $numero + 1,
            );
        }

        return $group;
    }

    public function delete(User $user, int $id): void
    {
        $this->findGroupOrFail($user, $id);
        $this->groups->delete($id); // ON DELETE CASCADE remove as parcelas junto
    }

    /**
     * @return string[] valor de cada parcela, com 2 casas decimais
     */
    private function dividirEmParcelas(string $totalAmount, int $totalInstallments): array
    {
        $totalCentavos = (int) round(((float) $totalAmount) * 100);
        $base = intdiv($totalCentavos, $totalInstallments);
        $resto = $totalCentavos - ($base * $totalInstallments);

        $parcelas = array_fill(0, $totalInstallments, $base);
        $parcelas[$totalInstallments - 1] += $resto;

        return array_map(static fn (int $centavos) => number_format($centavos / 100, 2, '.', ''), $parcelas);
    }
}
