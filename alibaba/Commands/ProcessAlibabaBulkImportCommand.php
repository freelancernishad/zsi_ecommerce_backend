<?php

namespace Alibaba\Commands;

use Alibaba\Jobs\ProcessAlibabaBulkImportJob;
use Illuminate\Console\Command;

class ProcessAlibabaBulkImportCommand extends Command
{
    protected $signature = 'alibaba:process-bulk-import {batchId}';
    protected $description = 'Process an Alibaba bulk import batch';

    public function handle(): int
    {
        $batchId = (string) $this->argument('batchId');
        ProcessAlibabaBulkImportJob::dispatchSync($batchId);
        $this->info("Processed Alibaba bulk import batch: {$batchId}");
        return self::SUCCESS;
    }
}
