<?php

namespace App\Finance\Model;

/**
 * Status de um lançamento -- ver "Status do lançamento" em
 * docs/finance/SCOPE.md. "Atrasada" não é um valor aqui: é calculado na
 * hora de exibir (referenceDate no passado + status ainda Planned), nunca
 * persistido (ver Entry::isOverdue()).
 */
enum EntryStatus: string
{
    case Planned = 'planned';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
}
