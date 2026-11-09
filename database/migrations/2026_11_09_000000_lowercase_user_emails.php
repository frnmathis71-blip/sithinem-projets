<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sign-in and password reset look emails up in lower case. Accounts saved with capitals
 * (email changed in the profile, account created from the console) could no longer sign in.
 */
return new class extends Migration
{
    public function up(): void
    {
        $emails = DB::table('users')->pluck('email', 'id');
        $taken = $emails->map(fn (string $email) => Str::lower(trim($email)))->countBy();
        foreach ($emails as $id => $email) {
            $normalized = Str::lower(trim($email));
            if ($normalized === $email) {
                continue;
            }
            // Two accounts differing only by case: leave both untouched for a manual decision.
            if ($taken[$normalized] > 1) {
                Log::warning('Adresse email en double à fusionner manuellement.', ['user_id' => $id]);

                continue;
            }
            DB::table('users')->where('id', $id)->update(['email' => $normalized]);
        }
    }

    public function down(): void
    {
        // Lower-case addresses stay valid: nothing to restore.
    }
};
