#!/usr/bin/env php
<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use RedXerecista\Sports\Services\Streaks;

$finished = static function (
  int $jornada,
  int $homeScore,
  int $awayScore,
  bool $homeIsXerez = true,
): array {
  return [
    'jornada' => $jornada,
    'status' => 'finished',
    'homeName' => $homeIsXerez ? 'XEREZ DEPORTIVO F.C.' : 'RIVAL C.F.',
    'awayName' => $homeIsXerez ? 'RIVAL C.F.' : 'XEREZ DEPORTIVO F.C.',
    'homeScore' => $homeScore,
    'awayScore' => $awayScore,
    'kickoffAt' => null,
  ];
};

$assert = static function (bool $condition, string $message): void {
  if (!$condition) {
    throw new RuntimeException('Assertion failed: ' . $message);
  }
};

$wins = Streaks::computeXerezStreaks([
  $finished(1, 1, 0),
  $finished(2, 2, 1),
  $finished(3, 3, 0),
]);
$assert($wins['winStreak'] === 3, 'wins.winStreak');
$assert($wins['unbeatenStreak'] === 3, 'wins.unbeatenStreak');
$assert(is_string($wins['formLabel']) && str_contains($wins['formLabel'], '3 consecutive wins'), 'wins.formLabel');

$unbeaten = Streaks::computeXerezStreaks([
  $finished(1, 1, 0),
  $finished(2, 1, 1),
  $finished(3, 0, 0),
  $finished(4, 2, 2),
]);
$assert($unbeaten['winStreak'] === 0, 'unbeaten.winStreak');
$assert($unbeaten['unbeatenStreak'] === 4, 'unbeaten.unbeatenStreak');
$assert(is_string($unbeaten['formLabel']) && str_contains($unbeaten['formLabel'], '4 matches unbeaten'), 'unbeaten.formLabel');

$afterLoss = Streaks::computeXerezStreaks([
  $finished(1, 2, 0),
  $finished(2, 0, 1),
  $finished(3, 1, 0),
]);
$assert($afterLoss['winStreak'] === 1, 'afterLoss.winStreak');
$assert($afterLoss['unbeatenStreak'] === 1, 'afterLoss.unbeatenStreak');

$ignoreUnfinished = Streaks::computeXerezStreaks([
  $finished(1, 1, 0),
  $finished(2, 2, 0),
  [
    'jornada' => 3,
    'status' => 'scheduled',
    'homeName' => 'XEREZ DEPORTIVO F.C.',
    'awayName' => 'RIVAL C.F.',
    'homeScore' => null,
    'awayScore' => null,
    'kickoffAt' => null,
  ],
]);
$assert($ignoreUnfinished['winStreak'] === 2, 'ignoreUnfinished.winStreak');

$awayWin = Streaks::computeXerezStreaks([
  $finished(1, 0, 2, false),
  $finished(2, 1, 3, false),
]);
$assert($awayWin['winStreak'] === 2, 'awayWin.winStreak');

// Current season sample through J11: last loss in J5 → 6 unbeaten (J6–J11).
$season = Streaks::computeXerezStreaks([
  $finished(1, 0, 0),
  $finished(2, 2, 3, false),
  $finished(3, 1, 0),
  $finished(4, 2, 0, false),
  $finished(5, 1, 0, false),
  $finished(6, 2, 2),
  $finished(7, 1, 2, false),
  $finished(8, 3, 2),
  $finished(9, 0, 1, false),
  $finished(10, 1, 1),
  $finished(11, 0, 0, false),
]);
$assert($season['winStreak'] === 0, 'season.winStreak');
$assert($season['unbeatenStreak'] === 6, 'season.unbeatenStreak');
$assert($season['results'] === ['D', 'W', 'W', 'L', 'L', 'D', 'W', 'W', 'W', 'D', 'D'], 'season.results');

$lossEnds = Streaks::computeXerezStreaks([
  $finished(1, 1, 0),
  $finished(2, 2, 2),
  $finished(3, 0, 1),
  $finished(4, 3, 0),
]);
$assert($lossEnds['unbeatenStreak'] === 1, 'lossEnds.unbeatenStreak');
$assert($lossEnds['winStreak'] === 1, 'lossEnds.winStreak');

// Rival-only fixtures must never affect Xerez Deportivo FC streaks.
$ignoresRivals = Streaks::computeXerezStreaks([
  $finished(1, 1, 0),
  [
    'jornada' => 2,
    'status' => 'finished',
    'homeName' => 'CONIL C.F.',
    'awayName' => 'BOLLULLOS C.F.',
    'homeScore' => 5,
    'awayScore' => 0,
    'kickoffAt' => null,
  ],
  $finished(3, 2, 0),
]);
$assert($ignoresRivals['winStreak'] === 2, 'ignoresRivals.winStreak');
$assert($ignoresRivals['unbeatenStreak'] === 2, 'ignoresRivals.unbeatenStreak');
$assert($ignoresRivals['results'] === ['W', 'W'], 'ignoresRivals.results');

echo "streak tests passed\n";
