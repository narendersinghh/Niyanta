<?php
namespace Core;

/**
 * Activity log. Each entry is "important" (what people did to the company's records and settings: create, change, delete, approve,
 * leave, payroll, clock in and out, manual time) or "other" (background and tracking: timers, pauses, breaks, sign-ins, desktop app,
 * backups, updates, scheduled jobs, system issues). Entries with no value are not stored at all (SKIP).
 */
final class Audit {
  /** Not stored: every screenshot is already kept with its time in the screenshots table. */
  public const SKIP = ['monitoring.screenshot'];
  /** Actions that are background or tracking events. Kept in step with the migration that classified older entries (MySQL REGEXP, no \\ escapes). */
  public const OTHER = '^(auth|access|monitoring|tracker|agent|desktop|backup|update|cron|retention|error_log|demo|system)[.]|^time[.](start|stop|idle_auto|switch|offline_resume)$|^attendance[.](break_start|break_end|auto_close|resume)$|^meetings[.](transcript[.](merge|ingest)|summary[.](log|queue))$|^ai[.]conversation[.]|[.](export|pdf|email_test|download|view|install_script)$';

  public static function important(string $action, ?int $uid): bool { return $uid !== null && !preg_match('/'.self::OTHER.'/', $action); }

  public static function log(string $action, ?string $type = null, ?int $id = null, array $meta = [], ?int $uid = null): void {
    if (in_array($action, self::SKIP, true)) { return; }
    try {
      $r = Request::current();
      $uid ??= Auth::id();
      /* done while a Super Admin was logged in as this person: say who it really was */
      if (($by = Auth::impersonator()) && $uid !== $by['id']) { $meta = ['done by' => $by['name']] + $meta; }
      DB::insert('audit_logs', ['user_id' => $uid, 'important' => self::important($action, $uid) ? 1 : 0, 'action' => substr($action, 0, 100), 'entity_type' => $type, 'entity_id' => $id, 'meta' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null, 'ip' => PHP_SAPI === 'cli' ? 'cli' : $r->ip(), 'user_agent' => PHP_SAPI === 'cli' ? 'cron' : $r->userAgent(), 'created_at' => date('Y-m-d H:i:s')]); }
    catch (\Throwable $e) { error_log('Audit failed: '.$e->getMessage()); } }

  /** A repeatable security event (permission or file denials): logged at most $max times per 10 minutes per user and IP, so a script hammering a forbidden URL cannot fill the audit table. */
  public static function logLimited(string $action, ?string $type = null, ?int $id = null, array $meta = [], int $max = 20): void {
    try { if (!RateLimiter::hit('audit:'.$action.':'.(Auth::id() ?? 0).':'.Request::current()->ip(), $max, 600)) { return; } }
    catch (\Throwable) {}
    self::log($action, $type, $id, $meta); }

  /** A problem outside the code (connection, host, email delivery, permissions on a computer): an "other" activity, at most once per 10 minutes per person and message. */
  public static function issue(string $source, string $level, string $message, array $context = [], ?int $uid = null): void {
    try {
      if ($uid === null) { try { $uid = Auth::id(); } catch (\Throwable) { $uid = null; } }
      if (!RateLimiter::hit('issue:'.sha1($source.'|'.preg_replace('/\d{3,}/', 'N', $message)).':'.($uid ?? 0), 1, 600)) { return; }
      $ip = PHP_SAPI === 'cli' ? 'cli' : Request::current()->ip();
      DB::insert('audit_logs', ['user_id' => $uid, 'important' => 0, 'action' => 'system.'.$source.'_issue', 'entity_type' => null, 'entity_id' => null, 'meta' => json_encode(array_filter(['level' => $level, 'message' => mb_substr($message, 0, 500)] + array_intersect_key($context, array_flip(['device', 'os', 'where', 'code']))), JSON_UNESCAPED_UNICODE), 'ip' => $ip, 'created_at' => date('Y-m-d H:i:s')]); }
    catch (\Throwable $e) { error_log('Audit issue failed: '.$e->getMessage()); } } }
