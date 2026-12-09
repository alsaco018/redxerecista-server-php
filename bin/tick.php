#!/usr/bin/env php
<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use RedXerecista\Sports\Cache\CacheStore;
use RedXerecista\Sports\Services\CmpJornadaLive;
use RedXerecista\Sports\Services\PostMatchJobs;
use RedXerecista\Sports\Services\ScrapeScheduler;

CacheStore::ensureDataDirs();

try {
  // Scheduled full scrape (12h normal / 4h on Xerez match day).
  $scheduled = ScrapeScheduler::processIfDue();
  // Full post-match scrape first; CmpJornada can re-overlay live scores afterwards.
  PostMatchJobs::processDue();
  $cmp = CmpJornadaLive::processIfDue();
  echo json_encode([
    'ok' => true,
    'scheduledScrape' => $scheduled,
    'cmpJornada' => $cmp,
  ], JSON_UNESCAPED_SLASHES) . "\n";
} catch (\Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
