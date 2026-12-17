<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class FinancialAccountPermissionsSeeder extends Seeder
{
    public const PERMISSIONS = [
        'financial.receivables.view', 'financial.receivables.settle', 'financial.receivables.adjust', 'financial.receivables.reverse',
        'financial.payables.view', 'financial.payables.settle', 'financial.payables.adjust', 'financial.payables.reverse',
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        Role::query()->where('name', 'super-admin')->where('guard_name', 'web')->first()?->givePermissionTo(self::PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
