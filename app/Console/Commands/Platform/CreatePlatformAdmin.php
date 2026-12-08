<?php

namespace App\Console\Commands\Platform;

use App\Models\PlatformAdmin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

#[Signature('platform:create-admin {--name= : Nome} {--email= : E-mail}')]
#[Description('Create a platform administrator; the password is asked for, never passed as an option')]
class CreatePlatformAdmin extends Command
{
    public function handle(): int
    {
        $data = [
            'name' => $this->option('name') ?: $this->ask('Nome'),
            'email' => $this->option('email') ?: $this->ask('E-mail'),
            'password' => $this->secret('Senha (mínimo 12 caracteres)'),
            'password_confirmation' => $this->secret('Confirme a senha'),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique(PlatformAdmin::class, 'email')],
            'password' => ['required', 'string', 'confirmed', Password::min(12)],
        ], [], ['name' => 'nome', 'email' => 'e-mail', 'password' => 'senha']);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        PlatformAdmin::query()->create($validator->safe()->only(['name', 'email', 'password']));

        $this->info("Administrador da plataforma criado: {$data['email']}");

        return self::SUCCESS;
    }
}
