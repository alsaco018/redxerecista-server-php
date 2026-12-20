<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Cache;

use RedXerecista\Sports\Config;
use RedXerecista\Sports\Services\Streaks;

final class CacheStore
{
  /** @var array<string, mixed>|null */
  private static ?array $memorySnapshot = null;

  public static function ensureDataDirs(): void
  {
    foreach ([Config::cacheDir(), Config::badgesDir(), Config::playersDir()] as $dir) {
      if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new \RuntimeException('Unable to create directory: ' . $dir);
      }
    }
  }

  /** @return array<string, mixed> */
  public static function emptyMetadata(): array
  {
    $competition = Config::competition();
    return [
      'cacheVersion' => Config::cacheVersion(),
      'lastSuccessfulAt' => null,
      'lastAttemptedAt' => null,
      'lastError' => null,
      'status' => 'idle',
      'sourceAvailability' => [
        'rfaf' => false,
        'laPreferente' => false,
        'beSoccer' => false,
      ],
      'competitionId' => $competition['competicion'],
      'activeJornada' => null,
      'dataFreshness' => 'empty',
    ];
  }

  /** @return array<string, mixed> */
  public static function emptyCmpJornadaTracking(): array
  {
    return [
      'completedJornadas' => [],
      'lastFetchAt' => null,
      'lastFetchJornada' => null,
    ];
  }

  /** @return array<string, mixed> */
  public static function emptySnapshot(): array
  {
    return [
      'metadata' => self::emptyMetadata(),
      'badges' => [],
      'centersByJornada' => [],
      'postMatchJobs' => [],
      'cmpJornada' => self::emptyCmpJornadaTracking(),
    ];
  }

  /** @return array<string, mixed> */
  public static function loadSnapshot(): array
  {
    if (self::$memorySnapshot !== null) {
      return self::$memorySnapshot;
    }

    self::ensureDataDirs();
    $file = Config::snapshotFile();
    if (!is_file($file)) {
      $empty = self::emptySnapshot();
      $empty['badges'] = BadgeCatalog::load();
      self::$memorySnapshot = $empty;
      return self::$memorySnapshot;
    }

    try {
      $raw = file_get_contents($file);
      if ($raw === false) {
        throw new \RuntimeException('Unable to read cache snapshot');
      }
      $parsed = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
      if (!is_array($parsed) || !isset($parsed['metadata'], $parsed['centersByJornada'])) {
        $empty = self::emptySnapshot();
        $empty['badges'] = BadgeCatalog::load();
        self::$memorySnapshot = $empty;
      } else {
        $badges = isset($parsed['badges']) && is_array($parsed['badges']) ? $parsed['badges'] : [];
        if ($badges === []) {
          $badges = BadgeCatalog::load();
        } else {
          $badges = BadgeCatalog::withPublicBase($badges);
        }
        self::$memorySnapshot = [
          'metadata' => array_merge(self::emptyMetadata(), is_array($parsed['metadata']) ? $parsed['metadata'] : []),
          'badges' => $badges,
          'centersByJornada' => is_array($parsed['centersByJornada']) ? $parsed['centersByJornada'] : [],
          'postMatchJobs' => isset($parsed['postMatchJobs']) && is_array($parsed['postMatchJobs']) ? $parsed['postMatchJobs'] : [],
          'cmpJornada' => isset($parsed['cmpJornada']) && is_array($parsed['cmpJornada'])
            ? array_merge(self::emptyCmpJornadaTracking(), $parsed['cmpJornada'])
            : self::emptyCmpJornadaTracking(),
        ];
      }
    } catch (\Throwable) {
      $empty = self::emptySnapshot();
      $empty['badges'] = BadgeCatalog::load();
      self::$memorySnapshot = $empty;
    }

    return self::$memorySnapshot;
  }

  /** @param array<string, mixed> $snapshot */
  public static function saveSnapshot(array $snapshot): void
  {
    self::ensureDataDirs();
    self::$memorySnapshot = $snapshot;
    $payload = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
      throw new \RuntimeException('Unable to encode cache snapshot');
    }
    $payload .= "\n";
    $tmp = Config::cacheDir() . '/sports-cache.tmp.json';
    if (file_put_contents($tmp, $payload, LOCK_EX) === false) {
      throw new \RuntimeException('Unable to write temporary cache snapshot');
    }
    if (!rename($tmp, Config::snapshotFile())) {
      @unlink($tmp);
      throw new \RuntimeException('Unable to atomically replace cache snapshot');
    }
  }

  /** @return array<string, mixed> */
  public static function getSnapshot(): array
  {
    return self::loadSnapshot();
  }

  private static function startOfMadridDay(\DateTimeImmutable $value): int
  {
    $tz = new \DateTimeZone(Config::timezone());
    $local = $value->setTimezone($tz);
    return (int) (new \DateTimeImmutable(
      $local->format('Y-m-d') . 'T00:00:00',
      new \DateTimeZone('UTC'),
    ))->format('U');
  }

  /**
   * @param array<string, mixed> $center
   * @param list<array{number?: int, date?: string, dateLabel?: string}> $jornadas
   */
  private static function featuredMatchDay(array $center, array $jornadas, int $jornada): ?int
  {
    $featured = is_array($center['featured'] ?? null) ? $center['featured'] : null;
    $kickoffAt = is_array($featured) && isset($featured['kickoffAt']) && is_string($featured['kickoffAt'])
      ? $featured['kickoffAt']
      : '';
    if ($kickoffAt !== '') {
      try {
        // kickoffAt is a Madrid wall-clock without offset.
        return self::startOfMadridDay(new \DateTimeImmutable($kickoffAt, new \DateTimeZone(Config::timezone())));
      } catch (\Exception) {
        // Fall through to jornada meta date.
      }
    }

    foreach ($jornadas as $meta) {
      if ((int) ($meta['number'] ?? 0) !== $jornada) {
        continue;
      }
      $date = isset($meta['date']) && is_string($meta['date']) ? $meta['date'] : '';
      if ($date === '') {
        return null;
      }
      try {
        return self::startOfMadridDay(new \DateTimeImmutable($date));
      } catch (\Exception) {
        return null;
      }
    }
    return null;
  }

  /**
   * Recompute the home-card jornada from cached centers.
   * After a finished Xerez match, advances to the next jornada once the Madrid
   * match day is over so the card shows the upcoming fixture during its week.
   *
   * @param array<string, mixed> $centers
   */
  public static function resolveActiveJornadaFromCenters(
    array $centers,
    ?\DateTimeImmutable $now = null,
  ): ?int {
    $nums = [];
    foreach (array_keys($centers) as $key) {
      if (is_numeric($key) && is_array($centers[$key] ?? null)) {
        $nums[] = (int) $key;
      }
    }
    sort($nums);
    if ($nums === []) {
      return null;
    }

    $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    $today = self::startOfMadridDay($now);
    $sample = $centers[(string) $nums[0]];
    $jornadas = is_array($sample['jornadas'] ?? null) ? $sample['jornadas'] : [];

    foreach ($nums as $jornada) {
      $center = $centers[(string) $jornada];
      if (!is_array($center)) {
        continue;
      }
      $featured = is_array($center['featured'] ?? null) ? $center['featured'] : null;
      $matchDay = self::featuredMatchDay($center, $jornadas, $jornada);
      $isFinished = is_array($featured)
        && ($featured['status'] ?? '') === 'finished'
        && !empty($featured['scoreLabel']);

      if ($matchDay === null) {
        // Undated future rounds: stay here if previous rounds are done.
        if (!$isFinished) {
          return $jornada;
        }
        continue;
      }

      if ($matchDay > $today) {
        return $jornada;
      }
      if ($matchDay === $today) {
        // Keep FINAL visible on match day; advance from the next Madrid day.
        return $jornada;
      }

      // Past match day: keep unfinished fixtures; skip finished ones.
      if (!$isFinished) {
        return $jornada;
      }
    }

    return $nums[count($nums) - 1];
  }

  /**
   * Persist a corrected activeJornada onto metadata + every center payload.
   *
   * @param array<string, mixed> $snapshot
   * @param array<string, mixed> $centers
   * @return array<string, mixed>
   */
  private static function persistActiveJornada(array $snapshot, array $centers, int $active): array
  {
    $metadata = is_array($snapshot['metadata'] ?? null)
      ? $snapshot['metadata']
      : self::emptyMetadata();
    $metadata['activeJornada'] = $active;

    foreach ($centers as $key => $center) {
      if (!is_array($center)) {
        continue;
      }
      $center['activeJornada'] = $active;
      $centers[$key] = $center;
    }

    $snapshot['metadata'] = $metadata;
    $snapshot['centersByJornada'] = $centers;
    self::saveSnapshot($snapshot);
    return $snapshot;
  }

  /**
   * Refresh win/unbeaten streaks + keyFact from finished featured results.
   * Persists only when values changed so live overlays stay accurate without a full scrape.
   *
   * @param array<string, mixed> $snapshot
   * @return array<string, mixed>
   */
  public static function refreshStreaksInSnapshot(array $snapshot): array
  {
    $centers = $snapshot['centersByJornada'] ?? null;
    if (!is_array($centers) || $centers === []) {
      return $snapshot;
    }

    $sampleKey = array_key_first($centers);
    $sample = is_string($sampleKey) || is_int($sampleKey) ? ($centers[$sampleKey] ?? null) : null;
    $beforeUnbeaten = is_array($sample)
      ? (int) (($sample['teamStats']['unbeatenStreak'] ?? -1))
      : -1;
    $beforeKeyFact = is_array($sample)
      ? (string) (($sample['featured']['keyFact'] ?? ''))
      : '';

    $applied = Streaks::applyToCenters($centers);
    $afterSample = $applied['centers'][$sampleKey] ?? null;
    $afterUnbeaten = is_array($afterSample)
      ? (int) (($afterSample['teamStats']['unbeatenStreak'] ?? -1))
      : -1;
    $afterKeyFact = is_array($afterSample)
      ? (string) (($afterSample['featured']['keyFact'] ?? ''))
      : '';

    $snapshot['centersByJornada'] = $applied['centers'];
    if ($beforeUnbeaten !== $afterUnbeaten || $beforeKeyFact !== $afterKeyFact) {
      self::saveSnapshot($snapshot);
    } else {
      self::$memorySnapshot = $snapshot;
    }

    return $snapshot;
  }

  /** @return array<string, mixed>|null */
  public static function getMatchCenter(?int $jornada = null): ?array
  {
    $snapshot = self::refreshStreaksInSnapshot(self::loadSnapshot());
    $centers = $snapshot['centersByJornada'];
    if (!is_array($centers)) {
      return null;
    }
    if ($jornada !== null) {
      $key = (string) $jornada;
      $center = isset($centers[$key]) && is_array($centers[$key]) ? $centers[$key] : null;
      if ($center === null) {
        return null;
      }
      $resolved = self::resolveActiveJornadaFromCenters($centers);
      if ($resolved !== null) {
        $center['activeJornada'] = $resolved;
      }
      return $center;
    }

    $resolved = self::resolveActiveJornadaFromCenters($centers);
    $stored = $snapshot['metadata']['activeJornada'] ?? null;
    $storedInt = is_numeric($stored) ? (int) $stored : null;

    if ($resolved !== null && $resolved !== $storedInt) {
      $snapshot = self::persistActiveJornada($snapshot, $centers, $resolved);
      $centers = $snapshot['centersByJornada'];
    }

    $active = $resolved ?? $storedInt;
    if ($active !== null) {
      $key = (string) $active;
      if (isset($centers[$key]) && is_array($centers[$key])) {
        $center = $centers[$key];
        $center['activeJornada'] = $active;
        return $center;
      }
    }

    $nums = [];
    foreach (array_keys($centers) as $key) {
      if (is_numeric($key)) {
        $nums[] = (int) $key;
      }
    }
    sort($nums);
    if ($nums === []) {
      return null;
    }
    $last = (string) $nums[count($nums) - 1];
    return isset($centers[$last]) && is_array($centers[$last]) ? $centers[$last] : null;
  }

  /** @return list<int> */
  public static function listCachedJornadas(): array
  {
    $snapshot = self::loadSnapshot();
    $centers = $snapshot['centersByJornada'] ?? [];
    if (!is_array($centers)) {
      return [];
    }
    $nums = [];
    foreach (array_keys($centers) as $key) {
      if (is_numeric($key)) {
        $nums[] = (int) $key;
      }
    }
    sort($nums);
    return $nums;
  }

  /** @return list<array<string, mixed>> */
  public static function getBadges(): array
  {
    $snapshot = self::loadSnapshot();
    $badges = $snapshot['badges'] ?? [];
    return is_array($badges) ? array_values($badges) : [];
  }

  /** @return array<string, mixed> */
  public static function getMetadata(): array
  {
    $snapshot = self::loadSnapshot();
    $centers = $snapshot['centersByJornada'] ?? [];
    if (is_array($centers) && $centers !== []) {
      $resolved = self::resolveActiveJornadaFromCenters($centers);
      $stored = $snapshot['metadata']['activeJornada'] ?? null;
      $storedInt = is_numeric($stored) ? (int) $stored : null;
      if ($resolved !== null && $resolved !== $storedInt) {
        $snapshot = self::persistActiveJornada($snapshot, $centers, $resolved);
      }
    }
    return is_array($snapshot['metadata'] ?? null) ? $snapshot['metadata'] : self::emptyMetadata();
  }

  /** @return list<array<string, mixed>> */
  public static function getPostMatchJobs(): array
  {
    $snapshot = self::loadSnapshot();
    $jobs = $snapshot['postMatchJobs'] ?? [];
    return is_array($jobs) ? array_values($jobs) : [];
  }

  /**
   * @param array{
   *   centersByJornada: array<string, mixed>,
   *   badges: list<array<string, mixed>>,
   *   metadata: array<string, mixed>,
   *   postMatchJobs: list<array<string, mixed>>,
   *   cmpJornada?: array<string, mixed>
   * } $options
   */
  public static function replaceCentersAtomic(array $options): void
  {
    if ($options['centersByJornada'] === []) {
      throw new \RuntimeException('Refusing to persist an empty match center payload');
    }
    $previous = self::loadSnapshot();
    self::saveSnapshot([
      'metadata' => $options['metadata'],
      'badges' => $options['badges'],
      'centersByJornada' => $options['centersByJornada'],
      'postMatchJobs' => $options['postMatchJobs'],
      'cmpJornada' => $options['cmpJornada']
        ?? (is_array($previous['cmpJornada'] ?? null)
          ? $previous['cmpJornada']
          : self::emptyCmpJornadaTracking()),
    ]);
  }

  /**
   * @param array<string, mixed> $patch
   * @return array<string, mixed>
   */
  public static function updateMetadata(array $patch): array
  {
    $snapshot = self::loadSnapshot();
    $metadata = is_array($snapshot['metadata'] ?? null) ? $snapshot['metadata'] : self::emptyMetadata();
    $snapshot['metadata'] = array_merge($metadata, $patch);
    self::saveSnapshot($snapshot);
    return $snapshot['metadata'];
  }

  /** @param list<array<string, mixed>> $jobs */
  public static function updatePostMatchJobs(array $jobs): void
  {
    $snapshot = self::loadSnapshot();
    $snapshot['postMatchJobs'] = $jobs;
    self::saveSnapshot($snapshot);
  }

  /** Force reload from disk (useful after another process writes). */
  public static function resetMemory(): void
  {
    self::$memorySnapshot = null;
  }
}
