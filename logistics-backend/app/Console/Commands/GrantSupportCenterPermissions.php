<?php

namespace App\Console\Commands;

use App\Models\Role;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GrantSupportCenterPermissions extends Command
{
    protected $signature = 'support-center:grant-permissions {--apply : Apply additive role grants after review}';

    protected $description = 'Preview or apply additive support center permissions without seeding employees';

    public function handle(): int
    {
        foreach (config('support_center.roles') as $key => $permissions) {
            $this->line($key.': '.implode(', ', $permissions));
        }
        if (! $this->option('apply')) {
            return self::SUCCESS;
        }
        abort_unless(config('business.writes_enabled'), 423, 'Business writes are disabled.');
        DB::transaction(function () {
            foreach (config('support_center.roles') as $key => $permissions) {
                $role = Role::where('key', $key)->lockForUpdate()->first();
                if ($role) {
                    $role->update(['permissions' => array_values(array_unique([...($role->permissions ?? []), ...array_map(fn ($p) => 'support_cases.'.$p, $permissions)]))]);
                }
            }
        });

        return self::SUCCESS;
    }
}
