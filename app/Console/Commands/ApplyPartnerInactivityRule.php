<?php

namespace App\Console\Commands;

use App\Services\PartnerActivityService;
use Illuminate\Console\Command;

class ApplyPartnerInactivityRule extends Command
{
    protected $signature = 'partner:apply-inactivity-rule';

    protected $description = 'Move partners with no new sign-ups to the published lower rate, and restore the rest';

    public function handle(PartnerActivityService $activity): int
    {
        $result = $activity->apply();
        $this->info("Lowered {$result['lowered']}, restored {$result['restored']}.");

        return self::SUCCESS;
    }
}
