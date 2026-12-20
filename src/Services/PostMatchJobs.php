<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services;

use RedXerecista\Sports\Cache\CacheStore;
use RedXerecista\Sports\Cache\ScrapeLock;
use RedXerecista\Sports\Config;

final class PostMatchJobs
{
  /**
   * Convert a Europe/Madrid wall-clock ISO (without offset) into a UTC DateTime.
   */
  public static function madridWallTimeToUtc(string $wallIso): \DateTimeImmutable
  {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?/', $wallIso, $match)) {
      return new \DateTimeImmutable($wallIso);
    }

    $local = sprintf(
      '%s-%s-%s %s:%s:%s',
      $match[1],
      $match[2],
      $match[3],
      $match[4],
      $match[5],
      $match[6] ?? '00',
    );

    try {
      $dt = new \DateTimeImmutable($local, new \DateTimeZone(Config::timezone()));
      return $dt->setTimezone(new \DateTimeZone('UTC'));
    } catch (\Exception) {
      return new \DateTimeImmutable($wallIso . '+01:00');
    }
  }

  public static function computePostMatchRunAt(string $kickoffAtWall): \DateTimeImmutable
  {
    $kickoffUtc = self::madridWallTimeToUtc($kickoffAtWall);
    $delaySeconds = (Config::matchDurationMinutes() + Config::postMatchDelayMinutes()) * 60;
    return $kickoffUtc->modify('+' . $delaySeconds . ' seconds');
  }

  /**
   * Keep a post-match scrape pending after the final score so BeSoccer highlights
   * can catch up. Completing the job as soon as RFAF has a result skipped that refresh.
   *
   * @param list<array<string, mixed>> $previous
   * @param array<string, array<string, mixed>> $centersByJornada
   * @param array{now?: int, scrapedNow?: bool, beSoccerOk?: bool} $options
   * @return list<array<string, mixed>>
   */
  public static function syncFromCenters(
    array $previous,
    array $centersByJornada,
    array $options = [],
  ): array {
    $previousById = [];
    foreach ($previous as $job) {
      $previousById[(string) $job['matchId']] = $job;
    }

    $now = isset($options['now']) ? (int) $options['now'] : time();
    $scrapedNow = (bool) ($options['scrapedNow'] ?? false);
    $beSoccerOk = (bool) ($options['beSoccerOk'] ?? false);

    $next = [];
    $seen = [];

    foreach ($centersByJornada as $center) {
      if (!is_array($center) || !isset($center['featured']) || !is_array($center['featured'])) {
        continue;
      }
      $featured = $center['featured'];
      $homeName = (string) ($featured['home']['name'] ?? '');
      $awayName = (string) ($featured['away']['name'] ?? '');
      $isXerez = Config::isXerezName($homeName) || Config::isXerezName($awayName);
      $kickoffAt = isset($featured['kickoffAt']) ? (string) $featured['kickoffAt'] : '';
      if (!$isXerez || $kickoffAt === '') {
        continue;
      }

      $matchId = (string) $featured['id'];
      $seen[$matchId] = true;
      $existing = $previousById[$matchId] ?? null;
      $status = (string) ($featured['status'] ?? 'unknown');
      $runAt = is_array($existing) && isset($existing['runAt']) && (string) $existing['runAt'] !== ''
        ? (string) $existing['runAt']
        : self::computePostMatchRunAt($kickoffAt)->format('Y-m-d\TH:i:s.000\Z');

      if ($status === 'postponed' || $status === 'cancelled') {
        $next[] = [
          'matchId' => $matchId,
          'jornada' => (int) $featured['jornada'],
          'kickoffAt' => $kickoffAt,
          'runAt' => $runAt,
          'status' => 'cancelled',
          'attempts' => (int) ($existing['attempts'] ?? 0),
          'lastError' => null,
        ];
        continue;
      }

      $existingStatus = is_array($existing) ? (string) ($existing['status'] ?? '') : '';
      if ($existingStatus === 'completed' || $existingStatus === 'failed') {
        $next[] = [
          'matchId' => $matchId,
          'jornada' => (int) $featured['jornada'],
          'kickoffAt' => $kickoffAt,
          'runAt' => $runAt,
          'status' => $existingStatus,
          'attempts' => (int) ($existing['attempts'] ?? 0),
          'lastError' => $existing['lastError'] ?? null,
        ];
        continue;
      }

      $finished = $status === 'finished' && !empty($featured['scoreLabel']);
      $runAtTs = strtotime($runAt);
      $due = $runAtTs !== false && $runAtTs <= $now;
      if ($finished && $due && $scrapedNow && $beSoccerOk) {
        $next[] = [
          'matchId' => $matchId,
          'jornada' => (int) $featured['jornada'],
          'kickoffAt' => $kickoffAt,
          'runAt' => $runAt,
          'status' => 'completed',
          'attempts' => (int) ($existing['attempts'] ?? 0),
          'lastError' => null,
        ];
        continue;
      }

      if (
        $existing !== null
        && $existingStatus === 'scheduled'
        && ($existing['kickoffAt'] ?? '') === $kickoffAt
        && !$finished
      ) {
        $next[] = $existing;
        continue;
      }

      $next[] = [
        'matchId' => $matchId,
        'jornada' => (int) $featured['jornada'],
        'kickoffAt' => $kickoffAt,
        'runAt' => $runAt,
        'status' => 'scheduled',
        'attempts' => (int) ($existing['attempts'] ?? 0),
        'lastError' => $existing['lastError'] ?? null,
      ];
    }

    foreach ($previous as $job) {
      if (!isset($seen[(string) $job['matchId']])) {
        $next[] = $job;
      }
    }

    return $next;
  }

  /**
   * @param array<string, mixed> $snapshot
   */
  public static function snapshotHasFreshHighlights(array $snapshot): bool
  {
    $metadata = is_array($snapshot['metadata'] ?? null) ? $snapshot['metadata'] : [];
    $availability = is_array($metadata['sourceAvailability'] ?? null)
      ? $metadata['sourceAvailability']
      : [];
    if (array_key_exists('beSoccer', $availability)) {
      return (bool) $availability['beSoccer'];
    }

    $centers = is_array($snapshot['centersByJornada'] ?? null) ? $snapshot['centersByJornada'] : [];
    foreach ($centers as $center) {
      if (!is_array($center)) {
        continue;
      }
      $players = $center['teamStats']['featuredPlayers'] ?? null;
      return is_array($players) && $players !== [];
    }

    return false;
  }

  public static function processDue(): void
  {
    if (ScrapeLock::isRunning()) {
      return;
    }

    CacheStore::resetMemory();
    $snapshot = CacheStore::getSnapshot();
    $jobs = is_array($snapshot['postMatchJobs'] ?? null) ? $snapshot['postMatchJobs'] : [];
    $now = time();
    $due = [];
    foreach ($jobs as $job) {
      if (($job['status'] ?? '') !== 'scheduled') {
        continue;
      }
      $runAt = strtotime((string) ($job['runAt'] ?? ''));
      if ($runAt === false || $runAt > $now) {
        continue;
      }
      if ((int) ($job['attempts'] ?? 0) >= Config::postMatchMaxRetries()) {
        continue;
      }
      $due[] = $job;
    }

    if ($due === []) {
      return;
    }

    $job = $due[0];
    $updatedJobs = [];
    foreach ($jobs as $entry) {
      if (($entry['matchId'] ?? '') === ($job['matchId'] ?? '')) {
        $entry['status'] = 'running';
        $entry['attempts'] = (int) ($entry['attempts'] ?? 0) + 1;
      }
      $updatedJobs[] = $entry;
    }
    CacheStore::updatePostMatchJobs($updatedJobs);

    try {
      Pipeline::run('post-match:' . $job['matchId']);
      CacheStore::resetMemory();
      $after = CacheStore::getSnapshot();
      $center = $after['centersByJornada'][(string) $job['jornada']] ?? null;
      $featured = is_array($center) ? ($center['featured'] ?? null) : null;
      $scoreReady = is_array($featured)
        && ($featured['id'] ?? null) === ($job['matchId'] ?? null)
        && ($featured['status'] ?? '') === 'finished'
        && !empty($featured['scoreLabel']);
      $completed = $scoreReady && self::snapshotHasFreshHighlights($after);

      $finalJobs = [];
      foreach (CacheStore::getPostMatchJobs() as $entry) {
        if (($entry['matchId'] ?? '') !== ($job['matchId'] ?? '')) {
          $finalJobs[] = $entry;
          continue;
        }
        if ($completed) {
          $entry['status'] = 'completed';
          $entry['lastError'] = null;
          $finalJobs[] = $entry;
          continue;
        }
        if ((int) ($entry['attempts'] ?? 0) >= Config::postMatchMaxRetries()) {
          $entry['status'] = 'failed';
          $entry['lastError'] = $scoreReady
            ? 'Max post-match retries reached without fresh highlights'
            : 'Max post-match retries reached without a final score';
          $finalJobs[] = $entry;
          continue;
        }
        $retryAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
          ->modify('+' . Config::postMatchRetryMinutes() . ' minutes');
        $entry['status'] = 'scheduled';
        $entry['runAt'] = $retryAt->format('Y-m-d\TH:i:s.000\Z');
        $entry['lastError'] = $scoreReady
          ? 'Highlights still unavailable; retry scheduled'
          : 'Score still unavailable; retry scheduled';
        $finalJobs[] = $entry;
      }
      CacheStore::updatePostMatchJobs($finalJobs);
    } catch (\Throwable $error) {
      $message = $error->getMessage();
      $finalJobs = [];
      foreach (CacheStore::getPostMatchJobs() as $entry) {
        if (($entry['matchId'] ?? '') !== ($job['matchId'] ?? '')) {
          $finalJobs[] = $entry;
          continue;
        }
        if ((int) ($entry['attempts'] ?? 0) >= Config::postMatchMaxRetries()) {
          $entry['status'] = 'failed';
          $entry['lastError'] = $message;
          $finalJobs[] = $entry;
          continue;
        }
        $retryAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
          ->modify('+' . Config::postMatchRetryMinutes() . ' minutes');
        $entry['status'] = 'scheduled';
        $entry['runAt'] = $retryAt->format('Y-m-d\TH:i:s.000\Z');
        $entry['lastError'] = $message;
        $finalJobs[] = $entry;
      }
      CacheStore::updatePostMatchJobs($finalJobs);
    }
  }
}
