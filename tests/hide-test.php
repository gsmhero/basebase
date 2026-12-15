<?php
declare(strict_types=1);
/** Hiding the public profile hides the products too. Run: php tests/hide-test.php */
$log = []; $hidden = [7 => 1, 8 => 0];
function q(string $sql, array $p = []): void { global $log; $log[] = [$sql, $p]; }
function val(string $sql, array $p = []) { global $hidden; return $hidden[$p[0]] ?? 0; }
preg_match('/^function vendor_hidden.*?^function vendor_enforce_hidden.*?^}/ms', file_get_contents(__DIR__ . '/../src/helpers.php'), $m);
eval($m[0]);
$fail = 0; function ok($c, string $w): void { global $fail; if (!$c) { $fail++; echo "FAIL: $w\n"; } }

ok(vendor_hidden(7) && !vendor_hidden(8) && !vendor_hidden(0), 'hidden flag is read per vendor');
$log = []; vendor_set_hidden(8, true);
ok($log[0][0] === 'UPDATE vendors SET hidden = ? WHERE id = ?' && $log[0][1] === [1, 8], 'hiding marks the vendor');
ok(str_contains($log[1][0], "status = 'draft', paused = 1") && str_contains($log[1][0], "status = 'active'") && $log[1][1] === [8], 'hiding pauses only active products');
$log = []; vendor_set_hidden(7, false);
ok($log[0][1] === [0, 7] && str_contains($log[1][0], "status = 'active', paused = 0") && str_contains($log[1][0], 'paused = 1'), 'showing restores only the paused products');
$log = []; vendor_enforce_hidden(8, 5);
ok(count($log) === 1 && str_contains($log[0][0], 'paused = 0') && $log[0][1] === [5], 'a saved product of a visible shop is left alone');
$log = []; vendor_enforce_hidden(7, 5);
ok(count($log) === 2 && str_contains($log[1][0], "status = 'draft', paused = 1"), 'a product published in a hidden shop is paused at once');
echo $fail ? "$fail failed\n" : "All good\n"; exit($fail ? 1 : 0);
