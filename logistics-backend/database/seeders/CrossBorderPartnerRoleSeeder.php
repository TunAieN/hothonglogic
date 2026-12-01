<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class CrossBorderPartnerRoleSeeder extends Seeder
{
    public function run(): void
    {
        Role::query()->firstOrCreate(['key' => 'china_warehouse_partner'], [
            'name' => 'Nhân viên đối tác kho Trung Quốc',
            'description' => 'Vai trò chuẩn bị cho phân quyền theo kho đối tác.',
            'permissions' => [],
        ]);
    }
}
