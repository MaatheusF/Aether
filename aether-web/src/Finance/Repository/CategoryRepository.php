<?php

namespace App\Finance\Repository;

use App\Finance\Model\Category;
use App\Finance\Model\EntryType;
use Doctrine\DBAL\Connection;

/**
 * Acesso a `finance.category` em SQL puro -- este módulo não usa Doctrine
 * ORM de propósito, só a Connection do DBAL pra rodar SQL direto (ver
 * docs/finance/SCOPE.md § Arquitetura).
 */
final class CategoryRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return Category[]
     */
    public function findAllForUser(int $userId, ?EntryType $type = null): array
    {
        $sql = 'SELECT * FROM finance.category WHERE user_id = :userId';
        $params = ['userId' => $userId];

        if (null !== $type) {
            $sql .= ' AND type = :type';
            $params['type'] = $type->value;
        }

        $sql .= ' ORDER BY name ASC';

        $rows = $this->connection->fetchAllAssociative($sql, $params);

        return array_map(Category::fromRow(...), $rows);
    }

    public function findOneForUser(int $userId, int $id): ?Category
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM finance.category WHERE id = :id AND user_id = :userId',
            ['id' => $id, 'userId' => $userId],
        );

        return false !== $row ? Category::fromRow($row) : null;
    }

    public function nameExistsForUser(int $userId, string $name, EntryType $type, ?int $excludeId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM finance.category WHERE user_id = :userId AND name = :name AND type = :type';
        $params = ['userId' => $userId, 'name' => $name, 'type' => $type->value];

        if (null !== $excludeId) {
            $sql .= ' AND id != :excludeId';
            $params['excludeId'] = $excludeId;
        }

        return (int) $this->connection->fetchOne($sql, $params) > 0;
    }

    public function insert(int $userId, string $name, EntryType $type): int
    {
        $this->connection->executeStatement(
            'INSERT INTO finance.category (user_id, name, type, created_at) VALUES (:userId, :name, :type, :createdAt)',
            [
                'userId' => $userId,
                'name' => $name,
                'type' => $type->value,
                'createdAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
        );

        return (int) $this->connection->lastInsertId('finance.category_id_seq');
    }

    public function updateName(int $id, string $name): void
    {
        $this->connection->executeStatement(
            'UPDATE finance.category SET name = :name, updated_at = :updatedAt WHERE id = :id',
            ['name' => $name, 'updatedAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => $id],
        );
    }

    public function updateBudgetLimit(int $id, ?string $budgetLimit): void
    {
        $this->connection->executeStatement(
            'UPDATE finance.category SET budget_limit = :budgetLimit, updated_at = :updatedAt WHERE id = :id',
            [
                'budgetLimit' => $budgetLimit,
                'updatedAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'id' => $id,
            ],
        );
    }

    public function delete(int $id): void
    {
        $this->connection->executeStatement('DELETE FROM finance.category WHERE id = :id', ['id' => $id]);
    }
}
