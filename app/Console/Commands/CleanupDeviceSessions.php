<?php

namespace App\Console\Commands;

use App\Models\PlaybackSession;
use App\Models\SubscriptionGroupMember;
use App\Models\TvDevice;
use App\Models\TvDeviceCode;
use Illuminate\Console\Command;

class CleanupDeviceSessions extends Command
{
    protected $signature = 'devices:cleanup';

    protected $description = 'Expire pairing challenges, stale stream leases and pending sharing invitations without logging users out';

    public function handle(): int
    {
        TvDeviceCode::whereIn('status', ['PENDING', 'APPROVED'])->where('expires_at', '<=', now())->update(['status' => 'EXPIRED']);
        TvDeviceCode::where('expires_at', '<', now()->subDay())->delete();
        TvDevice::whereNull('user_id')->where('created_at', '<', now()->subDay())->whereDoesntHave('deviceCodes')->delete();
        PlaybackSession::whereNull('ended_at')->where('lease_expires_at', '<=', now())->update(['ended_at' => now(), 'exit_reason' => 'lease_expired']);
        SubscriptionGroupMember::where('status', 'INVITED')->where('expires_at', '<=', now())->delete();
        $this->info('Expired pairing and playback state cleaned. Authentication sessions preserved.');

        return self::SUCCESS;
    }
}
