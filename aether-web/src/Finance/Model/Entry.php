<?php

namespace App\Finance\Model;

/**
 * Um lançamento: renda ou despesa (ver docs/finance/SCOPE.md §
 * Lançamentos). `referenceDate` é a data de competência/vencimento --
 * usada tanto pro filtro por mês/ano quanto pra calcular "atrasada" na
 * exibição (ver isOverdue()).
 *
 * `recurringTemplateId` e `installmentGroupId` são mutuamente exclusivos:
 * um lançamento é gerado por recorrência OU é uma parcela de uma compra
 * parcelada OU nenhum dos dois (avulso) -- nunca os dois ao mesmo tempo.
 *
 * `amount` é um retrato gravado neste registro no momento em que foi
 * criado/editado -- nunca recalculado a partir de outra configuração (ver
 * docs/finance/SCOPE.md § Configuração: salário mensal padrão).
 *
 * Objeto de dados simples montado a partir de uma linha de `finance.entry`
 * via SQL puro (ver EntryRepository) -- este módulo não usa Doctrine ORM
 * de propósito (docs/finance/SCOPE.md § Arquitetura).
 */
final class Entry
{
    public function __construct(
        public readonly int $id,
        public readonly int $userId,
        public readonly int $categoryId,
        public readonly EntryType $type,
        public readonly string $description,
        public readonly string $amount,
        public readonly \DateTimeImmutable $referenceDate,
        public readonly EntryStatus $status,
        public readonly ?\DateTimeImmutable $paidAt,
        public readonly ?int $recurringTemplateId,
        public readonly ?int $installmentGroupId,
        public readonly ?int $installmentNumber,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt,
    ) {
    }

    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            userId: (int) $row['user_id'],
            categoryId: (int) $row['category_id'],
            type: EntryType::from($row['type']),
            description: $row['description'],
            amount: $row['amount'],
            referenceDate: new \DateTimeImmutable($row['reference_date']),
            status: EntryStatus::from($row['status']),
            paidAt: null !== $row['paid_at'] ? new \DateTimeImmutable($row['paid_at']) : null,
            recurringTemplateId: null !== $row['recurring_template_id'] ? (int) $row['recurring_template_id'] : null,
            installmentGroupId: null !== $row['installment_group_id'] ? (int) $row['installment_group_id'] : null,
            installmentNumber: null !== $row['installment_number'] ? (int) $row['installment_number'] : null,
            createdAt: new \DateTimeImmutable($row['created_at']),
            updatedAt: null !== $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }

    /**
     * "Atrasada" nunca é persistida -- é sempre derivada na hora: ainda
     * Planned e a data de referência já passou (ver docs/finance/SCOPE.md
     * § Status do lançamento).
     */
    public function isOverdue(): bool
    {
        return EntryStatus::Planned === $this->status
            && $this->referenceDate < new \DateTimeImmutable('today');
    }
}
