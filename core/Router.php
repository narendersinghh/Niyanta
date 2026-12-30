<?php
namespace Core;

/** Minimal router with auth, permission, module and CSRF guards applied server-side on every route. */
final class Router {
  private array $routes = [];
  private ?string $module = null;
  private array $groupOpts = [];

  public function get(string $p, callable|array $h, array|string $o = []): self { return $this->add('GET', $p, $h, $o); }
  public function post(string $p, callable|array $h, array|string $o = []): self { return $this->add('POST', $p, $h, $o); }
  public function any(string $p, callable|array $h, array|string $o = []): self { $this->add('GET', $p, $h, $o); return $this->add('POST', $p, $h, $o); }

  /** {id} and {x_id} take only numbers PHP can hold as int: a longer one is an unknown page, not a type error (500 and a log entry per call, also for people without a login). Options: perm (string|array any-of), feature (string|array any-of, on top of the features of perm), auth (bool, default true), csrf (bool, default true), module (string), throttle ([max, seconds]), session_write (bool: a JSON GET that writes the session; others release the session lock before the handler runs) */
  public function add(string $m, string $p, callable|array $h, array|string $o = []): self {
    if (is_string($o) || ($o !== [] && array_is_list($o))) { $o = ['perm' => $o]; }
    $o += $this->groupOpts + ['auth' => true, 'csrf' => true, 'module' => $this->module];
    $rx = '#^'.preg_replace_callback('#\{(\w+)(\?)?\}#', static fn ($x) => $x[1] === 'id' || str_ends_with($x[1], '_id') ? '(?P<'.$x[1].'>\d{1,18})' : '(?P<'.$x[1].'>[^/]+)', rtrim($p, '/') ?: '/').'$#';
    $this->routes[$m][] = [$rx, $h, $o];
    return $this; }

  public function group(array $opts, callable $fn): void {
    $prev = [$this->module, $this->groupOpts];
    if (isset($opts['module'])) { $this->module = $opts['module']; unset($opts['module']); }
    $this->groupOpts = $opts + $this->groupOpts;
    $fn($this);
    [$this->module, $this->groupOpts] = $prev; }

  public function hasRoutes(): bool { return $this->routes !== []; }

  /** False when the GET route serving $path is switched off (its module, or every feature of its permissions, is disabled). Unknown paths count as reachable. */
  public function reachable(string $path): bool {
    $path = rtrim((string) parse_url($path, PHP_URL_PATH), '/') ?: '/';
    foreach ($this->routes['GET'] ?? [] as [$rx, , $o]) {
      if (!preg_match($rx, $path)) { continue; }
      if (!empty($o['module']) && !Modules::enabled($o['module'])) { return false; }
      if (!empty($o['feature']) && !array_filter((array) $o['feature'], [Features::class, 'enabled'])) { return false; }
      return empty($o['perm']) || (bool) array_filter((array) $o['perm'], [Features::class, 'permEnabled']); }
    return true; }

  public function dispatch(Request $req): Response {
    $path = rtrim($req->path(), '/') ?: '/';
    foreach ($this->routes[$req->method()] ?? [] as [$rx, $h, $o]) {
      if (!preg_match($rx, $path, $mm)) { continue; }
      $params = array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY);
      if ($o['csrf'] && $req->method() === 'POST' && !Csrf::verify($req)) { return Response::error(419, 'Your session expired. Please refresh and try again.', $req); }
      if (!empty($o['throttle']) && App::installed() && !RateLimiter::hit('route:'.$path.':'.$req->ip(), $o['throttle'][0], $o['throttle'][1])) { return Response::error(429, 'Too many requests. Please slow down.', $req); }
      if ($o['auth']) {
        if (!Auth::check()) { return $req->wantsJson() ? Response::json(['error' => 'Unauthenticated'], 401) : Response::redirect(url('/login').'?next='.rawurlencode($req->uri())); }
        if (Auth::ownOnly($req->method(), $path)) { return Response::error(403, 'Only '.Auth::user()['name'].' can open or do this. Go back to your own account with the button at the top.', $req); }
        if (!empty($o['module']) && !Modules::enabled($o['module'])) { return Response::error(403, 'This module has been disabled by the administrator.', $req, 'module'); }
        if ((!empty($o['perm']) && !array_filter((array) $o['perm'], [Features::class, 'permEnabled'])) || (!empty($o['feature']) && !array_filter((array) $o['feature'], [Features::class, 'enabled']))) { return Response::error(403, 'This feature has been turned off by the administrator.', $req, 'module'); }
        if (!empty($o['perm']) && !Gate::any((array) $o['perm'])) { Audit::logLimited('access.denied', null, null, ['path' => $path]); return Response::error(403, 'You do not have permission to access this page.', $req); }
        /* background JSON reads (polls, live search) never write the session: free its lock now so they do not queue behind page loads */
        if ($req->method() === 'GET' && $req->wantsJson() && empty($o['session_write'])) { Session::release(); } }
      try { $res = is_array($h) ? (new $h[0]($req))->{$h[1]}(...array_values($params)) : $h($req, ...array_values($params)); }
      catch (HttpException $e) { return Response::error($e->status, $e->getMessage() ?: 'Request failed.', $req); }
      /* already done: nothing changed, nothing wrong (a second click, an old email link): a note, not an error */
      catch (AlreadyDone $e) {
        if ($req->wantsJson()) { return Response::json(['ok' => true, 'already' => true, 'message' => $e->getMessage()]); }
        Session::flash('toast', ['type' => 'info', 'msg' => $e->getMessage()]);
        return Response::back(); }
      /* a rule the action broke, written for people: shown as it is (it used to end as "Server error") */
      catch (\DomainException $e) {
        if ($req->wantsJson()) { return Response::json(['error' => $e->getMessage()], 422); }
        Session::flash('toast', ['type' => 'error', 'msg' => $e->getMessage()]);
        return Response::back(); }
      catch (ValidationException $e) {
        if ($req->wantsJson()) { return Response::json(['errors' => $e->errors, 'error' => array_values($e->errors)[0] ?? 'Invalid input'], 422); }
        Session::flash('errors', $e->errors);
        Session::flash('old', array_diff_key($req->all(), array_flip(['password', 'password_confirmation', '_token', 'current_password'])));
        return Response::back(); }
      return $res instanceof Response ? $res : new Response((string) $res); }
    return Response::error(404, 'The page you were looking for could not be found.', $req); } }
