<?php
/**
 * Read-only display prices from HP Inventory.
 *
 * @package HP_Products_Manager
 */

if (!defined('ABSPATH')) {
    exit;
}

final class HP_PM_Location_Prices {
    // Matches the Products list's all-load threshold.
    public const MAX_KEYS = 2500;

    public static function available(): bool {
        return function_exists('hp_inventory_priced_locations')
            && function_exists('hp_inventory_location_prices')
            && function_exists('current_user_can')
            && current_user_can('manage_woocommerce');
    }

    public static function locations(): array {
        if (!self::available()) {
            return [];
        }

        try {
            $locations = hp_inventory_priced_locations();
        } catch (\Throwable $error) {
            return [];
        }

        $normalized = [];
        foreach ($locations as $location) {
            $id = $location['id'] ?? null;
            if (!is_int($id) || $id < 1) {
                continue;
            }

            $name = sanitize_text_field($location['name'] ?? '');
            preg_match('/\A.{0,60}/us', $name, $label);
            $url = $location['url'] ?? '';
            $normalized[] = [
                'id'   => $id,
                'name' => $label[0] ?? '',
                'url'  => is_string($url) ? esc_url_raw($url) : '',
            ];
            if (count($normalized) === 10) {
                break;
            }
        }

        return $normalized;
    }

    public static function for_products(array $keys): array {
        $locations = self::locations();
        if (!$locations) {
            return [];
        }

        $unique_keys = [];
        foreach ($keys as $key) {
            if ($key['product_id'] < 1) {
                continue;
            }

            $index = $key['product_id'] . ':' . $key['variation_id'];
            $unique_keys[$index] = $key;
            if (count($unique_keys) === self::MAX_KEYS) {
                break;
            }
        }

        $chunks = array_chunk($unique_keys, 100, true);
        $prices = [];
        foreach ($locations as $location) {
            foreach ($chunks as $chunk) {
                try {
                    $response = hp_inventory_location_prices($location['id'], array_values($chunk), 0);
                } catch (\Throwable $error) {
                    continue;
                }

                foreach ($response['products'] ?? [] as $product) {
                    $effective = $product['effective'] ?? null;
                    $index = ($product['product_id'] ?? 0) . ':' . ($product['variation_id'] ?? 0);
                    if (!is_numeric($effective) || !isset($chunk[$index])) {
                        continue;
                    }

                    $text = $location['name'] . ' $' . number_format((float) $effective, 2, '.', ',');
                    if (is_int($product['ils'] ?? null)) {
                        $text .= ' · ' . $product['ils_text'];
                    }

                    $prices[$index][$location['id']] = [
                        'location_id' => $location['id'],
                        'label'       => $location['name'],
                        'text'        => $text,
                        'url'         => $location['url'],
                    ];
                }
            }
        }

        return array_map('array_values', $prices);
    }
}
