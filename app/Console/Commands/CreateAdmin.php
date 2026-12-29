<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('admin:create {email : What they sign in with} {--name=Admin}')]
#[Description('Create an admin sign-in, or reset its password')]
class CreateAdmin extends Command
{
    public function handle(): int
    {
        $password = Str::password(20, symbols: false);

        User::query()->updateOrCreate(
            ['email' => $this->argument('email')],
            ['name' => $this->option('name'), 'password' => $password],
        );

        $this->line("Email: {$this->argument('email')}");
        $this->line("Password: {$password}");

        return self::SUCCESS;
    }
}
