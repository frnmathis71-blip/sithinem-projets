<?php

namespace App\Console\Commands;

use App\Services\PersonalDataService;
use Illuminate\Console\Command;

class PurgePersonalData extends Command
{
    protected $signature = 'restaurant:purge-personal-data';

    protected $description = 'Anonymise customer details on old orders and erase inactive customer accounts, per the retention periods';

    public function handle(PersonalDataService $data): int
    {
        $result = $data->purge();
        $this->info("Commandes anonymisées : {$result['orders']}. Comptes inactifs effacés : {$result['accounts']}.");

        return self::SUCCESS;
    }
}
