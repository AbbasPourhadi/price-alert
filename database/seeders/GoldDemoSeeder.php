<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\MockUser;
use Illuminate\Database\Seeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

class GoldDemoSeeder extends Seeder
{
    public function run(): void
    {
        User::firstOrCreate(['email' => MockUser::EMAIL], [
            'name' => 'Demo User',
            'password' => bin2hex(random_bytes(32)),
        ]);
        // The old PostgreSQL seeder could insert the first user without advancing the ID sequence.
        retry(
            2,
            fn () => User::firstOrCreate(['email' => MockUser::SECOND_EMAIL], [
                'name' => 'Second Demo User',
                'password' => bin2hex(random_bytes(32)),
            ]),
            0,
            fn (Throwable $exception) => $exception instanceof UniqueConstraintViolationException,
        );
    }
}
