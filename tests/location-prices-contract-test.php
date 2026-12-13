<?php
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

function sanitize_text_field(string $value): string {
    return trim(strip_tags($value));
}

function esc_url_raw(string $url): string {
    return preg_match('~^https?://~i', $url) ? $url : '';
}

function current_user_can(string $capability): bool {
    return $capability === 'manage_woocommerce' && $GLOBALS['can_manage_woocommerce'];
}

function check_location_prices(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

require_once dirname(__DIR__) . '/includes/class-hp-pm-location-prices.php';

$can_manage_woocommerce = true;
$first_key = ['product_id' => 1, 'variation_id' => 0];
check_location_prices(!HP_PM_Location_Prices::available(), 'Absent Inventory must be unavailable.');
check_location_prices(HP_PM_Location_Prices::locations() === [], 'Absent Inventory must return no locations.');
check_location_prices(HP_PM_Location_Prices::for_products([$first_key]) === [], 'Absent Inventory must return no prices.');

$satellite_url = 'https://example.test/wp-admin/admin.php?page=stock&tab=prices&location_id=12';
$location_rows = [
    ['id' => 0, 'name' => 'Invalid'],
    ['id' => '11', 'name' => 'String ID'],
    ['id' => 12, 'name' => ' <b>Satellite</b> ', 'url' => $satellite_url],
    ['id' => 13, 'name' => str_repeat('א', 61), 'url' => 42],
];
$location_calls = 0;
$price_calls = [];
$throw_locations = false;
$throw_price_location = null;

if (!function_exists('hp_inventory_priced_locations')) {
    function hp_inventory_priced_locations(): array {
        ++$GLOBALS['location_calls'];
        if ($GLOBALS['throw_locations']) {
            throw new RuntimeException('Locations unavailable');
        }
        return $GLOBALS['location_rows'];
    }
}

check_location_prices(HP_PM_Location_Prices::locations() === [], 'A missing price contract must return no locations.');
check_location_prices(HP_PM_Location_Prices::for_products([$first_key]) === [], 'A missing price contract must return no prices.');

if (!function_exists('hp_inventory_location_prices')) {
    function hp_inventory_location_prices(int $location_id, array $products, int $formula_id = 0): array {
        $GLOBALS['price_calls'][] = [$location_id, $products, $formula_id];
        if ($GLOBALS['throw_price_location'] === $location_id) {
            throw new RuntimeException('Prices unavailable');
        }

        $rows = [];
        foreach ($products as $product) {
            $price = match ($product['product_id']) {
                1 => [45.3, 151, '₪151'],
                2 => [12, null, '—'],
                3 => [null, null, '—'],
                default => [1234.5, null, '—'],
            };
            $rows[] = $product + ['effective' => $price[0], 'ils' => $price[1], 'ils_text' => $price[2]];
        }
        return ['products' => $rows];
    }
}

$can_manage_woocommerce = false;
check_location_prices(!HP_PM_Location_Prices::available(), 'Missing manage_woocommerce must disable the contracts.');
check_location_prices(HP_PM_Location_Prices::locations() === [], 'Unauthorized staff must get no locations.');
check_location_prices(HP_PM_Location_Prices::for_products([$first_key]) === [], 'Unauthorized staff must get no prices.');
check_location_prices($location_calls === 0 && $price_calls === [], 'Unavailable or unauthorized contracts must never be called.');

$can_manage_woocommerce = true;
check_location_prices(HP_PM_Location_Prices::available(), 'Both contracts and the capability must enable prices.');
check_location_prices(HP_PM_Location_Prices::locations() === [
    ['id' => 12, 'name' => 'Satellite', 'url' => $satellite_url],
    ['id' => 13, 'name' => str_repeat('א', 60), 'url' => ''],
], 'Locations must preserve order and normalize IDs, labels and URLs.');

$keys = [];
for ($id = 1; $id <= 229; ++$id) {
    $keys[] = ['product_id' => $id, 'variation_id' => 0];
}
$keys[] = ['product_id' => 5, 'variation_id' => 77];
$prices = HP_PM_Location_Prices::for_products(array_merge(
    [['product_id' => 0, 'variation_id' => 0], $first_key],
    $keys,
    [$keys[100]]
));

$expected_calls = [];
foreach ([12, 13] as $location_id) {
    foreach (array_chunk($keys, 100) as $chunk) {
        $expected_calls[] = [$location_id, $chunk, 0];
    }
}
check_location_prices($price_calls === $expected_calls, 'Each location must get three ordered, unique batches of at most 100 keys using the main formula.');
check_location_prices(($prices['1:0'][0] ?? null) === [
    'location_id' => 12,
    'label'       => 'Satellite',
    'text'        => 'Satellite $45.30 · ₪151',
    'url'         => $satellite_url,
], 'Price entries must include the correct label, price text and Stock > Prices URL.');
check_location_prices(array_column($prices['1:0'], 'location_id') === [12, 13], 'Price entries must be in location order.');
check_location_prices(($prices['2:0'][0]['text'] ?? '') === 'Satellite $12.00', 'A missing ILS price must omit the separator and ILS text.');
check_location_prices(!isset($prices['3:0']), 'A null effective price must produce no entry.');
check_location_prices(($prices['5:77'][0]['text'] ?? '') === 'Satellite $1,234.50', 'Variation IDs and thousands separators must be preserved.');

$price_calls = [];
$throw_locations = true;
check_location_prices(HP_PM_Location_Prices::locations() === [], 'A throwing location contract must fail soft.');
check_location_prices(HP_PM_Location_Prices::for_products([$first_key]) === [] && $price_calls === [], 'A throwing location contract must prevent price calls.');
$throw_locations = false;
$throw_price_location = 12;
$remaining_prices = HP_PM_Location_Prices::for_products([$first_key]);
check_location_prices(array_column($remaining_prices['1:0'] ?? [], 'location_id') === [13], 'A throwing price call must preserve prices from other calls.');
$location_rows = [$location_rows[2]];
check_location_prices(HP_PM_Location_Prices::for_products([$first_key]) === [], 'A throwing price contract with no successful calls must return no prices.');

$throw_price_location = null;
$price_calls = [];
for ($id = 14; $id <= 23; ++$id) {
    $location_rows[] = ['id' => $id, 'name' => 'Location ' . $id, 'url' => ''];
}
check_location_prices(count(HP_PM_Location_Prices::locations()) === 10, 'At most 10 locations may be returned.');
check_location_prices(HP_PM_Location_Prices::MAX_KEYS === 2500, 'The price key limit must match the Products list all-load threshold.');
$many_keys = [];
for ($id = 4; $id <= 2603; ++$id) {
    $many_keys[] = ['product_id' => $id, 'variation_id' => 0];
}
$prices = HP_PM_Location_Prices::for_products($many_keys);
check_location_prices(count($prices) === 2500 && isset($prices['2503:0']) && !isset($prices['2504:0']), 'Only the first 2500 unique product keys may be priced.');
check_location_prices(
    array_count_values(array_column($price_calls, 0)) === array_fill_keys([12, ...range(14, 22)], 25),
    'Each location must get exactly 25 price calls.'
);

$script = (string) file_get_contents(dirname(__DIR__) . '/assets/js/products-page.js');
check_location_prices(
    preg_match("/field: 'price'[^}]*formatter: priceFormatter\b/", $script) === 1
        && preg_match('/function priceFormatter\(cell\).*?row\.location_prices/s', $script) === 1,
    'The Price column must use a formatter that reads location_prices.'
);

echo "location-prices-contract-test passed\n";
