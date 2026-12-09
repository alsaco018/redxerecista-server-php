<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Scrapers;

use RedXerecista\Sports\Config;

final class HttpClient
{
  private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

  private static ?string $rfafJsession = null;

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

  public static function fetchLaPreferenteHtml(string $url): string
  {
    $buffer = self::fetchBuffer($url, [
      'Accept' => 'text/html,application/xhtml+xml',
      'Referer' => 'https://www.lapreferente.com/',
    ]);
    $html = mb_convert_encoding($buffer, 'UTF-8', 'ISO-8859-1');
    if (strlen($html) < 500 || !preg_match('/lapreferente/i', $html)) {
      throw new \RuntimeException('La Preferente returned an unexpected HTML payload');
    }
    return $html;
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
  ): array {
    if (!function_exists('curl_init')) {
      throw new \RuntimeException('cURL extension is required');
    }

    $headerLines = ['User-Agent: ' . self::USER_AGENT, 'Accept: */*'];
    foreach ($headers as $name => $value) {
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

    $timeoutSeconds = max(1, (int) ceil(Config::httpTimeoutMs() / 1000));
    curl_setopt_array($ch, [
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
    ]);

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
