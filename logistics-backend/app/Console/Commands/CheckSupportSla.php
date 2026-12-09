<?php

namespace App\Console\Commands;

use App\Services\Support\SupportWorkHandoff;
use App\Support\BusinessWriteGuard;
use Illuminate\Console\Command;

class CheckSupportSla extends Command
{
    protected $signature = 'support-center:check-sla';

    protected $description = 'Notify the case manager and authorized department coordinators about overdue work';

    public function handle(): int
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->info('Cảnh báo mới: '.app(SupportWorkHandoff::class)->overdue());

        return self::SUCCESS;
    }
}
