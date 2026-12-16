<?php

namespace App\Enums;

/**
 * Dashboard sections of the permission matrix (SRS §6.2). The admin has full access to every section;
 * for staff the admin picks one level per section, and each level grants a fixed set of permissions.
 */
enum DashboardSection: string
{
    case Dashboard = 'dashboard';
    case Catalog = 'catalog';
    case Inventory = 'inventory';
    case Orders = 'orders';
    case Receipts = 'receipts';
    case Customers = 'customers';
    case Shipping = 'shipping';
    case Content = 'content';
    case Reports = 'reports';
    case Settings = 'settings';
    case Users = 'users';

    /**
     * Staff levels for this section mapped to the permissions they grant. Empty for admin-only sections.
     * A higher level includes the permissions of the lower ones.
     *
     * @return array<string, list<string>>
     */
    public function staffLevels(): array
    {
        return match ($this) {
            self::Dashboard => ['view' => ['dashboard.view']],
            self::Catalog => ['view' => ['catalog.view'], 'edit' => ['catalog.view', 'catalog.edit']],
            self::Inventory => ['view' => ['inventory.view'], 'adjust' => ['inventory.view', 'inventory.adjust']],
            self::Orders => ['view' => ['orders.view'], 'update_status' => ['orders.view', 'orders.update-status']],
            self::Receipts => ['review' => ['receipts.review']],
            self::Customers => ['view' => ['customers.view']],
            self::Shipping => ['view' => ['shipping.view'], 'edit' => ['shipping.view', 'shipping.edit']],
            self::Content => ['edit' => ['content.edit']],
            self::Reports => ['view' => ['reports.view']],
            self::Settings, self::Users => [],
        };
    }

    /**
     * Every permission of this section, including admin-only ones.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Settings => ['settings.manage'],
            self::Users => ['users.manage'],
            default => array_values(array_unique(array_merge(...array_values($this->staffLevels())))),
        };
    }

    /**
     * @return list<string>
     */
    public static function allPermissions(): array
    {
        return array_merge(...array_map(fn (self $section): array => $section->permissions(), self::cases()));
    }
}
