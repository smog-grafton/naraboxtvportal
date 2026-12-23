<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            ['name' => 'admin', 'display_name' => 'Administrator', 'description' => 'Full system access'],
            ['name' => 'vj', 'display_name' => 'Video Jockey', 'description' => 'Content translator and narrator'],
            ['name' => 'customer', 'display_name' => 'Customer', 'description' => 'Regular viewer and subscriber'],
            ['name' => 'media_library', 'display_name' => 'Movie Library', 'description' => 'Media library or studio creator account'],
            ['name' => 'movie_manager', 'display_name' => 'Movie Manager', 'description' => 'Content operations staff without financial or catalog deletion access'],
        ];

        foreach ($roles as $role) {
            Role::firstOrCreate(['name' => $role['name']], $role);
        }
    }
}
