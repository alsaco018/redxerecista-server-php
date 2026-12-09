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
   * @param list<array<string, mixed>> $previous
   * @param array<string, array<string, mixed>> $centersByJornada
   * @return list<array<string, mixed>>
   */
  public static function syncFromCenters(array $previous, array $centersByJornada): array
  {
    $previousById = [];
    foreach ($previous as $job) {
      $previousById[(string) $job['matchId']] = $job;
    }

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

      if ($status === 'postponed' || $status === 'cancelled') {
        $next[] = [
          'matchId' => $matchId,
          'jornada' => (int) $featured['jornada'],
          'kickoffAt' => $kickoffAt,
          'runAt' => $existing['runAt'] ?? self::computePostMatchRunAt($kickoffAt)->format('Y-m-d\TH:i:s.000\Z'),
          'status' => 'cancelled',
          'attempts' => (int) ($existing['attempts'] ?? 0),
          'lastError' => null,
        ];
        continue;
      }

      if ($status === 'finished' && !empty($featured['scoreLabel'])) {
        $next[] = [
          'matchId' => $matchId,
          'jornada' => (int) $featured['jornada'],
          'kickoffAt' => $kickoffAt,
          'runAt' => $existing['runAt'] ?? self::computePostMatchRunAt($kickoffAt)->format('Y-m-d\TH:i:s.000\Z'),
          'status' => 'completed',
          'attempts' => (int) ($existing['attempts'] ?? 0),
          'lastError' => null,
        ];
        continue;
      }

      $runAt = self::computePostMatchRunAt($kickoffAt)->format('Y-m-d\TH:i:s.000\Z');
      if (
        $existing !== null
        && ($existing['status'] ?? '') === 'scheduled'
        && ($existing['kickoffAt'] ?? '') === $kickoffAt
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
        'lastError' => null,
      ];
    }

    foreach ($previous as $job) {
      if (!isset($seen[(string) $job['matchId']])) {
        $next[] = $job;
      }
    }

    return $next;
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
      $completed = is_array($featured)
        && ($featured['id'] ?? null) === ($job['matchId'] ?? null)
        && ($featured['status'] ?? '') === 'finished'
        && !empty($featured['scoreLabel']);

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
          $entry['lastError'] = 'Max post-match retries reached without a final score';
          $finalJobs[] = $entry;
          continue;
        }
        $retryAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
          ->modify('+' . Config::postMatchRetryMinutes() . ' minutes');
        $entry['status'] = 'scheduled';
        $entry['runAt'] = $retryAt->format('Y-m-d\TH:i:s.000\Z');
        $entry['lastError'] = 'Score still unavailable; retry scheduled';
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
