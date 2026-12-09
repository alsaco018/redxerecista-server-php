<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services;

use RedXerecista\Sports\Cache\CacheStore;
use RedXerecista\Sports\Cache\ScrapeLock;
use RedXerecista\Sports\Config;

/**
 * Decides when a full calendar scrape is due:
 * - every N hours normally (default 12h)
 * - every M hours on Xerez match day (default 4h)
 *
 * Intended to run from tick.php (minute cron) so a single crontab drives
 * live overlays + scheduled full scrapes.
 */
final class ScrapeScheduler
{
  /**
   * @return array{
   *   ran: bool,
   *   reason: string,
   *   matchDay: bool,
   *   intervalHours: int,
   *   lastSuccessfulAt: ?string,
   *   nextDueAt: ?string
   * }
   */
  public static function processIfDue(): array
  {
    CacheStore::resetMemory();
    $snapshot = CacheStore::getSnapshot();
    $matchDay = self::isXerezMatchDay($snapshot);
    $intervalHours = $matchDay
      ? Config::scrapeIntervalMatchdayHours()
      : Config::scrapeIntervalHours();

    $metadata = is_array($snapshot['metadata'] ?? null) ? $snapshot['metadata'] : [];
    $lastSuccessfulAt = isset($metadata['lastSuccessfulAt']) && is_string($metadata['lastSuccessfulAt'])
      ? $metadata['lastSuccessfulAt']
      : null;
    $lastAttemptedAt = isset($metadata['lastAttemptedAt']) && is_string($metadata['lastAttemptedAt'])
      ? $metadata['lastAttemptedAt']
      : null;

    $now = self::now();
    $dueCheck = self::evaluateDue(
      $lastSuccessfulAt,
      $lastAttemptedAt,
      $intervalHours,
      $now,
    );

    if (!$dueCheck['due']) {
      return [
        'ran' => false,
        'reason' => $dueCheck['reason'],
        'matchDay' => $matchDay,
        'intervalHours' => $intervalHours,
        'lastSuccessfulAt' => $lastSuccessfulAt,
        'nextDueAt' => $dueCheck['nextDueAt'],
      ];
    }

    if (ScrapeLock::isRunning()) {
      return [
        'ran' => false,
        'reason' => 'scrape_lock',
        'matchDay' => $matchDay,
        'intervalHours' => $intervalHours,
        'lastSuccessfulAt' => $lastSuccessfulAt,
        'nextDueAt' => $dueCheck['nextDueAt'],
      ];
    }

    try {
      Pipeline::run('cron:scheduled-' . ($matchDay ? 'matchday' : 'regular'));
      return [
        'ran' => true,
        'reason' => 'scraped',
        'matchDay' => $matchDay,
        'intervalHours' => $intervalHours,
        'lastSuccessfulAt' => gmdate('Y-m-d\TH:i:s.000\Z'),
        'nextDueAt' => self::addHoursIso($now, $intervalHours),
      ];
    } catch (\Throwable $error) {
      return [
        'ran' => false,
        'reason' => 'error:' . $error->getMessage(),
        'matchDay' => $matchDay,
        'intervalHours' => $intervalHours,
        'lastSuccessfulAt' => $lastSuccessfulAt,
        'nextDueAt' => $dueCheck['nextDueAt'],
      ];
    }
  }

  /**
   * True when the active featured Xerez match falls on today's Madrid calendar day,
   * or the featured match is currently live.
   *
   * Uses kickoffAt when present; otherwise jornadaDate (d/m/Y) from RFAF.
   *
   * @param array<string, mixed> $snapshot
   */
  public static function isXerezMatchDay(array $snapshot, ?\DateTimeImmutable $now = null): bool
  {
    $now = $now ?? self::now();
    $tz = new \DateTimeZone(Config::timezone());
    $today = $now->setTimezone($tz)->format('Y-m-d');

    $featured = self::featuredFromSnapshot($snapshot);
    if ($featured === null) {
      return false;
    }

    $status = isset($featured['status']) ? (string) $featured['status'] : '';
    if ($status === 'live') {
      return true;
    }

    $matchDay = self::matchCalendarDay($featured, $tz);
    return $matchDay !== null && $matchDay === $today;
  }

  /**
   * @param array<string, mixed> $featured
   */
  private static function matchCalendarDay(array $featured, \DateTimeZone $tz): ?string
  {
    $kickoffAt = isset($featured['kickoffAt']) ? (string) $featured['kickoffAt'] : '';
    if ($kickoffAt !== '') {
      try {
        return (new \DateTimeImmutable($kickoffAt))->setTimezone($tz)->format('Y-m-d');
      } catch (\Exception) {
        // Fall through to jornadaDate.
      }
    }

    $jornadaDate = isset($featured['jornadaDate']) ? trim((string) $featured['jornadaDate']) : '';
    if ($jornadaDate === '') {
      return null;
    }

    $parsed = \DateTimeImmutable::createFromFormat('!d/m/Y', $jornadaDate, $tz);
    if ($parsed === false) {
      return null;
    }

    return $parsed->format('Y-m-d');
  }

  /**
   * @param array<string, mixed> $snapshot
   * @return array<string, mixed>|null
   */
  private static function featuredFromSnapshot(array $snapshot): ?array
  {
    $metadata = is_array($snapshot['metadata'] ?? null) ? $snapshot['metadata'] : [];
    $active = $metadata['activeJornada'] ?? null;
    if (!is_numeric($active)) {
      return null;
    }

    $centers = is_array($snapshot['centersByJornada'] ?? null) ? $snapshot['centersByJornada'] : [];
    $center = $centers[(string) ((int) $active)] ?? null;
    if (!is_array($center)) {
      return null;
    }

    $featured = $center['featured'] ?? null;
    return is_array($featured) ? $featured : null;
  }

  /**
   * @return array{due: bool, reason: string, nextDueAt: ?string}
   */
  private static function evaluateDue(
    ?string $lastSuccessfulAt,
    ?string $lastAttemptedAt,
    int $intervalHours,
    \DateTimeImmutable $now,
  ): array {
    if ($lastSuccessfulAt === null || $lastSuccessfulAt === '') {
      return [
        'due' => true,
        'reason' => 'no_successful_scrape',
        'nextDueAt' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z'),
      ];
    }

    try {
      $lastSuccess = new \DateTimeImmutable($lastSuccessfulAt);
    } catch (\Exception) {
      return [
        'due' => true,
        'reason' => 'invalid_last_success',
        'nextDueAt' => null,
      ];
    }

    $nextDue = $lastSuccess->modify('+' . $intervalHours . ' hours');
    $nextDueAt = $nextDue->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z');

    // Avoid hammering sources after a recent failed attempt.
    if ($lastAttemptedAt !== null && $lastAttemptedAt !== '') {
      try {
        $lastAttempt = new \DateTimeImmutable($lastAttemptedAt);
        $minRetry = $lastAttempt->modify('+15 minutes');
        if ($now < $minRetry && $lastAttempt > $lastSuccess) {
          return [
            'due' => false,
            'reason' => 'recent_failed_attempt',
            'nextDueAt' => $minRetry->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z'),
          ];
        }
      } catch (\Exception) {
        // Ignore bad attempt timestamps.
      }
    }

    if ($now >= $nextDue) {
      return [
        'due' => true,
        'reason' => 'interval_elapsed',
        'nextDueAt' => $nextDueAt,
      ];
    }

    return [
      'due' => false,
      'reason' => 'not_due',
      'nextDueAt' => $nextDueAt,
    ];
  }

  private static function now(): \DateTimeImmutable
  {
    return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
  }

  private static function addHoursIso(\DateTimeImmutable $from, int $hours): string
  {
    return $from
      ->modify('+' . $hours . ' hours')
      ->setTimezone(new \DateTimeZone('UTC'))
      ->format('Y-m-d\TH:i:s.000\Z');
  }
}
