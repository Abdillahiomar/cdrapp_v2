<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Règle de revenu commune au Transaction Summary (dashboard:agreger) et au
 * tableau de bord revenue (et son email).
 *
 * Par défaut, revenu = frais − commission (la commission est versée à l'agent).
 * Pour les reasons ci-dessous (Third Top Up), frais et commission reviennent tous
 * deux à D-Money : revenu = frais + commission.
 * « Org Buy Airtime for Others with Commission » garde la règle par défaut.
 */
class RevenueRules
{
    public const FEE_PLUS_COMMISSION_REASONS = [
        'Customer Buy Airtime for Others via Main Acc',
        'Customer Buy Airtime for Others via Sub Acc',
        'Customer Buy Airtime for Others via Student Sub Acc',
        'Org Buy Airtime for Others without Commission',
    ];

    private static ?array $indexes = null;

    /** reason_index des reasons « frais + commission », retrouvés par leur nom */
    public static function feePlusCommissionIndexes(): array
    {
        return self::$indexes ??= DB::table('reason_types')
            ->whereIn('reason_name', self::FEE_PLUS_COMMISSION_REASONS)
            ->pluck('reason_index')
            ->map(fn ($v) => (int) $v)
            ->unique()->values()->all();
    }

    /**
     * Expression SQL du revenu d'une ligne.
     *
     * @param string $reason     colonne reason_index
     * @param string $fee        colonne des frais
     * @param string $commission colonne de la commission
     */
    public static function sql(string $reason, string $fee, string $commission): string
    {
        $in = implode(',', self::feePlusCommissionIndexes() ?: [0]);

        return "CASE WHEN {$reason} IN ({$in}) THEN {$fee} + {$commission} ELSE {$fee} - {$commission} END";
    }
}
