<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(DeviceSettingsSeeder::class);

        $this->call([
            RoleSeeder::class,
            RolePermissionSeeder::class,
            CategorySeeder::class,
            CatalogArchitectureSeeder::class,
            GenreSeeder::class,
            VJSeeder::class,
            ActorSeeder::class,
            MovieSeeder::class,
            ArticleSeeder::class,
            NaraBoxPartnerProgramNewsSeeder::class,
            PartnerBenefitTypeSeeder::class,
            PartnerBenefitSeeder::class,
            PaymentGatewaySeeder::class,
            PawaPayGatewaySeeder::class,
            ManualPaymentGatewaySeeder::class,
            SubscriptionPlanSeeder::class,
            SmtpSettingSeeder::class,
            EmailTemplateSeeder::class,
            CreatorPlatformSeeder::class,
            CreatorProgramSeeder::class,
            AdminAlertSettingSeeder::class,
            HeroSlideSeeder::class,
            CmsPageSeeder::class,
            PlatformOperationsSeeder::class,
            SecuritySettingsSeeder::class,
            CurrentIncidentSecurityRulesSeeder::class,
            WithdrawalSettingsSeeder::class,
        ]);

        // Create a test admin user
        $adminRole = \App\Models\Role::where('name', 'admin')->first();
        if (! User::where('email', 'admin@narabox.tv')->exists()) {
            User::factory()->create([
                'name' => 'Admin User',
                'email' => 'admin@narabox.tv',
                'role_id' => $adminRole->id ?? null,
                'plan' => 'ELITE',
                'plan_status' => 'ACTIVE',
            ]);
        }
    }
}
