<?php

namespace App\Finance\Model;

/**
 * Agrupa as N parcelas de uma compra parcelada (docs/finance/SCOPE.md §
 * Compra parcelada) -- cada Entry de uma parcela referencia este grupo
 * mais seu próprio installmentNumber (1..totalInstallments).
 */
final class InstallmentGroup
{
    public function __construct(
        public readonly int $id,
        public readonly int $userId,
        public readonly string $description,
        public readonly int $totalInstallments,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            userId: (int) $row['user_id'],
            description: $row['description'],
            totalInstallments: (int) $row['total_installments'],
            createdAt: new \DateTimeImmutable($row['created_at']),
        );
    }
}
