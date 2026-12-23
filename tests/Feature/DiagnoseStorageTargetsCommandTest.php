<?php

namespace Tests\Feature;

use Tests\TestCase;

class DiagnoseStorageTargetsCommandTest extends TestCase
{
    public function test_it_reports_configuration_presence_without_printing_credentials(): void
    {
        $secret = 'must-not-appear-in-console-output';
        config([
            'storage_targets.targets.contabo_nbx.enabled' => false,
            'storage_targets.targets.contabo_nb_nbx.enabled' => false,
            'storage_targets.targets.r2_nbx.enabled' => false,
            'filesystems.disks.contabo.key' => 'test-access-key',
            'filesystems.disks.contabo.secret' => $secret,
        ]);

        $this->artisan('storage:diagnose-targets')
            ->expectsOutputToContain('Access key')
            ->expectsOutputToContain('present')
            ->doesntExpectOutputToContain($secret)
            ->assertExitCode(0);
    }
}
