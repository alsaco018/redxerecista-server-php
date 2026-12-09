<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use RedXerecista\Sports\Cache\CacheStore;
use RedXerecista\Sports\Config;
use RedXerecista\Sports\Http\Response;
use RedXerecista\Sports\Services\Media\IvooxFeed;
use RedXerecista\Sports\Services\Media\YouTubeAtomFeed;
use RedXerecista\Sports\Services\Media\YouTubeLiveStatus;
use RedXerecista\Sports\Services\Media\YouTubeShorts;
use RedXerecista\Sports\Services\Media\YouTubeUpcoming;
use RedXerecista\Sports\Services\Pipeline;

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH);
$path = is_string($path) ? rawurldecode($path) : '/';
$path = rtrim($path, '/') ?: '/';

if ($method === 'OPTIONS') {
  Response::corsPreflight();
  exit;
}

try {
  CacheStore::ensureDataDirs();

  if ($method === 'GET' && $path === '/health') {
    Response::json(200, [
      'ok' => true,
      'scraping' => Pipeline::isScrapeRunning(),
    ]);
    exit;
  }

  if ($method === 'GET' && $path === '/api/sports/metadata') {
    Response::json(200, CacheStore::getMetadata());
    exit;
  }

  if ($method === 'GET' && $path === '/api/sports/match-center') {
    $jornadaParam = $_GET['jornada'] ?? null;
    $jornada = null;
    if ($jornadaParam !== null && $jornadaParam !== '' && is_numeric($jornadaParam)) {
      $jornada = (int) $jornadaParam;
    }
    $data = CacheStore::getMatchCenter($jornada);
    if ($data === null) {
      Response::json(404, [
        'error' => 'cache_empty',
        'message' => 'No cached match data is available yet.',
      ]);
      exit;
    }
    Response::json(200, [
      'data' => $data,
      'metadata' => CacheStore::getMetadata(),
      'fromCache' => true,
    ]);
    exit;
  }

  if ($method === 'GET' && $path === '/api/sports/jornadas') {
    Response::json(200, [
      'jornadas' => CacheStore::listCachedJornadas(),
      'metadata' => CacheStore::getMetadata(),
    ]);
    exit;
  }

  if ($method === 'GET' && $path === '/api/sports/badges') {
    Response::json(200, ['badges' => CacheStore::getBadges()]);
    exit;
  }

  if ($method === 'GET' && str_starts_with($path, '/assets/badges/')) {
    $fileName = basename(substr($path, strlen('/assets/badges/')));
    $fullPath = Config::badgesDir() . '/' . $fileName;
    $realRoot = realpath(Config::badgesDir());
    $realFile = realpath($fullPath);
    if ($realRoot === false || $realFile === false || !str_starts_with($realFile, $realRoot)) {
      Response::asset('');
      exit;
    }
    Response::asset($realFile);
    exit;
  }

  if ($method === 'GET' && str_starts_with($path, '/assets/players/')) {
    $fileName = basename(substr($path, strlen('/assets/players/')));
    $fullPath = Config::playersDir() . '/' . $fileName;
    $realRoot = realpath(Config::playersDir());
    $realFile = realpath($fullPath);
    if ($realRoot === false || $realFile === false || !str_starts_with($realFile, $realRoot)) {
      Response::asset('');
      exit;
    }
    Response::asset($realFile);
    exit;
  }

  if ($method === 'GET' && $path === '/api/media/youtube-live') {
    $force = isset($_GET['force']) && (string) $_GET['force'] === '1';
    $payload = YouTubeLiveStatus::get($force);
    Response::json(200, $payload, 60);
    exit;
  }

  if ($method === 'GET' && $path === '/api/media/youtube-shorts') {
    $force = isset($_GET['force']) && (string) $_GET['force'] === '1';
    $payload = YouTubeShorts::get($force);
    Response::json(200, $payload, 3600);
    exit;
  }

  if ($method === 'GET' && $path === '/api/media/youtube-upcoming') {
    $force = isset($_GET['force']) && (string) $_GET['force'] === '1';
    $payload = YouTubeUpcoming::get($force);
    Response::json(200, $payload, 43200);
    exit;
  }

  if ($method === 'GET' && $path === '/api/media/youtube-feed') {
    $channel = isset($_GET['channel']) ? (string) $_GET['channel'] : 'rx';
    $force = isset($_GET['force']) && (string) $_GET['force'] === '1';
    try {
      $payload = YouTubeAtomFeed::get($channel, $force);
      Response::json(200, $payload, 3600);
    } catch (\InvalidArgumentException $error) {
      Response::json(400, ['error' => 'bad_channel', 'message' => $error->getMessage()]);
    } catch (\Throwable $error) {
      Response::json(502, ['error' => 'youtube_feed_failed', 'message' => $error->getMessage()]);
    }
    exit;
  }

  if ($method === 'GET' && $path === '/api/media/ivoox-feed') {
    $force = isset($_GET['force']) && (string) $_GET['force'] === '1';
    try {
      $payload = IvooxFeed::get($force);
      Response::json(200, $payload, 3600);
    } catch (\Throwable $error) {
      Response::json(502, ['error' => 'ivoox_feed_failed', 'message' => $error->getMessage()]);
    }
    exit;
  }

  if ($method === 'POST' && $path === '/api/sports/scrape') {
    $secret = Config::scrapeSecret();
    $provided = $_SERVER['HTTP_X_SPORTS_SCRAPE_TOKEN'] ?? '';
    if ($secret === '' || !hash_equals($secret, (string) $provided)) {
      Response::json(401, ['error' => 'unauthorized']);
      exit;
    }
    if (Pipeline::isScrapeRunning()) {
      Response::json(409, ['error' => 'scrape_in_progress']);
      exit;
    }
    try {
      $snapshot = Pipeline::run('api:manual');
      $centers = is_array($snapshot['centersByJornada'] ?? null) ? $snapshot['centersByJornada'] : [];
      Response::json(200, [
        'ok' => true,
        'metadata' => $snapshot['metadata'] ?? CacheStore::getMetadata(),
        'jornadas' => array_map('intval', array_keys($centers)),
      ]);
    } catch (\Throwable $error) {
      Response::json(502, [
        'ok' => false,
        'error' => $error->getMessage(),
        'metadata' => CacheStore::getMetadata(),
      ]);
    }
    exit;
  }

  Response::json(404, ['error' => 'not_found']);
} catch (\Throwable $error) {
  error_log('[sports-php] ' . $error->getMessage());
  Response::json(500, ['error' => 'internal_error']);
}
