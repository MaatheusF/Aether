<?php

namespace App\Finance\Repository;

use App\Finance\Model\EntryType;
use App\Finance\Model\RecurringTemplate;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Acesso a `finance.recurring_template` em SQL puro (ver
 * docs/finance/SCOPE.md § Arquitetura).
 */
final class RecurringTemplateRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return RecurringTemplate[]
     */
    public function findActiveForUser(int $userId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM finance.recurring_template WHERE user_id = :userId AND active = TRUE ORDER BY description ASC',
            ['userId' => $userId],
        );

        return array_map(RecurringTemplate::fromRow(...), $rows);
    }

    public function findOneForUser(int $userId, int $id): ?RecurringTemplate
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM finance.recurring_template WHERE id = :id AND user_id = :userId',
            ['id' => $id, 'userId' => $userId],
        );

        return false !== $row ? RecurringTemplate::fromRow($row) : null;
    }

    /**
     * Único modelo por usuário marcado como salário mensal padrão (ver
     * docs/finance/SCOPE.md § Configuração: salário mensal padrão).
     */
    public function findSalaryDefaultForUser(int $userId): ?RecurringTemplate
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM finance.recurring_template WHERE user_id = :userId AND is_salary_default = TRUE',
            ['userId' => $userId],
        );

        return false !== $row ? RecurringTemplate::fromRow($row) : null;
    }

    public function insert(
        int $userId,
        int $categoryId,
        EntryType $type,
        string $description,
        string $defaultAmount,
        int $dayOfMonth,
        \DateTimeImmutable $startDate,
        bool $isSalaryDefault = false,
    ): int {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO finance.recurring_template
                    (user_id, category_id, type, description, default_amount, day_of_month, active, is_salary_default, start_date, created_at)
                VALUES
                    (:userId, :categoryId, :type, :description, :defaultAmount, :dayOfMonth, TRUE, :isSalaryDefault, :startDate, :createdAt)
                SQL,
            [
                'userId' => $userId,
                'categoryId' => $categoryId,
                'type' => $type->value,
                'description' => $description,
                'defaultAmount' => $defaultAmount,
                'dayOfMonth' => $dayOfMonth,
                'isSalaryDefault' => $isSalaryDefault,
                'startDate' => $startDate->format('Y-m-01'),
                'createdAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
            ['isSalaryDefault' => ParameterType::BOOLEAN],
        );

        return (int) $this->connection->lastInsertId('finance.recurring_template_id_seq');
    }

    /**
     * Encerra o modelo sem apagar nada -- só liga a mesma flag `active` que
     * o gerador já respeita, deixando intactos todos os lançamentos já
     * gerados (diferente de delete(), que remove o modelo por completo).
     */
    public function deactivate(int $id): void
    {
        $this->connection->executeStatement(
            'UPDATE finance.recurring_template SET active = FALSE, updated_at = :updatedAt WHERE id = :id',
            ['updatedAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => $id],
        );
    }

    public function update(
        int $id,
        int $categoryId,
        string $description,
        string $defaultAmount,
        int $dayOfMonth,
        bool $active,
    ): void {
        $this->connection->executeStatement(
            <<<'SQL'
                UPDATE finance.recurring_template
                SET category_id = :categoryId, description = :description, default_amount = :defaultAmount,
                    day_of_month = :dayOfMonth, active = :active, updated_at = :updatedAt
                WHERE id = :id
                SQL,
            [
                'categoryId' => $categoryId,
                'description' => $description,
                'defaultAmount' => $defaultAmount,
                'dayOfMonth' => $dayOfMonth,
                'active' => $active,
                'updatedAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'id' => $id,
            ],
            ['active' => ParameterType::BOOLEAN],
        );
    }

    public function clearSalaryDefaultForUser(int $userId): void
    {
        $this->connection->executeStatement(
            'UPDATE finance.recurring_template SET is_salary_default = FALSE WHERE user_id = :userId AND is_salary_default = TRUE',
            ['userId' => $userId],
        );
    }

    public function markAsSalaryDefault(int $id): void
    {
        $this->connection->executeStatement(
            'UPDATE finance.recurring_template SET is_salary_default = TRUE WHERE id = :id',
            ['id' => $id],
        );
    }

    public function delete(int $id): void
    {
        $this->connection->executeStatement('DELETE FROM finance.recurring_template WHERE id = :id', ['id' => $id]);
    }
}
