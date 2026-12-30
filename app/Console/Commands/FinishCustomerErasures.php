<?php

namespace App\Console\Commands;

use App\Services\CustomerAccountErasure;
use Illuminate\Console\Command;

class FinishCustomerErasures extends Command
{
    protected $signature = 'accounts:finish-erasures';

    protected $description = 'Finish deleted customer accounts: retry files and remove ID once its safety report is closed';

    public function handle(CustomerAccountErasure $erasure): int
    {
        $result = $erasure->finishPending();
        $this->info("Finished: {$result['finished']}, still waiting: {$result['waiting']}");

        return self::SUCCESS;
    }
}
