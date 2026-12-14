<?php

namespace App\Finance\Service;

use App\Entity\User;
use App\Finance\Model\Category;
use App\Finance\Model\EntryType;
use App\Finance\Model\RecurringTemplate;
use App\Finance\Repository\CategoryRepository;
use App\Finance\Repository\EntryRepository;
use App\Finance\Repository\RecurringTemplateRepository;

/**
 * Regras de negócio de recorrência (ver docs/finance/SCOPE.md §
 * Recorrência), incluindo o caso particular do "salário mensal padrão"
 * (§ Configuração: salário mensal padrão) -- validação e orquestração em
 * cima do RecurringTemplateRepository (SQL puro, ver § Arquitetura).
 */
final class RecurringTemplateService
{
    public function __construct(
        private readonly RecurringTemplateRepository $templates,
        private readonly CategoryRepository $categories,
        private readonly EntryRepository $entries,
    ) {
    }

    /**
     * @return RecurringTemplate[]
     */
    public function listActiveForUser(User $user): array
    {
        return $this->templates->findActiveForUser($user->getId());
    }

    public function findOrFail(User $user, int $id): RecurringTemplate
    {
        $template = $this->templates->findOneForUser($user->getId(), $id);

        if (null === $template) {
            throw new \RuntimeException('Modelo de recorrencia nao encontrado.');
        }

        return $template;
    }

    public function salaryDefaultForUser(User $user): ?RecurringTemplate
    {
        return $this->templates->findSalaryDefaultForUser($user->getId());
    }

    public function create(
        User $user,
        int $categoryId,
        string $description,
        string $defaultAmount,
        int $dayOfMonth,
        ?\DateTimeImmutable $startDate = null,
    ): RecurringTemplate {
        $category = $this->requireCategory($user, $categoryId);
        $this->validate($description, $defaultAmount, $dayOfMonth);

        $id = $this->templates->insert(
            $user->getId(),
            $category->id,
            $category->type,
            trim($description),
            $defaultAmount,
            $dayOfMonth,
            $startDate ?? new \DateTimeImmutable('first day of this month'),
        );

        return $this->findOrFail($user, $id);
    }

    /**
     * Encerra um modelo sem apagar ele nem os lançamentos que já gerou --
     * só para de gerar novos a partir de agora (ver
     * RecurringTemplateRepository::deactivate()). Diferente de delete(),
     * que remove o modelo e o faz sumir do histórico de "lançamentos deste
     * modelo" (apesar dos próprios lançamentos continuarem existindo, ver
     * ON DELETE SET NULL em finance.entry.recurring_template_id).
     */
    public function finalize(User $user, int $id): void
    {
        $this->findOrFail($user, $id);
        $this->templates->deactivate($id);
    }

    public function update(
        User $user,
        int $id,
        int $categoryId,
        string $description,
        string $defaultAmount,
        int $dayOfMonth,
        bool $active,
    ): RecurringTemplate {
        $this->findOrFail($user, $id);
        $this->requireCategory($user, $categoryId);
        $this->validate($description, $defaultAmount, $dayOfMonth);

        $this->templates->update($id, $categoryId, trim($description), $defaultAmount, $dayOfMonth, $active);

        return $this->findOrFail($user, $id);
    }

    public function delete(User $user, int $id): void
    {
        $this->findOrFail($user, $id);
        $this->templates->delete($id);
    }

    /**
     * Cria ou atualiza o único modelo de "salário mensal padrão" do
     * usuário (ver docs/finance/SCOPE.md § Configuração: salário mensal
     * padrão). Nunca mexe em lançamentos já gerados -- só afeta a partir
     * de agora (regra de histórico: cada Entry gerado grava seu próprio
     * valor, nunca recalculado daqui).
     */
    public function saveSalaryDefault(User $user, int $categoryId, string $defaultAmount, int $dayOfMonth): RecurringTemplate
    {
        $category = $this->requireCategory($user, $categoryId);

        if (EntryType::Income !== $category->type) {
            throw new \InvalidArgumentException('O salario padrao precisa de uma categoria de renda.');
        }

        $this->validate('Salario', $defaultAmount, $dayOfMonth);

        $existing = $this->salaryDefaultForUser($user);

        if (null === $existing) {
            $id = $this->templates->insert(
                $user->getId(),
                $category->id,
                EntryType::Income,
                'Salario',
                $defaultAmount,
                $dayOfMonth,
                new \DateTimeImmutable('first day of this month'),
                isSalaryDefault: true,
            );

            return $this->findOrFail($user, $id);
        }

        $this->templates->update($existing->id, $category->id, $existing->description, $defaultAmount, $dayOfMonth, true);

        return $this->findOrFail($user, $existing->id);
    }

    /**
     * Gera os lançamentos do mês/ano pedido para todo modelo ativo do
     * usuário que ainda não tem lançamento gerado naquele mês --
     * idempotente, seguro de chamar em toda visita à tela de lançamentos
     * (ver docs/finance/SCOPE.md § Recorrência).
     */
    public function generateMissingForMonth(User $user, int $year, int $month): void
    {
        foreach ($this->listActiveForUser($user) as $template) {
            // Nunca gera retroativo a partir de um mês anterior ao início
            // do modelo -- sem isso, só visitar um mês antigo (ou futuro
            // distante) já bastava pra criar lançamento ali, mesmo que o
            // modelo nem existisse ainda naquela época.
            if (!$template->cobreOMes($year, $month)) {
                continue;
            }

            if ($this->entries->existsForTemplateInMonth($template->id, $year, $month)) {
                continue;
            }

            $ultimoDiaDoMes = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
            $dia = min($template->dayOfMonth, $ultimoDiaDoMes);
            $referenceDate = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $dia));

            $this->entries->insert(
                $user->getId(),
                $template->categoryId,
                $template->type,
                $template->description,
                $template->defaultAmount,
                $referenceDate,
                recurringTemplateId: $template->id,
            );
        }
    }

    private function requireCategory(User $user, int $categoryId): Category
    {
        $category = $this->categories->findOneForUser($user->getId(), $categoryId);

        if (null === $category) {
            throw new \InvalidArgumentException('Categoria invalida.');
        }

        return $category;
    }

    private function validate(string $description, string $defaultAmount, int $dayOfMonth): void
    {
        if ('' === trim($description)) {
            throw new \InvalidArgumentException('Informe uma descricao.');
        }

        if (!is_numeric($defaultAmount) || (float) $defaultAmount <= 0) {
            throw new \InvalidArgumentException('Informe um valor valido, maior que zero.');
        }

        if ($dayOfMonth < 1 || $dayOfMonth > 31) {
            throw new \InvalidArgumentException('Dia do mes precisa estar entre 1 e 31.');
        }
    }
}
