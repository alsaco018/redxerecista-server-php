<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Utils;

use RedXerecista\Sports\Config;

final class Teams
{
  public static function decodeHtmlEntities(string $value): string
  {
    $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return str_replace(
      ['&nbsp;', '&oacute;', '&aacute;', '&eacute;', '&iacute;', '&uacute;', '&ntilde;'],
      [' ', 'ó', 'á', 'é', 'í', 'ú', 'ñ'],
      $decoded,
    );
  }

  public static function stripTags(string $value): string
  {
    $without = preg_replace('/<[^>]+>/', ' ', $value) ?? $value;
    $decoded = self::decodeHtmlEntities($without);
    return trim(preg_replace('/\s+/', ' ', $decoded) ?? $decoded);
  }

  public static function normalizeTeamKey(string $name): string
  {
    $decoded = self::decodeHtmlEntities($name);
    $lower = mb_strtolower($decoded, 'UTF-8');
    if (class_exists(\Normalizer::class)) {
      $normalized = \Normalizer::normalize($lower, \Normalizer::FORM_D);
      if (is_string($normalized)) {
        $lower = $normalized;
      }
    }
    $lower = preg_replace('/\p{Mn}/u', '', $lower) ?? $lower;
    $lower = preg_replace('/[^a-z0-9]+/', ' ', $lower) ?? $lower;
    return trim($lower);
  }

  public static function stableTeamId(string $name): string
  {
    $key = self::normalizeTeamKey($name);
    if ($key === '') {
      return 'team-unknown';
    }
    if (Config::isXerezName($name)) {
      return 'team-xerez-dfc';
    }
    return 'team-' . substr(sha1($key), 0, 12);
  }

  public static function displayTeamName(string $name): string
  {
    $cleaned = trim(self::decodeHtmlEntities($name));
    if (Config::isXerezName($cleaned)) {
      return Config::xerez()['displayName'];
    }
    $display = preg_replace('/^(?:c\.?\s*d\.?|u\.?\s*d\.?|a\.?\s*d\.?|r\.?\s*b\.?)\s+/i', '', $cleaned) ?? $cleaned;
    $display = preg_replace('/,?\s*s\.?\s*a\.?\s*d\.?\s*$/i', '', $display) ?? $display;
    $display = preg_replace('/,?\s*c\.?\s*f\.?(?:\s+\d{4})?\s*$/i', '', $display) ?? $display;
    $display = preg_replace('/,+$/', '', $display) ?? $display;
    $display = trim(preg_replace('/\s+/', ' ', $display) ?? $display);
    return $display !== '' ? $display : $cleaned;
  }

  /** @return list<string> */
  private static function significantTokens(string $key): array
  {
    $tokens = preg_split('/\s+/', $key) ?: [];
    $out = [];
    foreach ($tokens as $token) {
      $token = trim($token);
      if (mb_strlen($token) < 4) {
        continue;
      }
      if (in_array($token, ['club', 'futbol', 'deportivo', 'real'], true)) {
        continue;
      }
      $out[] = $token;
    }
    return $out;
  }

  /**
   * @param array<string, string|null> $crestByKey
   */
  public static function resolveCrestUrl(string $teamName, array $crestByKey): ?string
  {
    $id = self::stableTeamId($teamName);
    if (array_key_exists($id, $crestByKey)) {
      return $crestByKey[$id];
    }

    $key = self::normalizeTeamKey($teamName);
    if (array_key_exists($key, $crestByKey)) {
      return $crestByKey[$key];
    }

    $tokens = self::significantTokens($key);
    $bestScore = 0;
    $bestUrl = null;
    foreach ($crestByKey as $candidateKey => $url) {
      if ($url === null || str_starts_with($candidateKey, 'team-')) {
        continue;
      }
      if (str_contains($candidateKey, $key) || str_contains($key, $candidateKey)) {
        return $url;
      }
      $candidateTokens = self::significantTokens($candidateKey);
      $overlap = 0;
      foreach ($tokens as $token) {
        foreach ($candidateTokens as $other) {
          if (str_contains($other, $token) || str_contains($token, $other)) {
            $overlap += 1;
            break;
          }
        }
      }
      if ($overlap > $bestScore) {
        $bestScore = $overlap;
        $bestUrl = $url;
      }
    }
    return $bestScore >= 1 ? $bestUrl : null;
  }

  public static function positionLabelFor(?int $position): string
  {
    if ($position === null) {
      return 'Clasificación n/d';
    }
    if ($position === 1) {
      return '1.º Líder';
    }
    return $position . '.º Clasificado';
  }

  /** @return list<'W'|'D'|'L'> */
  public static function formFromTitles(string $chunk): array
  {
    $form = [];
    if (preg_match_all('/title=(Ganado|Empatado|Perdido)/i', $chunk, $matches) === false) {
      return [];
    }
    foreach ($matches[1] as $kind) {
      $lower = strtolower($kind);
      if ($lower === 'ganado') {
        $form[] = 'W';
      } elseif ($lower === 'empatado') {
        $form[] = 'D';
      } else {
        $form[] = 'L';
      }
    }
    return array_slice($form, -5);
  }

  public static function shortenVenue(string $raw): string
  {
    $cleaned = self::decodeHtmlEntities($raw);
    $cleaned = preg_replace('/\([^)]*\)\s*$/u', '', $cleaned) ?? $cleaned;
    $cleaned = str_replace('&nbsp;', ' ', $cleaned);
    $cleaned = trim(preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned);

    if (preg_match('/chapin/i', $cleaned)) {
      return 'Chapín';
    }
    if (preg_match('/pedro|garrido/i', $cleaned)) {
      return 'Pedro Garrido';
    }

    $withoutCity = str_contains($cleaned, ' - ')
      ? trim(implode(' - ', array_slice(explode(' - ', $cleaned), 1)))
      : $cleaned;

    $withoutEstadio = preg_replace('/^est(?:adio|\.)?\s+/i', '', $withoutCity) ?? $withoutCity;
    $withoutEstadio = preg_replace('/\s+estadio\s+municipal$/i', '', $withoutEstadio) ?? $withoutEstadio;
    $withoutEstadio = trim($withoutEstadio);

    if ($withoutEstadio === '') {
      return 'Estadio por confirmar';
    }

    return $withoutEstadio;
  }

  public static function contentHash(string $buffer): string
  {
    return sha1($buffer);
  }
}
