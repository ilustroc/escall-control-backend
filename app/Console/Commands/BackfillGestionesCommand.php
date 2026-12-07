<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class BackfillGestionesCommand extends Command
{
    protected $signature = 'escall:backfill-gestiones';

    protected $description = 'Backfill de gestiones históricas';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        return self::SUCCESS;
    }
}
