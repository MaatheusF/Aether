<?php

namespace App\Finance\Repository;

use App\Finance\Model\Entry;
use App\Finance\Model\EntryType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Acesso a `finance.entry` em SQL puro (ver docs/finance/SCOPE.md §
 * Arquitetura).
 */
final class EntryRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Lançamentos de um usuário num mês/ano -- base da tela de
     * lançamentos, do balancete e dos indicadores mensais (ver
     * docs/finance/SCOPE.md § Consulta histórica).
     *
     * @return Entry[]
     */
    public function findForUserInMonth(int $userId, int $year, int $month): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT * FROM finance.entry
                WHERE user_id = :userId
                  AND reference_date >= :start::date
                  AND reference_date < (:start::date + INTERVAL '1 month')
                ORDER BY reference_date ASC
                SQL,
            ['userId' => $userId, 'start' => sprintf('%04d-%02d-01', $year, $month)],
        );

        return array_map(Entry::fromRow(...), $rows);
    }

    /**
     * Lançamentos de um usuário num ano -- base dos indicadores anuais
     * (ver docs/finance/SCOPE.md § Indicadores e gráficos).
     *
     * @return Entry[]
     */
    public function findForUserInYear(int $userId, int $year): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT * FROM finance.entry
                WHERE user_id = :userId
                  AND reference_date >= :start::date
                  AND reference_date < (:start::date + INTERVAL '1 year')
                ORDER BY reference_date ASC
                SQL,
            ['userId' => $userId, 'start' => sprintf('%04d-01-01', $year)],
        );

        return array_map(Entry::fromRow(...), $rows);
    }

    /**
     * Todos os lançamentos já gerados por um modelo de recorrência --
     * base da "evolução de um item específico ao longo do tempo" (ver
     * docs/finance/SCOPE.md § Consulta histórica).
     *
     * @return Entry[]
     */
    public function findByRecurringTemplate(int $recurringTemplateId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM finance.entry WHERE recurring_template_id = :templateId ORDER BY reference_date ASC',
            ['templateId' => $recurringTemplateId],
        );

        return array_map(Entry::fromRow(...), $rows);
    }

    /**
     * @return Entry[]
     */
    public function findByInstallmentGroup(int $installmentGroupId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM finance.entry WHERE installment_group_id = :groupId ORDER BY installment_number ASC',
            ['groupId' => $installmentGroupId],
        );

        return array_map(Entry::fromRow(...), $rows);
    }

    public function findOneForUser(int $userId, int $id): ?Entry
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM finance.entry WHERE id = :id AND user_id = :userId',
            ['id' => $id, 'userId' => $userId],
        );

        return false !== $row ? Entry::fromRow($row) : null;
    }

    /**
     * Já existe um lançamento gerado por este modelo neste mês/ano? Usado
     * pelo gerador pra nunca duplicar (ver docs/finance/SCOPE.md §
     * Recorrência).
     */
    public function existsForTemplateInMonth(int $recurringTemplateId, int $year, int $month): bool
    {
        $count = $this->connection->fetchOne(
            <<<'SQL'
                SELECT COUNT(*) FROM finance.entry
                WHERE recurring_template_id = :templateId
                  AND reference_date >= :start::date
                  AND reference_date < (:start::date + INTERVAL '1 month')
                SQL,
            ['templateId' => $recurringTemplateId, 'start' => sprintf('%04d-%02d-01', $year, $month)],
        );

        return (int) $count > 0;
    }

    public function insert(
        int $userId,
        int $categoryId,
        EntryType $type,
        string $description,
        string $amount,
        \DateTimeImmutable $referenceDate,
        ?int $recurringTemplateId = null,
        ?int $installmentGroupId = null,
        ?int $installmentNumber = null,
    ): int {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO finance.entry
                    (user_id, category_id, type, description, amount, reference_date, status,
                     recurring_template_id, installment_group_id, installment_number, created_at)
                VALUES
                    (:userId, :categoryId, :type, :description, :amount, :referenceDate, 'planned',
                     :recurringTemplateId, :installmentGroupId, :installmentNumber, :createdAt)
                SQL,
            [
                'userId' => $userId,
                'categoryId' => $categoryId,
                'type' => $type->value,
                'description' => $description,
                'amount' => $amount,
                'referenceDate' => $referenceDate->format('Y-m-d'),
                'recurringTemplateId' => $recurringTemplateId,
                'installmentGroupId' => $installmentGroupId,
                'installmentNumber' => $installmentNumber,
                'createdAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
            [
                'recurringTemplateId' => ParameterType::INTEGER,
                'installmentGroupId' => ParameterType::INTEGER,
                'installmentNumber' => ParameterType::INTEGER,
            ],
        );

        return (int) $this->connection->lastInsertId('finance.entry_id_seq');
    }

    public function update(
        int $id,
        int $categoryId,
        string $description,
        string $amount,
        \DateTimeImmutable $referenceDate,
    ): void {
        $this->connection->executeStatement(
            <<<'SQL'
                UPDATE finance.entry
                SET category_id = :categoryId, description = :description, amount = :amount,
                    reference_date = :referenceDate, updated_at = :updatedAt
                WHERE id = :id
                SQL,
            [
                'categoryId' => $categoryId,
                'description' => $description,
                'amount' => $amount,
                'referenceDate' => $referenceDate->format('Y-m-d'),
                'updatedAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'id' => $id,
            ],
        );
    }

    public function markAsPaid(int $id): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->connection->executeStatement(
            "UPDATE finance.entry SET status = 'paid', paid_at = :paidAt, updated_at = :updatedAt WHERE id = :id",
            ['paidAt' => $now, 'updatedAt' => $now, 'id' => $id],
        );
    }

    public function markAsCancelled(int $id): void
    {
        $this->connection->executeStatement(
            "UPDATE finance.entry SET status = 'cancelled', updated_at = :updatedAt WHERE id = :id",
            ['updatedAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => $id],
        );
    }

    public function markAsPlanned(int $id): void
    {
        $this->connection->executeStatement(
            "UPDATE finance.entry SET status = 'planned', paid_at = NULL, updated_at = :updatedAt WHERE id = :id",
            ['updatedAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => $id],
        );
    }

    public function delete(int $id): void
    {
        $this->connection->executeStatement('DELETE FROM finance.entry WHERE id = :id', ['id' => $id]);
    }
}
