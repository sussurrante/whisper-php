<?php

// A second downloader process for the concurrency test: php download_worker.php <cacheRoot> <endpoint> <id>
declare(strict_types=1);

use Sussurrante\Whisper\Whisper;

require __DIR__ . '/../../vendor/autoload.php';

$logger = new class {
    public function info(string $message): void
    {
        fwrite(STDOUT, "info: $message\n");
    }
};
Whisper::create(cacheRoot: $argv[1], hfEndpoint: $argv[2], logger: $logger)->models()->download($argv[3]);
fwrite(STDOUT, "done\n");
