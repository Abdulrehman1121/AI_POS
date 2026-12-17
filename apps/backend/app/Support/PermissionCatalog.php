<?php

declare(strict_types=1);

namespace App\Support;

final class PermissionCatalog
{
    /** @return list<array{slug: string, group: string, description: string}> */
    public static function permissions(): array
    {
        $rows = [
            'dashboard.view' => ['Dashboard', 'View operational dashboard'],
            'menu.manage' => ['Menu', 'Manage menu, modifiers and recipes'],
            'orders.view' => ['Orders', 'View orders'],
            'orders.create' => ['Orders', 'Create and update orders'],
            'orders.cancel' => ['Orders', 'Cancel orders'],
            'orders.serve' => ['Orders', 'Mark food served'],
            'orders.discount' => ['Orders', 'Apply discounts above the cashier limit'],
            'kitchen.view' => ['Kitchen', 'View the kitchen display'],
            'kitchen.update' => ['Kitchen', 'Update preparation status'],
            'payments.record' => ['Payments', 'Record payments'],
            'payments.verify' => ['Payments', 'Verify manually recorded digital payments'],
            'registers.review' => ['Payments', 'Review closed register variances'],
            'payments.refund' => ['Payments', 'Refund or void payments'],
            'tables.manage' => ['Tables', 'Edit floors and tables'],
            'tables.session' => ['Tables', 'Open, transfer and close table sessions'],
            'service.manage' => ['Service', 'Handle waiter and cleaning requests'],
            'waitlist.manage' => ['Reception', 'Manage the waiting list'],
            'reservations.manage' => ['Reception', 'Manage reservations'],
            'inventory.manage' => ['Inventory', 'Manage stock, recipes and wastage'],
            'purchases.manage' => ['Purchasing', 'Manage suppliers and purchases'],
            'expenses.manage' => ['Finance', 'Record expenses'],
            'expenses.approve' => ['Finance', 'Approve expenses'],
            'customers.manage' => ['CRM', 'Manage customers and loyalty'],
            'promotions.manage' => ['Marketing', 'Manage promotions'],
            'attendance.self' => ['Staff', 'Record personal attendance'],
            'staff.manage' => ['Staff', 'Manage staff, roles and attendance'],
            'reports.view' => ['Reports', 'View reports'],
            'settings.manage' => ['Settings', 'Manage restaurant settings'],
            'backups.manage' => ['System', 'Create and restore backups'],
            'audit.view' => ['System', 'View audit logs'],
            'feedback.manage' => ['Feedback', 'Review feedback and complaints'],
            'delivery.manage' => ['Delivery', 'Manage delivery orders'],
            'printers.manage' => ['Printing', 'Manage printers and reprints'],
            'insights.view' => ['Insights', 'View business insights'],
            'platform.manage' => ['Platform', 'Manage the platform'],
        ];

        $out = [];
        foreach ($rows as $slug => [$group, $description]) {
            $out[] = compact('slug', 'group', 'description');
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    public static function roles(): array
    {
        $all = array_column(self::permissions(), 'slug');
        $restaurant = array_values(array_filter($all, fn (string $slug) => $slug !== 'platform.manage'));
        $manager = array_values(array_filter($restaurant, fn (string $slug) => ! in_array($slug, ['backups.manage'], true)));

        $roles = [
            'platform_admin' => $all,
            'owner' => $restaurant,
            'general_manager' => $restaurant,
            'branch_manager' => $manager,
            'cashier' => ['dashboard.view', 'orders.view', 'orders.create', 'payments.record', 'payments.verify', 'tables.session', 'printers.manage', 'reports.view'],
            'waiter' => ['dashboard.view', 'orders.view', 'orders.create', 'orders.serve', 'service.manage', 'tables.session', 'kitchen.view'],
            'receptionist' => ['dashboard.view', 'waitlist.manage', 'reservations.manage', 'tables.session', 'service.manage'],
            'chef' => ['kitchen.view', 'kitchen.update', 'orders.view', 'orders.cancel'],
            'kitchen_staff' => ['kitchen.view', 'kitchen.update', 'orders.view'],
            'inventory_manager' => ['dashboard.view', 'inventory.manage', 'menu.manage', 'reports.view'],
            'purchasing_manager' => ['dashboard.view', 'purchases.manage', 'inventory.manage', 'expenses.manage', 'reports.view'],
            'accountant' => ['dashboard.view', 'reports.view', 'expenses.manage', 'expenses.approve', 'payments.refund', 'registers.review', 'audit.view', 'insights.view'],
            'delivery_staff' => ['delivery.manage', 'orders.view', 'orders.serve'],
            'cleaning_staff' => ['service.manage', 'tables.session'],
            'marketing_manager' => ['promotions.manage', 'customers.manage', 'feedback.manage', 'reports.view', 'insights.view'],
            'support_operator' => ['platform.manage'],
            'customer' => [],
        ];
        foreach ($roles as $role => &$permissions) {
            if (! in_array($role, ['customer', 'support_operator'], true) && ! in_array('attendance.self', $permissions, true)) {
                $permissions[] = 'attendance.self';
            }
        }

        return $roles;
    }
}
