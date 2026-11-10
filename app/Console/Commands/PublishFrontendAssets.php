<?php

namespace App\Console\Commands;

use Flux\Flux;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Livewire and Flux serve their scripts through PHP by default. On shared hosting each page then
 * needs three PHP processes instead of one: slower pages, 503 errors once the host's process limit
 * is reached, and sign-in pages whose password "eye" button never loads. Copied into public/,
 * the web server sends them directly. Runs after every composer install/update to stay in step, and the
 * copies are committed: hosts deployed without Composer (FTP, git pull) get them too. On OVH, Apache gzips
 * PHP's copy while keeping its uncompressed Content-Length, which browsers reject (ERR_HTTP2_PROTOCOL_ERROR).
 */
class PublishFrontendAssets extends Command
{
    protected $signature = 'restaurant:publish-assets';

    protected $description = 'Copy the Livewire and Flux scripts into public/ so the web server serves them without PHP';

    public function handle(): int
    {
        // Only what pages load: Livewire picks livewire.min.js (or livewire.js in debug) once its manifest exists.
        $livewire = public_path('vendor/livewire');
        File::ensureDirectoryExists($livewire);
        foreach (['livewire.js', 'livewire.min.js', 'manifest.json'] as $file) {
            File::copy(base_path('vendor/livewire/livewire/dist/'.$file), "$livewire/$file");
        }

        // Same files as Flux's own routes: the free edition answers both URLs with its "lite" build.
        $sources = Flux::pro()
            ? ['flux.js' => 'flux-pro/dist/flux.js', 'flux.min.js' => 'flux-pro/dist/flux.min.js']
            : ['flux.js' => 'flux/dist/flux-lite.min.js', 'flux.min.js' => 'flux/dist/flux-lite.min.js'];
        File::ensureDirectoryExists(public_path('flux'));
        foreach ($sources as $target => $source) {
            File::copy(base_path('vendor/livewire/'.$source), public_path('flux/'.$target));
        }

        $this->info('Scripts Livewire et Flux publiés dans public/.');

        return self::SUCCESS;
    }
}
