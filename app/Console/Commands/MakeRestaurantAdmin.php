<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class MakeRestaurantAdmin extends Command
{
    protected $signature = 'restaurant:admin {email : Email of an existing account}';

    protected $description = 'Grant restaurant administrator access to an existing account';

    public function handle(): int
    {
        $email = $this->argument('email');
        $user = User::query()->where('email', User::normalizeEmail(is_string($email) ? $email : ''))->first();
        if (! $user) {
            $this->error('Créez d’abord un compte depuis la page d’inscription.');

            return self::FAILURE;
        }
        $user->forceFill(['role' => 'admin'])->save();
        Log::channel('security')->notice('role_granted', ['user_id' => $user->id, 'role' => 'admin']);
        $this->info('Accès administrateur accordé.');
        if (config('site.admin_two_factor') && ! $user->hasEnabledTwoFactorAuthentication()) {
            $this->warn('Ce compte devra activer la double authentification (Administration > Sécurité) avant d’ouvrir l’administration.');
        }

        return self::SUCCESS;
    }
}
