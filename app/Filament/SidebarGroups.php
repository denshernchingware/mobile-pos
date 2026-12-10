<?php

namespace App\Filament;

use Filament\Navigation\NavigationGroup;

final class SidebarGroups
{
    public const SALES = 'Sales & Cash';
    public const STOCK = 'Products & Stock';
    public const SUPPLIERS = 'Suppliers & Purchases';
    public const REPORTS = 'Reports & Review';
    public const SETTINGS = 'Settings';

    public static function ordered(): array
    {
        // Filament 5 renders child icons only if a heading has no custom icon.
        return array_map(
            fn (string $label) => NavigationGroup::make($label)->collapsible(),
            [self::SALES, self::STOCK, self::SUPPLIERS, self::REPORTS, self::SETTINGS],
        );
    }
}
