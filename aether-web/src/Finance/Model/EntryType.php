<?php

namespace App\Finance\Model;

/**
 * Tipo de um lançamento (ou de uma categoria/modelo de recorrência): se é
 * dinheiro entrando (renda) ou saindo (despesa). Ver docs/finance/SCOPE.md.
 */
enum EntryType: string
{
    case Income = 'income';
    case Expense = 'expense';
}
