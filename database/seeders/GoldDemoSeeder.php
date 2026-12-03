<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\MockUser;
use Illuminate\Database\Seeder;

class GoldDemoSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(['id' => MockUser::ID], [
            'name' => 'Demo User',
            'email' => MockUser::EMAIL,
            'password' => bin2hex(random_bytes(32)),
        ]);
    }
}
