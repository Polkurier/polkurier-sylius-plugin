<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Menu;

use Knp\Menu\ItemInterface;
use Sylius\Bundle\AdminBundle\Menu\Provider\MenuProviderInterface;

/**
 * Adds the "Polkurier" section to the Sylius admin main menu: one expandable top-level item (like "Catalog" or "Sales")
 * whose children lead to every Polkurier configuration screen.
 *
 * The Sylius 2.3 sidebar renders only two levels, so the section is a root item rather than an entry nested in
 * "Configuration". Each child lists its create/update routes in `extras.routes`, so the KnpMenu route voter marks the
 * child current on those pages and the sidebar expands the section there. The tag priority (-650, config/services.php)
 * places the section between Sylius' "Configuration" (-600) and "Official support" (-700).
 *
 * @internal
 */
final class AdminMenuProvider implements MenuProviderInterface
{
    public const SECTION = 'polkurier';

    /**
     * Children of the section, in display order: item name => [index route, further routes of the screen, icon].
     *
     * @var array<string, array{string, list<string>, string}>
     */
    private const ITEMS = [
        'channel_settings' => [
            'polkurier_sylius_admin_channel_settings_index',
            ['polkurier_sylius_admin_channel_settings_create', 'polkurier_sylius_admin_channel_settings_update'],
            'tabler:truck-delivery',
        ],
        'shipping_method_mappings' => [
            'polkurier_sylius_admin_shipping_method_mapping_index',
            [
                'polkurier_sylius_admin_shipping_method_mapping_create',
                'polkurier_sylius_admin_shipping_method_mapping_create_for_channel',
                'polkurier_sylius_admin_shipping_method_mapping_update',
            ],
            'tabler:map-pin',
        ],
        'senders' => [
            'polkurier_sylius_admin_sender_index',
            ['polkurier_sylius_admin_sender_create', 'polkurier_sylius_admin_sender_update'],
            'tabler:address-book',
        ],
        'cover_addresses' => [
            'polkurier_sylius_admin_cover_address_index',
            ['polkurier_sylius_admin_cover_address_create', 'polkurier_sylius_admin_cover_address_update'],
            'tabler:mail-forward',
        ],
        'parcel_templates' => [
            'polkurier_sylius_admin_parcel_template_index',
            ['polkurier_sylius_admin_parcel_template_create', 'polkurier_sylius_admin_parcel_template_update'],
            'tabler:package',
        ],
        'bank_accounts' => [
            'polkurier_sylius_admin_bank_account_index',
            ['polkurier_sylius_admin_bank_account_create', 'polkurier_sylius_admin_bank_account_update'],
            'tabler:building-bank',
        ],
        'cod_payment_methods' => [
            'polkurier_sylius_admin_cod_payment_method_index',
            ['polkurier_sylius_admin_cod_payment_method_create'],
            'tabler:cash',
        ],
        'shipping_defaults' => [
            'polkurier_sylius_admin_shipping_defaults_index',
            ['polkurier_sylius_admin_shipping_defaults_create', 'polkurier_sylius_admin_shipping_defaults_update'],
            'tabler:adjustments',
        ],
        'shipments' => [
            'polkurier_sylius_admin_polkurier_shipment_index',
            [],
            'tabler:truck-delivery',
        ],
        'integration_health' => [
            'polkurier_sylius_admin_integration_health',
            [],
            'tabler:heartbeat',
        ],
        'operation_log' => [
            'polkurier_sylius_admin_shipment_attempt_index',
            [],
            'tabler:history',
        ],
    ];

    public function __invoke(ItemInterface $menu): void
    {
        $section = $menu
            ->addChild(self::SECTION)
            ->setLabel('polkurier_sylius.menu.admin.header')
            ->setLabelAttribute('icon', 'tabler:truck');

        foreach (self::ITEMS as $name => [$route, $routes, $icon]) {
            $section
                ->addChild($name, [
                    'route' => $route,
                    'extras' => ['routes' => array_map(static fn (string $other): array => ['route' => $other], $routes)],
                ])
                ->setLabel('polkurier_sylius.menu.admin.' . $name)
                ->setLabelAttribute('icon', $icon);
        }
    }
}
