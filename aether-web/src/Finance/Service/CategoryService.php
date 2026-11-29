<?php

namespace App\Finance\Service;

use App\Entity\User;
use App\Finance\Model\Category;
use App\Finance\Model\EntryType;
use App\Finance\Repository\CategoryRepository;

/**
 * Regras de negócio de categorias (ver docs/finance/SCOPE.md §
 * Categorias) -- validação e orquestração em cima do CategoryRepository
 * (SQL puro, ver docs/finance/SCOPE.md § Arquitetura).
 */
final class CategoryService
{
    public function __construct(private readonly CategoryRepository $categories)
    {
    }

    /**
     * @return Category[]
     */
    public function listForUser(User $user, ?EntryType $type = null): array
    {
        return $this->categories->findAllForUser($user->getId(), $type);
    }

    public function findOrFail(User $user, int $id): Category
    {
        $category = $this->categories->findOneForUser($user->getId(), $id);

        if (null === $category) {
            throw new \RuntimeException('Categoria nao encontrada.');
        }

        return $category;
    }

    public function create(User $user, string $name, EntryType $type): Category
    {
        $name = trim($name);

        if ('' === $name) {
            throw new \InvalidArgumentException('Informe um nome para a categoria.');
        }

        if ($this->categories->nameExistsForUser($user->getId(), $name, $type)) {
            throw new \InvalidArgumentException('Ja existe uma categoria com esse nome para este tipo.');
        }

        return $this->findOrFail($user, $this->categories->insert($user->getId(), $name, $type));
    }

    public function rename(User $user, int $id, string $name): Category
    {
        $category = $this->findOrFail($user, $id);
        $name = trim($name);

        if ('' === $name) {
            throw new \InvalidArgumentException('Informe um nome para a categoria.');
        }

        if ($this->categories->nameExistsForUser($user->getId(), $name, $category->type, $id)) {
            throw new \InvalidArgumentException('Ja existe uma categoria com esse nome para este tipo.');
        }

        $this->categories->updateName($id, $name);

        return $this->findOrFail($user, $id);
    }

    public function setBudgetLimit(User $user, int $id, ?string $budgetLimit): Category
    {
        $this->findOrFail($user, $id);
        $this->categories->updateBudgetLimit($id, $budgetLimit);

        return $this->findOrFail($user, $id);
    }

    public function delete(User $user, int $id): void
    {
        $this->findOrFail($user, $id);
        $this->categories->delete($id);
    }
}
