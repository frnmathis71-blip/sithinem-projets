<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Checks the email settings in .env by sending a short message, and explains the usual mistakes. */
class SendTestMail extends Command
{
    protected $signature = 'restaurant:test-mail {email : Address that should receive the test message}';

    protected $description = 'Send a test email to check the SMTP settings (password reset, notifications)';

    public function handle(): int
    {
        $mailer = (string) config('mail.default');
        if (in_array($mailer, ['log', 'array'], true)) {
            $this->error("MAIL_MAILER={$mailer} : les e-mails sont écrits dans le journal, jamais envoyés. Configurez MAIL_MAILER=smtp dans .env (voir .env.example), puis php artisan optimize:clear.");

            return self::FAILURE;
        }
        $this->line("Envoi via « {$mailer} » ({$this->server()}) depuis ".config('mail.from.address').'…');
        try {
            Mail::raw('Ceci est un message de test envoyé par le site '.config('app.url').'. Si vous le lisez, les e-mails (dont « Mot de passe oublié ») fonctionnent.', function ($message) {
                $message->to((string) $this->argument('email'))->subject('Test d’envoi · '.config('app.name'));
            });
        } catch (Throwable $exception) {
            $this->error('Échec de l’envoi : '.$exception->getMessage());
            $this->line('Vérifiez MAIL_HOST, MAIL_PORT, MAIL_SCHEME, MAIL_USERNAME, MAIL_PASSWORD, et que MAIL_FROM_ADDRESS est une adresse de ce compte e-mail.');

            return self::FAILURE;
        }
        $this->info('Message accepté par le serveur. Vérifiez la boîte de réception (et les indésirables).');

        return self::SUCCESS;
    }

    private function server(): string
    {
        return config('mail.mailers.smtp.host').':'.config('mail.mailers.smtp.port');
    }
}
