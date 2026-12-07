<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ReprocessStagingInteractionsCommand extends Command
{
    protected $signature = 'escall:reprocess-staging';

    protected $description = 'Reprocesa gestiones observadas en staging';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        return self::SUCCESS;
    }
}
