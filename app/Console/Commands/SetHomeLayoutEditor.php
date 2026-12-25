<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class SetHomeLayoutEditor extends Command
{
    protected $signature = 'home:editor {email} {--revoke : Remove Home layout access}';

    protected $description = 'Grant or revoke Home layout editing for an existing customer account';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $matches = User::query()->whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();

        if ($matches->count() !== 1) {
            $this->error('The email must match exactly one existing customer account. No permission was changed.');

            return self::FAILURE;
        }

        $matches->first()->forceFill(['can_edit_home_layout' => ! $this->option('revoke')])->save();
        $this->info($this->option('revoke') ? 'Home layout access revoked.' : 'Home layout access granted.');

        return self::SUCCESS;
    }
}
