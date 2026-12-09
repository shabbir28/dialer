<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class CreateLabUser extends Command
{
    protected $signature = 'identity:create-lab-user';
    protected $description = 'Create a synthetic loopback account with an interactively entered password';

    public function handle(): int
    {
        if (! app()->environment('local') || ! $this->input->isInteractive()) {
            $this->error('Use an interactive local development shell.');

            return self::FAILURE;
        }
        $data = [
            'name' => $this->ask('Display name'),
            'email' => strtolower(trim((string) $this->ask('Email ending in @goconnectivo.com'))),
            'role' => $this->choice('Platform role', array_keys(User::ROLES), 0),
            'password' => $this->secret('Password (12 or more characters, up to 72 bytes)'),
        ];
        $validation = Validator::make($data, [
            'name' => ['required','string','max:100'], 'email' => ['required','email:rfc','ends_with:@goconnectivo.com','max:254'],
            'role' => ['required', Rule::in(array_keys(User::ROLES))], 'password' => ['required','string','min:12'],
        ]);
        if ($validation->fails() || strlen((string) $data['password']) > 72 || str_contains((string) $data['password'], "\0")) {
            $this->error('Invalid profile or password. No account created.');

            return self::FAILURE;
        }
        try {
            DB::transaction(function () use ($data): void {
                $user = User::create(['name'=>$data['name'], 'email'=>$data['email'], 'platform_role'=>User::ROLES[$data['role']], 'password'=>$data['password']]);
                DB::table('identity_audit_events')->insert(['actor_id'=>null, 'action'=>'identity.user.provisioned_locally',
                    'scope'=>'platform', 'resource_id'=>(string) $user->id, 'request_id'=>(string) Str::uuid(), 'created_at'=>now()]);
            });
        } catch (UniqueConstraintViolationException) {
            $this->error('An account already uses that address. No change made.');

            return self::FAILURE;
        }
        $this->info('Local account created.');

        return self::SUCCESS;
    }
}
