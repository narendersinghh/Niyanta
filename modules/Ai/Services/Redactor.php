<?php
namespace Modules\Ai\Services;

/**
 * Replaces personal identifiers with placeholders before text leaves the server; secrets are always stripped from tool results.
 * $put(kind, value): string gives another mark than "[kind]"; Keep uses it to put the values back into a text that returns to its writer.
 */
final class Redactor {
  /**
   * Credentials that may sit in free text (client notes, task descriptions, meeting summaries): API keys and tokens of common
   * providers, bearer / basic auth headers, JWTs, private key blocks and "password: ..." style pairs. Always applied to tool output.
   */
  public static function secrets(string $s, ?\Closure $put = null): string {
    $s = self::sub('/-----BEGIN [A-Z ]*PRIVATE KEY-----[^"]*?(?:-----END [A-Z ]*PRIVATE KEY-----|(?="|$))/', 'secret', $s, $put);
    $s = self::sub('/\b(?:sk|pk|rk)-(?:ant-|proj-|live-|test-)?[A-Za-z0-9_\-]{12,}|\b(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{10,}|\bgh[pousr]_[A-Za-z0-9]{20,}|\bgithub_pat_[A-Za-z0-9_]{20,}|\bxox[abposr]-[A-Za-z0-9\-]{10,}|\b(?:AKIA|ASIA)[A-Z0-9]{16}\b|\bAIza[A-Za-z0-9_\-]{30,}|\bglpat-[A-Za-z0-9_\-]{16,}|\bey[A-Za-z0-9_\-]{10,}\.ey[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}/', 'secret', $s, $put);
    $s = self::sub('/\b(?:Bearer|Basic|Token)\s+(?<v>[A-Za-z0-9._~+\/\-]{12,}=*)/i', 'secret', $s, $put);
    $val = '(?!\[|⟦)(?<v>\'?[^\s"\'\\\\]{3,100})'; // never consumes quotes or backslashes, so it is safe on JSON text too
    $s = self::sub('/\b(?:pass(?:word|wd|code|phrase)|pwd|otp)(?:\s*[:=]\s*|\s+is\s+)'.$val.'/i', 'secret', $s, $put);
    return self::sub('/\b(?:secret|api[_\- ]?key|access[_\- ]?key|auth[_\- ]?token|token|pin)(?:\s*[:=]\s*)'.$val.'/i', 'secret', $s, $put); }

  public static function redact(string $s, ?\Closure $put = null): string {
    $s = self::secrets($s, $put);
    $s = self::sub('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', 'email', $s, $put);
    $s = self::sub('/\b(?:\d{4}[ \-]){3}\d{4}\b/', 'card-number', $s, $put);
    $s = self::sub('/\b[A-Z]{2}\d{2}[A-Z0-9]{11,30}\b/', 'account-number', $s, $put);
    $s = self::sub('/\b[A-Z]{4}0[A-Z0-9]{6}\b/', 'ifsc', $s, $put);
    $s = self::sub('/\b[A-Z]{5}\d{4}[A-Z]\b/', 'tax-id', $s, $put);
    $s = self::sub('/\b\d{2}[A-Z]{5}\d{4}[A-Z]\d[A-Z\d]{2}\b/', 'tax-id', $s, $put);
    return preg_replace_callback('/(?<![\w.\/\-])\+?\(?\d[\d\s().\-]{6,}\d(?![\w\/\-])/', static function (array $m) use ($put): string {
      $v = $m[0]; $hide = static fn (string $kind): string => $put ? $put($kind, $v) : '['.$kind.']';
      if (preg_match('/^\d{4}-\d{2}-\d{2}$|^\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}$|^\d+\.\d{1,2}$/', $v)) { return $v; }
      $n = strlen(preg_replace('/\D+/', '', $v));
      if (ctype_digit($v) && $n >= 9) { return $hide('account-number'); }
      if ($n >= 8 && $n <= 15) { return $hide('phone'); }
      return $n > 15 ? $hide('account-number') : $v; }, $s) ?? $s; }

  /** Replace every match of $re, or only its last part (?<v>...) when the pattern names one. */
  private static function sub(string $re, string $kind, string $s, ?\Closure $put): string {
    return preg_replace_callback($re, static function (array $m) use ($kind, $put): string {
      $v = $m['v'] ?? $m[0]; $before = substr($m[0], 0, strlen($m[0]) - strlen($v));
      if ($put && !mb_check_encoding($v, 'UTF-8')) { return $m[0]; } /* cut in the middle of a letter: a long word, no secret */
      return $before.($put ? $put($kind, $v) : '['.$kind.']'); }, $s) ?? $s; } }
