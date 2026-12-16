<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        $roles = Role::where('guard_name', 'web')
            ->whereIn('name', ['consultant', 'external'])
            ->get();

        foreach ($roles as $role) {
            $role->givePermissionTo(Permission::findOrCreate('update practice status', 'web'));
        }
    }

    public function down(): void
    {
        // Existing installations may already have granted this permission.
    }
};
