<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Exceptions\MessagingException;
use App\Services\TransactionalMail;
use Database\Factories\UserFactory;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $role
 * @property Carbon|null $phone_verified_at
 * @property string|null $pending_phone
 * @property string|null $phone
 * @property string|null $first_name
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $last_login_at
 * @property Carbon|null $anonymized_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'anonymized_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Sign-in, password reset and the Windows application look emails up in lower case:
     * an address saved with capitals (profile, console, import) would lock its owner out.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => self::normalizeEmail($value));
    }

    public static function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    public function displayName(): string
    {
        return trim(($this->first_name ?? '').' '.$this->name);
    }

    /** Password reset link: a Brevo template when BREVO_TEMPLATE_PASSWORD_RESET is set, Laravel's e-mail otherwise. */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $email = $this->getEmailForPasswordReset();
        $this->sendTransactional('password_reset', [
            'name' => $this->displayName(),
            'reset_url' => url(route('password.reset', ['token' => $token, 'email' => $email], false)),
            'expire_minutes' => (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60),
        ], fn () => $this->notify(new ResetPassword($token)));
    }

    /** Only reached when e-mail verification is requested: User does not implement MustVerifyEmail. */
    public function sendEmailVerificationNotification(): void
    {
        $expire = (int) config('auth.verification.expire', 60);
        $this->sendTransactional('verify_email', [
            'name' => $this->displayName(),
            'verification_url' => URL::temporarySignedRoute('verification.verify', now()->addMinutes($expire), ['id' => $this->getKey(), 'hash' => sha1($this->getEmailForVerification())]),
            'expire_minutes' => $expire,
        ], fn () => $this->notify(new VerifyEmail));
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  callable(): mixed  $fallback
     */
    private function sendTransactional(string $template, array $params, callable $fallback): void
    {
        try {
            app(TransactionalMail::class)->send($template, $this->email, $this->displayName(), $params, $fallback);
        } catch (MessagingException $exception) {
            report($exception);

            throw ValidationException::withMessages(['email' => 'L’e-mail n’a pas pu être envoyé. Réessayez dans quelques minutes.']);
        }
    }
}
