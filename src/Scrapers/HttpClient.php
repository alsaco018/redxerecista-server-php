<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Scrapers;

use RedXerecista\Sports\Config;

final class HttpClient
{
  private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

  private static ?string $rfafJsession = null;

  private static ?string $lpfCookieFile = null;

  /**
   * @param array<string, string> $headers
   */
  public static function fetchBuffer(string $url, array $headers = []): string
  {
    $lastError = null;
    $retries = Config::httpRetries();

    for ($attempt = 1; $attempt <= $retries; $attempt += 1) {
      try {
        return self::requestRaw($url, $headers, true)['body'];
      } catch (\Throwable $error) {
        $lastError = $error;
        if ($attempt < $retries) {
          usleep(400 * $attempt * 1000);
        }
      }
    }

    throw $lastError instanceof \Throwable
      ? $lastError
      : new \RuntimeException('Failed to fetch ' . $url);
  }

  /**
   * RFAF requires a valid JSESSIONID cookie. The session is reused across
   * requests in the same process to avoid rate-limit / cookie churn.
   */
  public static function fetchRfafHtml(string $url): string
  {
    $lastError = null;
    $retries = Config::httpRetries();

    for ($attempt = 1; $attempt <= $retries; $attempt += 1) {
      try {
        if (self::$rfafJsession === null) {
          self::$rfafJsession = self::bootstrapRfafSession($url);
        }

        $response = self::requestRaw(
          $url,
          [
            'Cookie' => self::$rfafJsession,
            'Referer' => 'https://www.rfaf.es/',
            'Accept' => 'text/html,application/xhtml+xml',
          ],
          true,
          true,
        );

        $html = mb_convert_encoding($response['body'], 'UTF-8', 'ISO-8859-1');
        if (strlen($html) < 1000 || preg_match('/No se ha aceptado el cookie/i', $html)) {
          self::$rfafJsession = null;
          throw new \RuntimeException('RFAF returned an empty or cookie-blocked page');
        }
        return $html;
      } catch (\Throwable $error) {
        $lastError = $error;
        self::$rfafJsession = null;
        if ($attempt < $retries) {
          usleep(700 * $attempt * 1000);
        }
      }
    }

    throw $lastError instanceof \Throwable
      ? $lastError
      : new \RuntimeException('Failed to fetch RFAF page ' . $url);
  }

  public static function resetRfafSession(): void
  {
    self::$rfafJsession = null;
  }

  private static function bootstrapRfafSession(string $url): string
  {
    $bootstrap = self::requestRaw(
      $url,
      [
        'Referer' => 'https://www.google.com/',
        'Accept' => 'text/html,application/xhtml+xml',
      ],
      false,
      false,
    );

    $jsession = self::extractJsessionId($bootstrap['headers']);
    if ($jsession === null) {
      throw new \RuntimeException('RFAF did not return a JSESSIONID cookie');
    }
    return $jsession;
  }

  /**
   * Browser-like headers for La Preferente (WAF often blocks bare clients / VPS IPs).
   *
   * @return array<string, string>
   */
  private static function laPreferenteBrowserHeaders(string $referer = 'https://www.lapreferente.com/'): array
  {
    return [
      'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
      'Accept-Language' => 'es-ES,es;q=0.9,en;q=0.8',
      'Cache-Control' => 'no-cache',
      'Pragma' => 'no-cache',
      'Referer' => $referer,
      'Sec-Ch-Ua' => '"Google Chrome";v="131", "Chromium";v="131", "Not_A Brand";v="24"',
      'Sec-Ch-Ua-Mobile' => '?0',
      'Sec-Ch-Ua-Platform' => '"Windows"',
      'Sec-Fetch-Dest' => 'document',
      'Sec-Fetch-Mode' => 'navigate',
      'Sec-Fetch-Site' => 'same-origin',
      'Sec-Fetch-User' => '?1',
      'Upgrade-Insecure-Requests' => '1',
    ];
  }

  private static function laPreferenteCookieFile(): string
  {
    if (self::$lpfCookieFile !== null) {
      return self::$lpfCookieFile;
    }

    $dir = Config::cacheDir();
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
      throw new \RuntimeException('Unable to create cache dir for LPF cookies');
    }

    self::$lpfCookieFile = $dir . '/lpf-cookies.txt';
    return self::$lpfCookieFile;
  }

  /**
   * Warm homepage cookies, then fetch the team page with a shared cookie jar.
   */
  public static function fetchLaPreferenteHtml(string $url): string
  {
    $cookieFile = self::laPreferenteCookieFile();
    $proxy = Config::httpProxy();

    // Soft bootstrap: ignore non-2xx on homepage (some WAFs challenge first hit).
    try {
      self::requestRaw(
        'https://www.lapreferente.com/',
        self::laPreferenteBrowserHeaders('https://www.google.com/'),
        false,
        true,
        $cookieFile,
        $proxy,
      );
    } catch (\Throwable) {
      // Continue; team page may still succeed with jar + headers.
    }

    $lastError = null;
    $retries = Config::httpRetries();
    for ($attempt = 1; $attempt <= $retries; $attempt += 1) {
      try {
        $response = self::requestRaw(
          $url,
          self::laPreferenteBrowserHeaders('https://www.lapreferente.com/'),
          true,
          true,
          $cookieFile,
          $proxy,
        );
        $html = mb_convert_encoding($response['body'], 'UTF-8', 'ISO-8859-1');
        if (strlen($html) < 500 || !preg_match('/lapreferente/i', $html)) {
          throw new \RuntimeException('La Preferente returned an unexpected HTML payload');
        }
        return $html;
      } catch (\Throwable $error) {
        $lastError = $error;
        if ($attempt < $retries) {
          usleep(600 * $attempt * 1000);
        }
      }
    }

    throw $lastError instanceof \Throwable
      ? $lastError
      : new \RuntimeException('Failed to fetch La Preferente page ' . $url);
  }

  private static function beSoccerCookieFile(): string
  {
    $dir = Config::cacheDir();
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
      throw new \RuntimeException('Unable to create cache dir for BeSoccer cookies');
    }
    return $dir . '/besoccer-cookies.txt';
  }

  /**
   * @return array<string, string>
   */
  private static function beSoccerBrowserHeaders(string $referer = 'https://es.besoccer.com/'): array
  {
    return [
      'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
      'Accept-Language' => 'es-ES,es;q=0.9,en;q=0.8',
      'Cache-Control' => 'no-cache',
      'Pragma' => 'no-cache',
      'Referer' => $referer,
      'Sec-Ch-Ua' => '"Google Chrome";v="131", "Chromium";v="131", "Not_A Brand";v="24"',
      'Sec-Ch-Ua-Mobile' => '?0',
      'Sec-Ch-Ua-Platform' => '"Windows"',
      'Sec-Fetch-Dest' => 'document',
      'Sec-Fetch-Mode' => 'navigate',
      'Sec-Fetch-Site' => 'same-origin',
      'Sec-Fetch-User' => '?1',
      'Upgrade-Insecure-Requests' => '1',
    ];
  }

  /**
   * Direct BeSoccer fetch (often 403 on VPS/Fastly). Uses cookie jar + optional proxy.
   */
  public static function fetchBeSoccerHtml(string $url): string
  {
    $lastError = null;
    $retries = Config::httpRetries();
    $cookieFile = self::beSoccerCookieFile();
    $proxy = Config::httpProxy();

    try {
      self::requestRaw(
        'https://es.besoccer.com/',
        self::beSoccerBrowserHeaders('https://www.google.com/'),
        false,
        true,
        $cookieFile,
        $proxy,
      );
    } catch (\Throwable) {
      // Soft bootstrap.
    }

    for ($attempt = 1; $attempt <= $retries; $attempt += 1) {
      try {
        $response = self::requestRaw(
          $url,
          self::beSoccerBrowserHeaders('https://es.besoccer.com/'),
          true,
          true,
          $cookieFile,
          $proxy,
        );
        $html = $response['body'];
        if (strlen($html) < 2000 || !preg_match('/team-squad|besoccer|Jugadores|players_featured/i', $html)) {
          throw new \RuntimeException('BeSoccer returned an unexpected HTML payload');
        }
        return $html;
      } catch (\Throwable $error) {
        $lastError = $error;
        if ($attempt < $retries) {
          usleep(600 * $attempt * 1000);
        }
      }
    }

    throw $lastError instanceof \Throwable
      ? $lastError
      : new \RuntimeException('Failed to fetch BeSoccer page ' . $url);
  }

  /**
   * Fetch a BeSoccer URL through the configured reader gateway (bypasses Fastly 403).
   * Prefer http:// target URLs inside the reader prefix.
   */
  public static function fetchBeSoccerViaReader(
    string $targetUrl,
    string $returnFormat = 'markdown',
  ): string {
    $base = Config::beSoccerReaderBase();
    if ($base === '') {
      throw new \RuntimeException('BeSoccer reader base is empty');
    }

    $hostAndPath = preg_replace('#^https?://#i', '', $targetUrl) ?? $targetUrl;
    $readerUrl = $base . ltrim($hostAndPath, '/');

    $lastError = null;
    $retries = min(2, Config::httpRetries());
    for ($attempt = 1; $attempt <= $retries; $attempt += 1) {
      try {
        $response = self::requestRaw(
          $readerUrl,
          [
            'Accept' => 'text/plain,text/markdown,application/json,*/*;q=0.8',
            'Accept-Language' => 'es-ES,es;q=0.9,en;q=0.8',
            'X-Return-Format' => $returnFormat,
            'X-Timeout' => '60',
          ],
          true,
          true,
          null,
          Config::httpProxy(),
          60_000,
        );
        $body = $response['body'];
        if (strlen($body) < 500) {
          throw new \RuntimeException('BeSoccer reader returned an empty payload');
        }
        return $body;
      } catch (\Throwable $error) {
        $lastError = $error;
        if ($attempt < $retries) {
          usleep(700 * $attempt * 1000);
        }
      }
    }

    throw $lastError instanceof \Throwable
      ? $lastError
      : new \RuntimeException('Failed to fetch BeSoccer via reader ' . $targetUrl);
  }

  /**
   * Download LPF images (crests / player photos) with the same cookie jar.
   */
  public static function fetchLaPreferenteBuffer(string $url): string
  {
    $cookieFile = self::laPreferenteCookieFile();
    $proxy = Config::httpProxy();
    $headers = [
      'Accept' => 'image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
      'Accept-Language' => 'es-ES,es;q=0.9,en;q=0.8',
      'Referer' => 'https://www.lapreferente.com/',
      'Sec-Fetch-Dest' => 'image',
      'Sec-Fetch-Mode' => 'no-cors',
      'Sec-Fetch-Site' => 'same-origin',
    ];

    $lastError = null;
    $retries = Config::httpRetries();
    for ($attempt = 1; $attempt <= $retries; $attempt += 1) {
      try {
        return self::requestRaw($url, $headers, true, true, $cookieFile, $proxy)['body'];
      } catch (\Throwable $error) {
        $lastError = $error;
        if ($attempt < $retries) {
          usleep(400 * $attempt * 1000);
        }
      }
    }

    throw $lastError instanceof \Throwable
      ? $lastError
      : new \RuntimeException('Failed to fetch La Preferente asset ' . $url);
  }

  /**
   * @param array<string, string> $headers
   * @return array{body: string, headers: string, status: int}
   */
  private static function requestRaw(
    string $url,
    array $headers = [],
    bool $requireOk = true,
    bool $followRedirects = true,
    ?string $cookieFile = null,
    ?string $proxy = null,
    ?int $timeoutMs = null,
  ): array {
    if (!function_exists('curl_init')) {
      throw new \RuntimeException('cURL extension is required');
    }

    $merged = [
      'User-Agent' => self::USER_AGENT,
      'Accept' => '*/*',
    ];
    foreach ($headers as $name => $value) {
      $merged[$name] = $value;
    }

    $headerLines = [];
    foreach ($merged as $name => $value) {
      $headerLines[] = $name . ': ' . $value;
    }

    $ch = curl_init($url);
    if ($ch === false) {
      throw new \RuntimeException('Unable to init cURL');
    }

    $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
      throw new \RuntimeException('Only http/https URLs are allowed');
    }

    $effectiveTimeoutMs = $timeoutMs ?? Config::httpTimeoutMs();
    $timeoutSeconds = max(1, (int) ceil($effectiveTimeoutMs / 1000));
    $options = [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_HEADER => true,
      CURLOPT_FOLLOWLOCATION => $followRedirects,
      CURLOPT_MAXREDIRS => 5,
      CURLOPT_TIMEOUT => $timeoutSeconds,
      CURLOPT_CONNECTTIMEOUT => min(15, $timeoutSeconds),
      CURLOPT_HTTPHEADER => $headerLines,
      CURLOPT_SSL_VERIFYPEER => true,
      CURLOPT_SSL_VERIFYHOST => 2,
      CURLOPT_ENCODING => '',
      // Block file://, gopher://, etc. even if a redirect tries them.
      CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
      CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ];

    if ($cookieFile !== null) {
      $options[CURLOPT_COOKIEJAR] = $cookieFile;
      $options[CURLOPT_COOKIEFILE] = $cookieFile;
    }

    $effectiveProxy = $proxy ?? Config::httpProxy();
    if ($effectiveProxy !== null && $effectiveProxy !== '') {
      $options[CURLOPT_PROXY] = $effectiveProxy;
    }

    curl_setopt_array($ch, $options);

    $raw = curl_exec($ch);
    if ($raw === false) {
      $error = curl_error($ch);
      throw new \RuntimeException('HTTP request failed: ' . $error);
    }

    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

    $headerBlock = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    if ($body === false) {
      $body = '';
    }

    if ($requireOk && ($status < 200 || $status >= 300)) {
      throw new \RuntimeException('HTTP ' . $status . ' for ' . $url);
    }

    return [
      'body' => $body,
      'headers' => $headerBlock,
      'status' => $status,
    ];
  }

  private static function extractJsessionId(string $headerBlock): ?string
  {
    if (preg_match_all('/^Set-Cookie:\s*([^;\r\n]+)/mi', $headerBlock, $matches) === false) {
      return null;
    }
    foreach ($matches[1] as $cookie) {
      $cookie = trim($cookie);
      if (str_starts_with($cookie, 'JSESSIONID=')) {
        return $cookie;
      }
    }
    return null;
  }
}
