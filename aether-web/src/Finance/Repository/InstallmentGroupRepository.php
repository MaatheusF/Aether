<?php

namespace App\Finance\Repository;

use App\Finance\Model\InstallmentGroup;
use Doctrine\DBAL\Connection;

/**
 * Acesso a `finance.installment_group` em SQL puro (ver
 * docs/finance/SCOPE.md § Arquitetura).
 */
final class InstallmentGroupRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function findOneForUser(int $userId, int $id): ?InstallmentGroup
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM finance.installment_group WHERE id = :id AND user_id = :userId',
            ['id' => $id, 'userId' => $userId],
        );

        return false !== $row ? InstallmentGroup::fromRow($row) : null;
    }

    public function insert(int $userId, string $description, int $totalInstallments): int
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO finance.installment_group (user_id, description, total_installments, created_at)
                VALUES (:userId, :description, :totalInstallments, :createdAt)
                SQL,
            [
                'userId' => $userId,
                'description' => $description,
                'totalInstallments' => $totalInstallments,
                'createdAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
        );

        return (int) $this->connection->lastInsertId('finance.installment_group_id_seq');
    }

    public function delete(int $id): void
    {
        $this->connection->executeStatement('DELETE FROM finance.installment_group WHERE id = :id', ['id' => $id]);
    }
}
