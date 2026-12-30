<?php
namespace Core;

/** Fixed-window limiter stored in MySQL (works on shared hosting without Redis). */
final class RateLimiter {
  /** $by: what this hit counts for (e.g. megabytes against a daily amount). */
  public static function hit(string $key, int $max, int $window, int $by = 1): bool {
    $k = hash('sha256', $key);
    $now = time();
    /* one round trip: LAST_INSERT_ID(expr) hands the updated hit count back (a fresh row affects 1 row and has only this hit) */
    $st = DB::query('INSERT INTO rate_limits (k, hits, reset_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE hits=LAST_INSERT_ID(IF(reset_at<?,?,hits+?)), reset_at=IF(reset_at<?,VALUES(reset_at),reset_at)', [$k, $by, $now + $window, $now, $by, $by, $now]);
    return ($st->rowCount() === 1 ? $by : (int) DB::pdo()->lastInsertId()) <= $max; }
  /** True when $key already has $max or more hits in its current window (does not count a hit). */
  public static function blocked(string $key, int $max): bool { return (int) DB::value('SELECT hits FROM rate_limits WHERE k=? AND reset_at>=?', [hash('sha256', $key), time()]) >= $max; }
  public static function clear(string $key): void { DB::delete('rate_limits', 'k=?', [hash('sha256', $key)]); }
  public static function prune(): int { return DB::delete('rate_limits', 'reset_at<?', [time()]); } }
