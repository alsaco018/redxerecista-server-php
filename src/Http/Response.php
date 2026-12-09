<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Http;

final class Response
{
  /**
   * @param mixed $payload
   * @param int|null $cacheMaxAgeSeconds null => no-store; >=0 => public max-age
   */
  public static function json(int $status, $payload, ?int $cacheMaxAgeSeconds = null): void
  {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    if ($cacheMaxAgeSeconds === null) {
      header('Cache-Control: no-store');
    } else {
      $age = max(0, $cacheMaxAgeSeconds);
      header('Cache-Control: public, max-age=' . $age);
    }
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET,POST,OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-Sports-Scrape-Token');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

  public static function corsPreflight(): void
  {
    http_response_code(204);
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET,POST,OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-Sports-Scrape-Token');
  }

  public static function asset(string $fullPath): void
  {
    if (!is_file($fullPath)) {
      http_response_code(404);
      header('Content-Type: text/plain; charset=utf-8');
      echo 'Not found';
      return;
    }

    $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
    $contentType = match ($ext) {
      'png' => 'image/png',
      'jpg', 'jpeg' => 'image/jpeg',
      'webp' => 'image/webp',
      'gif' => 'image/gif',
      default => 'application/octet-stream',
    };

    http_response_code(200);
    header('Content-Type: ' . $contentType);
    header('Cache-Control: public, max-age=86400');
    header('Access-Control-Allow-Origin: *');
    readfile($fullPath);
  }
}
