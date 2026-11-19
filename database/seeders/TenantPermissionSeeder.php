<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class TenantPermissionSeeder extends Seeder
{
    private const ADMIN_ONLY = ['Debts', 'Boxes Section', 'Special Tasks', 'Checks'];

    // Explicit catalog from current route requirements and migration seeds.
    // Preserve existing IDs, labels and restrictive grant policies.
    public const PERMISSIONS = [
        'Adjust Inventory Cost',
        'Adjust Stock',
        'Boxes Section',
        'Checks',
        'Checks Incoming Create',
        'Checks Incoming View',
        'Checks Outgoing Create',
        'Checks Outgoing View',
        'Cost Price',
        'Daily Boxes',
        'Data Completion',
        'Debts',
        'Delete Purchase Invoices',
        'Delivery Company Accounts',
        'Edit Employee Task',
        'Employee Impersonation',
        'Employee Tasks',
        'Employees Attendance Manage',
        'Employees Attendance View',
        'Employees Create',
        'Employees Delete',
        'Employees Edit Basic',
        'Employees Financial View',
        'Employees Fingerprint Manage',
        'Employees Logs View',
        'Employees Orders Manage',
        'Employees Password Manage',
        'Employees Permissions Manage',
        'Employees Permissions View',
        'Employees Points Manage',
        'Employees Points View',
        'Employees Rewards Rules Manage',
        'Employees Salary Pay',
        'Employees Section',
        'Employees View',
        'Financial Assets Delete',
        'Financial Assets Depreciate',
        'Financial Assets Manage',
        'Financial Assets Reports',
        'Financial Assets View',
        'Financial Destructions Manage',
        'Financial Destructions View',
        'Financial Expenses Create',
        'Financial Expenses Edit',
        'Financial Expenses Reports',
        'Financial Expenses View',
        'Financial Official Papers Delete',
        'Financial Official Papers Manage',
        'Financial Official Papers View',
        'Follow-up Section',
        'General Data',
        'Goal Creation',
        'Maintenance',
        'Maintenance Services Settings',
        'Manage Purchases',
        'Messages Section',
        'Notification Center Manage',
        'Online Store Categories Manage',
        'Online Store Content Manage',
        'Online Store Products Manage',
        'Online Store Promotions Manage',
        'Online Store Reviews Manage',
        'Online Store Settings Manage',
        'Online Store View',
        'Product Quick Edit',
        'Projects and Purchases Management',
        'Purchasing Section',
        'Sales',
        'Sales Cancel Closed Review',
        'Sales Daily Close Review',
        'Sales Settings',
        'Smart Home',
        'Social Center WhatsApp',
        'Special Tasks',
        'Stock',
        'Stock Inventory Settings',
        'View Inventory Cost',
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $name) {
            Permission::query()->firstOrCreate(
                ['name_en' => $name],
                ['name' => $name, 'grant_policy' => in_array($name, self::ADMIN_ONLY, true) ? 'admin_only' : 'permissions_manage']
            );
        }
    }
}
