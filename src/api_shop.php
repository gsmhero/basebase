<?php
declare(strict_types=1);
/*
 * Partner API: PATCH /sellers/{id} { shop_name } — the agent site renames the shop of one of its sellers.
 * The shop keeps its address (slug), so links to it stay valid. $vid is already checked to belong to the calling Agent.
 * @return array{0:int,1:array} HTTP code and answer
 */
function api_rename_shop(int $vid, array $in): array
{
    $name = is_string($in['shop_name'] ?? null) ? mb_substr(trim($in['shop_name']), 0, 190) : '';
    if ($name === '') return [422, ['error' => 'validation', 'message' => 'shop_name is required.']];
    if (val('SELECT 1 FROM vendors WHERE LOWER(shop_name) = LOWER(?) AND id <> ?', [$name, $vid]) && mb_strtolower($name) !== mb_strtolower((string)val('SELECT shop_name FROM vendors WHERE id = ?', [$vid]))) {
        return [409, ['error' => 'name_taken', 'message' => 'Another shop already has this name.']];
    }
    q('UPDATE vendors SET shop_name = ? WHERE id = ?', [$name, $vid]);
    return [200, ['shop_name' => $name]];
}
