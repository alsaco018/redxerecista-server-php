#!/usr/bin/env php
<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use RedXerecista\Sports\Cache\CacheStore;
use RedXerecista\Sports\Services\Pipeline;

CacheStore::ensureDataDirs();

try {
  $snapshot = Pipeline::run('cli:scrape-once');
  $active = $snapshot['metadata']['activeJornada'] ?? null;
  $center = null;
  if ($active !== null) {
    $centers = $snapshot['centersByJornada'] ?? [];
    $center = is_array($centers) ? ($centers[(string) $active] ?? null) : null;
  }

  $scheduledJobs = [];
  foreach (($snapshot['postMatchJobs'] ?? []) as $job) {
    if (($job['status'] ?? '') === 'scheduled') {
      $scheduledJobs[] = $job;
    }
  }

  $featured = is_array($center) ? ($center['featured'] ?? null) : null;
  echo json_encode([
    'metadata' => $snapshot['metadata'] ?? null,
    'jornadas' => is_array($snapshot['centersByJornada'] ?? null) ? count($snapshot['centersByJornada']) : 0,
    'badges' => is_array($snapshot['badges'] ?? null) ? count($snapshot['badges']) : 0,
    'activeJornada' => $active,
    'featured' => is_array($featured) ? [
      'home' => $featured['home']['displayName'] ?? null,
      'away' => $featured['away']['displayName'] ?? null,
      'score' => $featured['scoreLabel'] ?? null,
      'status' => $featured['status'] ?? null,
      'kickoffAt' => $featured['kickoffAt'] ?? null,
    ] : null,
    'teamStats' => is_array($center) ? ($center['teamStats'] ?? null) : null,
    'postMatchJobs' => $scheduledJobs,
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} catch (\Throwable $error) {
  fwrite(STDERR, $error->getMessage() . "\n");
  exit(1);
}
