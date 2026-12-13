<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Builder;
use Ramon\PointSystem\Model\GroupOffer;

/**
 * Tira de `allowed_group_ids` o próprio grupo que cada oferta concede.
 *
 * Restringir uma oferta ao grupo que ela dá esconde a oferta da loja para
 * todo mundo que ainda poderia querê-la: só quem já é do grupo a enxergaria.
 * O seletor do admin listava o grupo da oferta, então essa trava aparecia por
 * engano e a aba de grupos sumia da loja (issue #74). Daqui em diante
 * GroupOfferResource::fill() descarta essa entrada ao salvar; esta migration
 * corrige as linhas que já estão gravadas.
 *
 * Idempotente. O `down` não restaura nada: a entrada removida nunca liberava
 * a oferta para ninguém.
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasTable('point_system_group_offers')
            || ! $schema->hasColumn('point_system_group_offers', 'allowed_group_ids')) {
            return;
        }

        $db = $schema->getConnection();
        $rows = $db->table('point_system_group_offers')
            ->whereNotNull('allowed_group_ids')
            ->get(['id', 'group_id', 'allowed_group_ids']);

        foreach ($rows as $row) {
            $raw = $row->allowed_group_ids;
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $cleaned = GroupOffer::withoutOwnGroup($raw, (int) $row->group_id);

            $current = is_array($decoded) ? $decoded : null;
            if ($current !== null && $cleaned !== null
                && array_map('intval', $current) === $cleaned) {
                continue;
            }
            if ($current === null && $cleaned === null && $raw === null) {
                continue;
            }

            $db->table('point_system_group_offers')
                ->where('id', $row->id)
                ->update(['allowed_group_ids' => $cleaned === null ? null : json_encode($cleaned)]);
        }
    },
    'down' => function (Builder $schema) {
        // Nada a desfazer.
    },
];
