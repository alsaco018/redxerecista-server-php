<?php

declare(strict_types=1);

namespace RedXerecista\Sports;

final class Config
{
  private static string $rootDir = '';

  /** @var array<string, mixed> */
  private static array $values = [];

  public static function boot(string $rootDir): void
  {
    self::$rootDir = $rootDir;
    $local = [];
    $localFile = $rootDir . '/config.local.php';
    if (is_file($localFile)) {
      $loaded = require $localFile;
      if (is_array($loaded)) {
        $local = $loaded;
      }
    }

    $env = static function (string $key, ?string $default = null) use ($local): ?string {
      if (array_key_exists($key, $local) && $local[$key] !== null && $local[$key] !== '') {
        return (string) $local[$key];
      }
      $fromEnv = getenv($key);
      if ($fromEnv !== false && $fromEnv !== '') {
        return $fromEnv;
      }
      return $default;
    };

    $envInt = static function (string $key, int $fallback) use ($env): int {
      $raw = $env($key, null);
      if ($raw === null) {
        return $fallback;
      }
      $parsed = (int) $raw;
      return $parsed > 0 ? $parsed : $fallback;
    };

    self::$values = [
      'timezone' => $env('SPORTS_TIMEZONE', 'Europe/Madrid') ?? 'Europe/Madrid',
      'publicBaseUrl' => rtrim($env('SPORTS_PUBLIC_BASE_URL', 'https://sports.redxerecista.es') ?? '', '/'),
      /** Full calendar scrape cadence on non-match days. */
      'scrapeIntervalHours' => $envInt('SPORTS_SCRAPE_INTERVAL_HOURS', 12),
      /** Full calendar scrape cadence on Xerez match day. */
      'scrapeIntervalMatchdayHours' => $envInt('SPORTS_SCRAPE_INTERVAL_MATCHDAY_HOURS', 4),
      'matchDurationMinutes' => $envInt('SPORTS_MATCH_DURATION_MINUTES', 120),
      'postMatchDelayMinutes' => $envInt('SPORTS_POST_MATCH_DELAY_MINUTES', 120),
      'postMatchMaxRetries' => $envInt('SPORTS_POST_MATCH_MAX_RETRIES', 4),
      'postMatchRetryMinutes' => $envInt('SPORTS_POST_MATCH_RETRY_MINUTES', 30),
      'httpTimeoutMs' => $envInt('SPORTS_HTTP_TIMEOUT_MS', 25000),
      'httpRetries' => $envInt('SPORTS_HTTP_RETRIES', 3),
      /** Optional HTTP(S) proxy for outbound scrapes (useful when LPF blocks VPS IPs). */
      'httpProxy' => $env('SPORTS_HTTP_PROXY', null),
      'scrapeSecret' => $env('SPORTS_SCRAPE_SECRET', '') ?? '',
      'cacheVersion' => 1,
      'youtubeChannelId' => $env('YOUTUBE_CHANNEL_ID', 'UCi2IlvYLslcXVP8CsghOHMg') ?? 'UCi2IlvYLslcXVP8CsghOHMg',
      'youtubeLiveUrl' => $env('YOUTUBE_LIVE_URL', 'https://www.youtube.com/@RedXerecista/live')
        ?? 'https://www.youtube.com/@RedXerecista/live',
      'youtubeStreamsUrl' => $env('YOUTUBE_STREAMS_URL', 'https://www.youtube.com/@RedXerecista/streams')
        ?? 'https://www.youtube.com/@RedXerecista/streams',
      'youtubeShortsUrl' => $env('YOUTUBE_SHORTS_URL', 'https://www.youtube.com/@RedXerecista/shorts')
        ?? 'https://www.youtube.com/@RedXerecista/shorts',
      'youtubeChannelUrl' => $env('YOUTUBE_CHANNEL_URL', 'https://www.youtube.com/@RedXerecista/videos')
        ?? 'https://www.youtube.com/@RedXerecista/videos',
      'youtubeFeedUrl' => $env(
        'YOUTUBE_FEED_URL',
        'https://www.youtube.com/feeds/videos.xml?channel_id=UCi2IlvYLslcXVP8CsghOHMg',
      ) ?? 'https://www.youtube.com/feeds/videos.xml?channel_id=UCi2IlvYLslcXVP8CsghOHMg',
      'clubYoutubeFeedUrl' => $env(
        'CLUB_YOUTUBE_FEED_URL',
        'https://www.youtube.com/feeds/videos.xml?channel_id=UCUFUw3zB0yRMQGxSlXs5_ZA',
      ) ?? 'https://www.youtube.com/feeds/videos.xml?channel_id=UCUFUw3zB0yRMQGxSlXs5_ZA',
      'ivooxFeedUrl' => $env(
        'IVOOX_FEED_URL',
        'https://feeds.ivoox.com/feed_fg_f11690628_filtro_1.xml',
      ) ?? 'https://feeds.ivoox.com/feed_fg_f11690628_filtro_1.xml',
      'competition' => [
        'primaria' => $env('RFAF_COD_PRIMARIA', '1000120') ?? '1000120',
        'grupo' => $env('RFAF_COD_GRUPO', '48710554') ?? '48710554',
        'competicion' => $env('RFAF_COD_COMPETICION', '48465908') ?? '48465908',
        'temporada' => $env('RFAF_COD_TEMPORADA', '22') ?? '22',
        'label' => $env('RFAF_COMPETITION_LABEL', 'TERCERA FED. • GRUPO X') ?? 'TERCERA FED. • GRUPO X',
        'seasonShortLabel' => $env('RFAF_SEASON_SHORT', '26/27') ?? '26/27',
      ],
      'xerez' => [
        'displayName' => 'Xerez DFC',
        'officialName' => 'XEREZ DEPORTIVO F.C.',
        'defaultHomeVenue' => 'Chapín',
        'laPreferenteTeamUrl' => $env(
          'LPF_TEAM_URL',
          'https://www.lapreferente.com/E12717C26702-1/xerez-deportivo-fc',
        ) ?? 'https://www.lapreferente.com/E12717C26702-1/xerez-deportivo-fc',
        'laPreferenteCompetitionId' => $env('LPF_COMPETITION_ID', '26702') ?? '26702',
        'beSoccerSquadUrl' => $env(
          'BESOCCER_SQUAD_URL',
          'https://es.besoccer.com/equipo/plantilla/xerez-deportivo-f-c',
        ) ?? 'https://es.besoccer.com/equipo/plantilla/xerez-deportivo-f-c',
        'beSoccerTeamId' => $env('BESOCCER_TEAM_ID', '14111') ?? '14111',
        'beSoccerCompetitionId' => $env('BESOCCER_COMPETITION_ID', '2470') ?? '2470',
        'beSoccerSeason' => $env('BESOCCER_SEASON', '2027') ?? '2027',
        /** Reader prefix used when BeSoccer Fastly returns 403 from the VPS. */
        'beSoccerReaderBase' => $env('BESOCCER_READER_BASE', 'https://r.jina.ai/http://')
          ?? 'https://r.jina.ai/http://',
      ],
    ];
  }

  public static function rootDir(): string
  {
    return self::$rootDir;
  }

  public static function dataDir(): string
  {
    return self::$rootDir . '/data';
  }

  public static function cacheDir(): string
  {
    return self::dataDir() . '/cache';
  }

  public static function badgesDir(): string
  {
    return self::dataDir() . '/assets/badges';
  }

  public static function playersDir(): string
  {
    return self::dataDir() . '/assets/players';
  }

  public static function snapshotFile(): string
  {
    return self::cacheDir() . '/sports-cache.json';
  }

  public static function scrapeLockFile(): string
  {
    return self::cacheDir() . '/scrape.lock';
  }

  public static function timezone(): string
  {
    return (string) self::$values['timezone'];
  }

  public static function publicBaseUrl(): string
  {
    return (string) self::$values['publicBaseUrl'];
  }

  public static function scrapeIntervalHours(): int
  {
    return (int) self::$values['scrapeIntervalHours'];
  }

  public static function scrapeIntervalMatchdayHours(): int
  {
    return (int) self::$values['scrapeIntervalMatchdayHours'];
  }

  public static function matchDurationMinutes(): int
  {
    return (int) self::$values['matchDurationMinutes'];
  }

  public static function postMatchDelayMinutes(): int
  {
    return (int) self::$values['postMatchDelayMinutes'];
  }

  public static function postMatchMaxRetries(): int
  {
    return (int) self::$values['postMatchMaxRetries'];
  }

  public static function postMatchRetryMinutes(): int
  {
    return (int) self::$values['postMatchRetryMinutes'];
  }

  public static function httpTimeoutMs(): int
  {
    return (int) self::$values['httpTimeoutMs'];
  }

  public static function httpRetries(): int
  {
    return (int) self::$values['httpRetries'];
  }

  public static function httpProxy(): ?string
  {
    $proxy = self::$values['httpProxy'] ?? null;
    if (!is_string($proxy) || trim($proxy) === '') {
      return null;
    }
    return trim($proxy);
  }

  public static function scrapeSecret(): string
  {
    return (string) self::$values['scrapeSecret'];
  }

  public static function youtubeChannelId(): string
  {
    return (string) self::$values['youtubeChannelId'];
  }

  public static function youtubeLiveUrl(): string
  {
    return (string) self::$values['youtubeLiveUrl'];
  }

  public static function youtubeStreamsUrl(): string
  {
    return (string) self::$values['youtubeStreamsUrl'];
  }

  public static function youtubeShortsUrl(): string
  {
    return (string) self::$values['youtubeShortsUrl'];
  }

  public static function youtubeChannelUrl(): string
  {
    return (string) self::$values['youtubeChannelUrl'];
  }

  public static function youtubeFeedUrl(): string
  {
    return (string) self::$values['youtubeFeedUrl'];
  }

  public static function clubYoutubeFeedUrl(): string
  {
    return (string) self::$values['clubYoutubeFeedUrl'];
  }

  public static function ivooxFeedUrl(): string
  {
    return (string) self::$values['ivooxFeedUrl'];
  }

  public static function cacheVersion(): int
  {
    return (int) self::$values['cacheVersion'];
  }

  /** @return array{primaria: string, grupo: string, competicion: string, temporada: string, label: string, seasonShortLabel: string} */
  public static function competition(): array
  {
    /** @var array{primaria: string, grupo: string, competicion: string, temporada: string, label: string, seasonShortLabel: string} */
    return self::$values['competition'];
  }

  /**
   * @return array{
   *   displayName: string,
   *   officialName: string,
   *   defaultHomeVenue: string,
   *   laPreferenteTeamUrl: string,
   *   laPreferenteCompetitionId: string,
   *   beSoccerSquadUrl: string,
   *   beSoccerTeamId: string,
   *   beSoccerCompetitionId: string,
   *   beSoccerSeason: string,
   *   beSoccerReaderBase: string
   * }
   */
  public static function xerez(): array
  {
    /** @var array{
     *   displayName: string,
     *   officialName: string,
     *   defaultHomeVenue: string,
     *   laPreferenteTeamUrl: string,
     *   laPreferenteCompetitionId: string,
     *   beSoccerSquadUrl: string,
     *   beSoccerTeamId: string,
     *   beSoccerCompetitionId: string,
     *   beSoccerSeason: string,
     *   beSoccerReaderBase: string
     * } */
    return self::$values['xerez'];
  }

  public static function beSoccerSquadUrl(): string
  {
    return (string) self::xerez()['beSoccerSquadUrl'];
  }

  public static function beSoccerAjaxSquadUrl(): string
  {
    $x = self::xerez();
    return 'https://es.besoccer.com/ajax/teamSquad'
      . '?teamId=' . rawurlencode($x['beSoccerTeamId'])
      . '&competition=' . rawurlencode($x['beSoccerCompetitionId'])
      . '&season=' . rawurlencode($x['beSoccerSeason']);
  }

  public static function beSoccerReaderBase(): string
  {
    return (string) self::xerez()['beSoccerReaderBase'];
  }

  /**
   * True only for Xerez Deportivo FC (never other clubs that merely contain "Xerez").
   */
  public static function isXerezName(string $name): bool
  {
    return (bool) preg_match('/xerez\s*(?:deportivo|\.?d\.?f\.?c\.?)/i', $name);
  }

  /**
   * Full competition calendar. CodJornada selects which matchday's final scores
   * are authoritative on VisCalendario_Vis (past jornadas must use this page).
   */
  public static function rfafCalendarUrl(?int $jornada = null): string
  {
    $jor = $jornada ?? 1;
    $c = self::competition();
    return 'https://www.rfaf.es/pnfg/NPcd/NFG_VisCalendario_Vis'
      . '?cod_primaria=' . rawurlencode($c['primaria'])
      . '&codtemporada=' . rawurlencode($c['temporada'])
      . '&codcompeticion=' . rawurlencode($c['competicion'])
      . '&codgrupo=' . rawurlencode($c['grupo'])
      . '&CodJornada=' . $jor
      . '&CDetalle=1';
  }

  public static function rfafStandingsUrl(int $jornada): string
  {
    $c = self::competition();
    return 'https://www.rfaf.es/pnfg/NPcd/NFG_VisClasificacion'
      . '?cod_primaria=' . rawurlencode($c['primaria'])
      . '&codjornada=' . $jornada
      . '&codcompeticion=' . rawurlencode($c['competicion'])
      . '&codgrupo=' . rawurlencode($c['grupo'])
      . '&codjornada=' . $jornada;
  }

  /**
   * Official results board for a given matchday (deep-link target from the app).
   * Scraping past finals still uses VisCalendario_Vis; this URL is for UX links.
   */
  public static function rfafCmpJornadaUrl(int $jornada): string
  {
    $c = self::competition();
    return 'https://www.rfaf.es/pnfg/NPcd/NFG_CmpJornada'
      . '?cod_primaria=' . rawurlencode($c['primaria'])
      . '&CodTemporada=' . rawurlencode($c['temporada'])
      . '&CodGrupo=' . rawurlencode($c['grupo'])
      . '&CodCompeticion=' . rawurlencode($c['competicion'])
      . '&CodJornada=' . $jornada
      . '&Sch_Codigo_Delegacion='
      . '&Sch_Tipo_Juego=';
  }

}
