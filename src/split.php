<?php
declare(strict_types=1);

/* How the Profit (Public Price − Selling Price) of a sold item is split: platform, goodwill, support, blogger. Needs setting(). */

/** What the supplier receives for one unit sold at $unit (the "promo" price, scaled for variants). */
function base_price(array $p, float $unit): float {
    $pr = (float)($p['promo_price'] ?? 0); $pp = (float)$p['price'];
    return ($pr > 0 && $pp > 0 && $pr < $pp) ? round($unit * $pr / $pp, 2) : $unit;
}
function platform_pct(): float { return max(0.0, min(100.0, (float)setting('platform_commission', '10'))); }
/** Goodwill % and Support % of the Profit of this product, the product taken as a whole: [goodwill, support]. */
function extras_pct(array $p): array { return [max(0.0, min(100.0, (float)($p['goodwill_pct'] ?? 0))), max(0.0, min(100.0, (float)($p['support_pct'] ?? 0)))]; }
/** Goodwill and Support amounts of an item: [goodwill, support], each a % of the Profit (price − Selling Price); both 0 unless the money can go to the hub. */
function item_extras(array $p, float $unit, int $qty): array {
    [$gw, $sp] = extras_pct($p);
    if ($gw <= 0 && $sp <= 0) return [0.0, 0.0];
    $margin = max(0.0, ($unit - base_price($p, $unit)) * $qty);
    return [round($margin * $gw / 100, 2), round($margin * $sp / 100, 2)];
}
/** Split of the margin (price − Selling Price = Profit): [platform fee, blogger share]. Goodwill and Support are taken first; the blogger gets what is left, and with no blogger the seller keeps it. */
function item_split(array $p, float $unit, int $qty, bool $hasReseller): array {
    $margin = max(0.0, ($unit - base_price($p, $unit)) * $qty);
    $fee = round($margin * platform_pct() / 100, 2);                  // total platform commission (Basebase + agent)
    [$gw, $sp] = item_extras($p, $unit, $qty);
    return [$fee, $hasReseller ? max(0.0, round($margin - $fee - $gw - $sp, 2)) : 0.0];     // no blogger: the seller keeps the rest of the margin
}
