<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Supplier\Digiflazz\DigiflazzAdapter;

/**
 * ADR-146 2027-01-01 addendum (run scope): what a Run now can be narrowed to.
 * A scope is a Digiflazz group label as the price sync stores it: one game
 * ("MOBILE LEGENDS — Malaysia") or its whole category ("MOBILE LEGENDS").
 * Digiflazz's own grouping, not our catalog's, so a SKU with no package is
 * covered too.
 */
final class PanelGroups
{
    /** @return list<array{value: string, skus: int, category: bool}> every category with more than one game, each followed by its games */
    public static function options(Supplier $supplier): array
    {
        $products = SupplierProduct::query()->where('supplier_id', $supplier->id);

        // The last sync's rows only: a product deleted from the panel keeps its old row.
        $games = (clone $products)->where('last_synced_at', $products->max('last_synced_at'))
            ->where('status_raw', '!=', DigiflazzAdapter::OFF_IN_PANEL)->whereNotNull('group_label')
            ->selectRaw('group_label, COUNT(*) as skus')->groupBy('group_label')->orderBy('group_label')->toBase()->get();

        return $games->groupBy(fn ($g) => explode(DigiflazzAdapter::GROUP_SEPARATOR, $g->group_label)[0])
            ->flatMap(fn ($in, $category) => [
                ...($in->count() > 1 ? [['value' => (string) $category, 'skus' => (int) $in->sum('skus'), 'category' => true]] : []),
                ...$in->reject(fn ($g) => $in->count() > 1 && $g->group_label === $category)
                    ->map(fn ($g) => ['value' => $g->group_label, 'skus' => (int) $g->skus, 'category' => false])->all(),
            ])->values()->all();
    }

    public static function covers(?string $scope, ?string $groupLabel): bool
    {
        return $scope === null || $groupLabel === $scope || str_starts_with((string) $groupLabel, $scope.DigiflazzAdapter::GROUP_SEPARATOR);
    }
}
