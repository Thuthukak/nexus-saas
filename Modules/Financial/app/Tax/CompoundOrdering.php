<?php

declare(strict_types=1);

namespace Modules\Financial\Tax;

/**
 * Pure rule: simple rates apply to the net amount first; compound rates then apply on top of the
 * net plus the taxes before them. So simple rates sort first, compound rates last, each group in
 * creation order (a stable, predictable sequence).
 */
final class CompoundOrdering
{
    /**
     * @param  list<array{id:string,is_compound:bool,created:int}>  $rates
     * @return list<string> ids in application order
     */
    public static function order(array $rates): array
    {
        usort($rates, fn ($a, $b) => [(int) $a['is_compound'], $a['created'], $a['id']] <=> [(int) $b['is_compound'], $b['created'], $b['id']]);

        return array_map(fn ($r) => $r['id'], $rates);
    }
}
