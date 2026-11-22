<?php

/*
 * Scheduler runner for OVH shared hosting, where a scheduled task starts at most once an hour and is stopped
 * after 60 minutes. Declare this file in the OVH manager as an hourly task (PHP 8.4): for about 58 minutes it
 * runs "php artisan schedule:run" every minute (the sub-minute tasks repeat inside each run) and keeps a queue
 * worker alive for the push notifications. See docs/securite-et-publication.md.
 */

$root = dirname(__DIR__);
chdir($root);

$php = escapeshellarg(PHP_BINARY);
$artisan = escapeshellarg($root.'/artisan');
$deadline = time() + 58 * 60;

// One runner at a time. The next hourly run waits a few minutes for the previous one to finish instead of
// giving up, otherwise a late finish would leave a whole hour without scheduler.
$lock = fopen($root.'/storage/framework/ovh-cron.lock', 'c');
$waitUntil = time() + 240;
while (! flock($lock, LOCK_EX | LOCK_NB)) {
    if (time() >= $waitUntil) {
        fwrite(STDERR, "Another scheduler runner is still active.\n");
        exit(0);
    }
    sleep(5);
}

$worker = null;
while (time() < $deadline) {
    // Queue worker (push notifications): restarted if it stopped, never outliving this runner.
    if ($worker === null || ! proc_get_status($worker)['running']) {
        $maxTime = max(60, $deadline - time());
        $worker = proc_open("exec {$php} {$artisan} queue:work --sleep=3 --tries=3 --max-time={$maxTime}", [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    }

    $minute = intdiv(time(), 60);
    passthru("{$php} {$artisan} schedule:run --no-interaction");
    // schedule:run normally lasts until the end of the minute (tasks every 10 seconds); otherwise wait for the next one.
    while (intdiv(time(), 60) === $minute) {
        sleep(1);
    }
}

if (is_resource($worker)) {
    proc_terminate($worker);
    proc_close($worker);
}
flock($lock, LOCK_UN);
