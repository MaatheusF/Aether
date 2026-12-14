<?php

namespace App\Finance\Model;

/**
 * Modelo de recorrência (docs/finance/SCOPE.md § Recorrência): gera um
 * Entry novo automaticamente em cada mês. `defaultAmount` é só o valor
 * usado ao gerar -- cada Entry gerado grava seu próprio valor e pode ser
 * editado sem afetar este modelo nem os demais meses (ver regra de
 * histórico em docs/finance/SCOPE.md § Configuração: salário mensal
 * padrão).
 *
 * `isSalaryDefault` marca o único template por usuário que representa o
 * "salário mensal padrão" -- continua sendo um modelo de recorrência
 * normal pro gerador, só ganha identificação própria pra tela de
 * configuração (ver RecurringTemplateRepository::findSalaryDefaultForUser()).
 */
final class RecurringTemplate
{
    public function __construct(
        public readonly int $id,
        public readonly int $userId,
        public readonly int $categoryId,
        public readonly EntryType $type,
        public readonly string $description,
        public readonly string $defaultAmount,
        public readonly int $dayOfMonth,
        public readonly bool $active,
        public readonly bool $isSalaryDefault,
        public readonly \DateTimeImmutable $startDate,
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
            defaultAmount: $row['default_amount'],
            dayOfMonth: (int) $row['day_of_month'],
            active: (bool) $row['active'],
            isSalaryDefault: (bool) $row['is_salary_default'],
            startDate: new \DateTimeImmutable($row['start_date']),
            createdAt: new \DateTimeImmutable($row['created_at']),
            updatedAt: null !== $row['updated_at'] ? new \DateTimeImmutable($row['updated_at']) : null,
        );
    }

    /**
     * Esse modelo deveria ter gerado um lançamento no mês/ano pedido? Falso
     * para qualquer mês anterior a `startDate` -- é o que impede o gerador
     * de preencher retroativamente meses que o usuário só está navegando
     * (ver RecurringTemplateService::generateMissingForMonth()).
     */
    public function cobreOMes(int $year, int $month): bool
    {
        $inicioAno = (int) $this->startDate->format('Y');
        $inicioMes = (int) $this->startDate->format('n');

        return $year > $inicioAno || ($year === $inicioAno && $month >= $inicioMes);
    }
}
