#!/usr/bin/env php
<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use RedXerecista\Sports\Services\PostMatchJobs;

$assert = static function (bool $condition, string $message): void {
  if (!$condition) {
    throw new RuntimeException('Assertion failed: ' . $message);
  }
};

$center = static function (string $status, ?string $scoreLabel): array {
  return [
    'featured' => [
      'id' => 'rfaf-17-team-e9690ac7ebf1-team-xerez-dfc',
      'jornada' => 17,
      'kickoffAt' => '2026-12-18T17:00:00',
      'status' => $status,
      'scoreLabel' => $scoreLabel,
      'home' => ['name' => 'CEUTA F.C.'],
      'away' => ['name' => 'XEREZ DEPORTIVO F.C.'],
    ],
  ];
};

$scheduled = [
  'matchId' => 'rfaf-17-team-e9690ac7ebf1-team-xerez-dfc',
  'jornada' => 17,
  'kickoffAt' => '2026-12-18T17:00:00',
  'runAt' => '2026-12-18T20:00:00.000Z',
  'status' => 'scheduled',
  'attempts' => 0,
  'lastError' => null,
];

$beforeDue = strtotime('2026-12-18T19:10:00.000Z');
$afterDue = strtotime('2026-12-18T20:05:00.000Z');
$assert($beforeDue !== false && $afterDue !== false, 'timestamps');

$keptScheduled = PostMatchJobs::syncFromCenters(
  [$scheduled],
  ['17' => $center('finished', '0 - 0')],
  ['now' => $beforeDue, 'scrapedNow' => true, 'beSoccerOk' => true],
);
$assert(($keptScheduled[0]['status'] ?? '') === 'scheduled', 'finished before runAt stays scheduled');

$completed = PostMatchJobs::syncFromCenters(
  [$scheduled],
  ['17' => $center('finished', '0 - 0')],
  ['now' => $afterDue, 'scrapedNow' => true, 'beSoccerOk' => true],
);
$assert(($completed[0]['status'] ?? '') === 'completed', 'post-match scrape with highlights completes');

$retryHighlights = PostMatchJobs::syncFromCenters(
  [$scheduled],
  ['17' => $center('finished', '0 - 0')],
  ['now' => $afterDue, 'scrapedNow' => true, 'beSoccerOk' => false],
);
$assert(($retryHighlights[0]['status'] ?? '') === 'scheduled', 'failed highlights keep the job scheduled');

$liveSeal = PostMatchJobs::syncFromCenters(
  [$scheduled],
  ['17' => $center('finished', '0 - 0')],
  ['now' => $beforeDue, 'scrapedNow' => false, 'beSoccerOk' => false],
);
$assert(($liveSeal[0]['status'] ?? '') === 'scheduled', 'live overlay must not complete the job');

$historical = $scheduled;
$historical['status'] = 'completed';
$keptCompleted = PostMatchJobs::syncFromCenters(
  [$historical],
  ['17' => $center('finished', '0 - 0')],
  ['now' => $afterDue, 'scrapedNow' => true, 'beSoccerOk' => true],
);
$assert(($keptCompleted[0]['status'] ?? '') === 'completed', 'historical completed jobs stay completed');

echo "post-match job assertions ok\n";
