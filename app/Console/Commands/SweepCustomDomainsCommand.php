<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Platform\Domains\CustomDomainService;
use Illuminate\Console\Command;

final class SweepCustomDomainsCommand extends Command
{
    protected $signature = 'domains:sweep';
    protected $description = 'Verify pending custom domains, activate verified ones, and expire stale requests';

    public function handle(CustomDomainService $domains): int
    {
        $r = $domains->sweep();
        $this->info("Expired {$r['expired']}, verified {$r['verified']}, activated {$r['activated']}.");

        return self::SUCCESS;
    }
}
