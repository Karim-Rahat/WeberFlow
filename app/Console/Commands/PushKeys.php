<?php

namespace App\Console\Commands;

use App\Services\Push\WebPushSender;
use Illuminate\Console\Command;

/**
 * Creates the server's Web Push key pair and saves it in .env. Browsers subscribed with the old key
 * have to subscribe again after it changes, so an existing key is only replaced with --force.
 */
class PushKeys extends Command
{
    protected $signature = 'push:keys {--force : Replace the key that is already set}';

    protected $description = 'Create the Web Push (VAPID) key that browser notifications are signed with';

    public function handle(): int
    {
        $envPath = app()->environmentFilePath();
        $env = (string) file_get_contents($envPath);

        if (preg_match('/^VAPID_PRIVATE_KEY=.+$/m', $env) && ! $this->option('force')) {
            $this->components->info('A Web Push key is already set. Use --force to replace it; every browser will then need to turn notifications on again.');

            return self::SUCCESS;
        }

        $line = 'VAPID_PRIVATE_KEY='.WebPushSender::generatePrivateKey();
        $env = preg_match('/^VAPID_PRIVATE_KEY=.*$/m', $env)
            ? preg_replace('/^VAPID_PRIVATE_KEY=.*$/m', $line, $env)
            : rtrim($env)."\n\n".$line."\n";
        file_put_contents($envPath, $env);

        $this->components->info('Saved a new Web Push key in .env. Run `php artisan config:clear` if the configuration is cached.');

        return self::SUCCESS;
    }
}
