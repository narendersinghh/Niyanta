<?php
namespace Core;

/** Application kernel: loads config, boots services and dispatches the request. */
final class App {
  private static array $config = [];
  private static ?Router $router = null;
  private static ?array $manifest = null;
  private static array $deferred = [];

  public static function config(?string $key = null, mixed $default = null): mixed {
    if ($key === null) { return self::$config; }
    $v = self::$config;
    foreach (explode('.', $key) as $p) {
      if (!is_array($v) || !array_key_exists($p, $v)) { return $default; }
      $v = $v[$p]; }
    return $v; }

  public static function setConfig(array $c): void { self::$config = $c; }

  /** niyanta.json, read once per request: name, version, official GitHub repository, tracker release tag prefix. */
  public static function manifest(?string $key = null, mixed $default = null): mixed {
    if (self::$manifest === null) { $j = json_decode((string) @file_get_contents(NY_ROOT.'/niyanta.json'), true); self::$manifest = is_array($j) ? $j : []; }
    return $key === null ? self::$manifest : (self::$manifest[$key] ?? $default); }

  /** Official GitHub repository (owner/name) of the web app and the desktop tracker. Built in, not configurable. */
  public static function repository(): string {
    $r = (string) self::manifest('repository', '');
    return preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $r) ? $r : 'narendersinghh/Niyanta'; }

  /** Tag prefix of desktop tracker releases (tracker-v1.2.3); every other tag belongs to the web app. */
  public static function trackerTagPrefix(): string { return (string) self::manifest('tracker_tag_prefix', 'tracker-v') ?: 'tracker-v'; }

  public static function installed(): bool { return is_file(NY_ROOT.'/config/config.php') && is_file(NY_ROOT.'/storage/installed.lock'); }

  public static function router(): Router { return self::$router ??= new Router(); }
  public static function resetRouter(): Router { return self::$router = new Router(); }

  /** Boot shared services (used by web, cron and tests). */
  public static function boot(): void {
    if (self::installed()) { self::$config = require NY_ROOT.'/config/config.php'; }
    date_default_timezone_set(self::config('timezone', 'UTC'));
    error_reporting(E_ALL);
    ini_set('display_errors', self::config('debug') ? '1' : '0');
    ini_set('log_errors', '1');
    ini_set('error_log', NY_ROOT.'/storage/logs/php-'.date('Y-m').'.log');
    if (self::installed()) {
      set_error_handler([ErrorLog::class, 'phpError']);
      DB::init(self::config('db'));
      if (date_default_timezone_get() !== ($tz = (string) Settings::get('general.timezone', self::config('timezone', 'UTC')))) { date_default_timezone_set($tz); DB::syncTimezone(); }
      Modules::load(); } }

  public static function runHttp(): void {
    $req = Request::capture();
    set_exception_handler(static fn (\Throwable $e) => self::handleException($e, $req));
    self::boot();
    /* the desktop tracker API and the MCP / OAuth machine endpoints authenticate with bearer tokens and send no cookie: a session there would only create a new empty session file per request. Private client links (/c/) carry their secret in the address and never use a sign-in */
    if (!preg_match('#^/(c/|api/agent/|mcp$|oauth/(token|register|revoke)$|\.well-known/)#', $req->path())) { Session::start(); }
    $r = self::router();
    if (!self::installed()) { Installer::routes($r); }
    else {
      if (is_file(NY_ROOT.'/storage/maintenance.flag') && !str_starts_with($req->path(), '/login') && !(Auth::check() && Auth::user()['role_slug'] === 'super_admin')) {
        (new Response(View::render('errors/maintenance', [], 'layouts/blank'), 503))->send(); return; }
      require NY_ROOT.'/core/routes.php';
      Modules::registerRoutes($r); }
    $r->dispatch($req)->send();
    /* the response is complete: free the session lock before deferred work and AutoCron, or the browser's next request waits for them */
    Session::release();
    self::runDeferred();
    if (self::installed()) { AutoCron::afterResponse(); } }

  /**
   * Close the database connection now (the next query reconnects): for long work that needs no database, such as streaming a
   * file, so a slow client does not hold one of the host's few MySQL connections.
   */
  public static function releaseDb(): void { DB::release(); }

  /** Does defer() really wait for the response here? */
  public static function defers(): bool { return PHP_SAPI !== 'cli' && AutoCron::canFinishRequest(); }

  /** Run work after the response has reached the browser (PHP-FPM / LiteSpeed), e.g. sending mail; elsewhere (and in CLI) it runs at once. */
  public static function defer(callable $fn): void {
    if (!self::defers()) { $fn(); return; }
    self::$deferred[] = $fn; }

  private static function runDeferred(): void {
    if (!self::$deferred) { return; }
    if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); } elseif (function_exists('litespeed_finish_request')) { litespeed_finish_request(); }
    DB::release();
    foreach (self::$deferred as $fn) { try { $fn(); } catch (\Throwable $e) { error_log('Deferred: '.$e->getMessage()); } }
    self::$deferred = []; }

  public static function handleException(\Throwable $e, ?Request $req = null): void {
    $id = substr(bin2hex(random_bytes(4)), 0, 8);
    error_log("[$id] ".$e::class.': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()."\n".$e->getTraceAsString());
    $busy = DB::transient($e);
    /* the database refused even after the retries: a hosting hiccup, logged once as a warning; 503 + Retry-After so the desktop app and browsers retry quietly */
    if ($busy) { ErrorLog::record('server', 'warning', 'Database briefly unavailable (request answered 503, retried by the client): '.$e->getMessage(), $e->getFile(), $e->getLine(), ['ref' => $id]); } else { ErrorLog::exception($e, $id); }
    if (PHP_SAPI === 'cli') { fwrite(STDERR, "[$id] ".$e->getMessage()."\n"); return; }
    if ($busy) {
      $h = ['Retry-After' => '30'];
      if ($req && $req->wantsJson()) { (new Response(json_encode(['error' => 'The server is busy. Please try again in a moment.', 'ref' => $id]), 503, $h + ['Content-Type' => 'application/json']))->send(); return; }
      (new Response('<!doctype html><meta charset="utf-8"><meta http-equiv="refresh" content="15"><title>One moment</title><p style="font:16px system-ui;margin:3rem auto;max-width:30rem">The server is busy for a moment. This page reloads by itself. (Reference '.$id.')</p>', 503, $h))->send(); return; }
    $debug = (bool) self::config('debug');
    /* the exact error for Super Admins (and in debug mode); others get the reference, which the Error logs list with the full details */
    try { $exact = $debug || ((Auth::user()['role_slug'] ?? '') === 'super_admin'); } catch (\Throwable) { $exact = $debug; }
    $what = $e::class.': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')';
    if ($req && $req->wantsJson()) { (new Response(json_encode(['error' => ($exact ? $what : 'Server error').' (reference '.$id.')', 'ref' => $id], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 500, ['Content-Type' => 'application/json']))->send(); return; }
    try { $html = View::render('errors/500', ['ref' => $id, 'debug' => $debug ? $e : null, 'exact' => $exact ? $what : null], 'layouts/blank'); }
    catch (\Throwable) { $html = '<h1>Server error</h1><p>Reference '.$id.'</p>'; }
    (new Response($html, 500))->send(); } }
