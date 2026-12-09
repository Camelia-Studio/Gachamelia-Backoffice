<?php

declare(strict_types=1);

namespace App\Enum;

enum ProgressionEventType: string
{
    case Rank = 'rank';
    case Quarter = 'quarter';
    case Constellation = 'constellation';
    /** Montée directe au palier du rang staff (valeurs = rang 0 à 5) : pas un passage mérité. */
    case StaffShortcut = 'staff_shortcut';
}
