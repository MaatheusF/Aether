<?php

namespace App\Finance\Model;

/**
 * Categoria de lançamento (ex: Moradia, Mercado, Salário) -- sempre
 * pertence a um usuário e nunca é compartilhada entre usuários (ver
 * docs/finance/SCOPE.md § Categorias). `budgetLimit` é o teto mensal
 * opcional (§ Orçamento por categoria); fica direto na categoria porque é
 * um valor único, sem histórico.
 *
 * Objeto de dados simples, montado a partir de uma linha de
 * `finance.category` (ver CategoryRepository) -- este módulo usa SQL puro
 * de propósito, sem Doctrine ORM (ver docs/finance/SCOPE.md § Arquitetura).
 */
final class Category
{
    public function __construct(
        public readonly int $id,
        public readonly int $userId,
        public readonly string $name,
        public readonly EntryType $type,
        public readonly ?string $budgetLimit,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $updatedAt,
    ) {
    }

    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            userId: (int) $row['user_id'],
            name: $row['name'],
            type: EntryType::from($row['type']),
            budgetLimit: $row['budget_limit'],
            createdAt: new \DateTimeImmutable($row['created_at']),
            updatedAt: null !== $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }
}
