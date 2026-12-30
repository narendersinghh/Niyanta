<?php
namespace Modules\Crm\Controllers;
use Core\{Controller, HttpException, RateLimiter, Request, Response, Storage, ValidationException, View};
use Modules\Crm\Services\{ClientLink, Portal};

/**
 * The client's private page (/c/<secret>), without a login. The routes switch off auth and csrf: App opens no session for /c/, so
 * nothing here may use the signed-in person; the secret in the address is the authorisation, and nobody can forge a post without it.
 * guard() finds the client; wrong, old or switched-off links and foreign ids all end on the same neutral 404 page.
 */
final class ClientPortalController extends Controller {
  /** Per address and client: [requests, seconds]. Pictures of a folder are one request each. */
  private const LIMITS = ['page' => [150, 300], 'file' => [1500, 600], 'send' => [60, 600], 'upload' => [400, 3600]];

  private function guard(#[\SensitiveParameter] string $secret, string $what, callable $fn): Response {
    $ip = $this->request->ip(); $json = $this->request->wantsJson();
    try {
      $c = ClientLink::find($secret);
      /* only wrong links are stopped: clients behind the same address (office, phone network, proxy) keep their page while somebody there guesses */
      if (!$c && !RateLimiter::hit('portal-bad:'.$ip, 300, 600)) { return $this->sealed($this->note(429, 'Please wait a moment', 'There were too many requests. Please try again in a few minutes.')); }
      if (!$c || ($this->request->method() === 'POST' && $this->request->header('Sec-Fetch-Site') === 'cross-site')) { return $this->sealed($this->closed()); }
      if (!RateLimiter::hit('portal:'.$what.':'.$c['id'].':'.$ip, ...self::LIMITS[$what])) { return $this->sealed($this->note(429, 'Please wait a moment', 'There were too many requests. Please try again in a few minutes.')); }
      return $this->sealed($fn($c)); }
    catch (HttpException) { return $this->sealed($this->closed()); }
    catch (ValidationException $e) {
      if ($json) { return $this->sealed(Response::json(['errors' => $e->errors, 'error' => (string) (array_values($e->errors)[0] ?? 'Please check your entries.')], 422)); }
      return $this->sealed($this->page($secret, $c, $e->errors)); } }

  /** Never kept, never indexed, never sent on as a referrer (the address is the key). Files keep their own cache rule (asked again each time). */
  private function sealed(Response $r): Response { return $r->header('X-Robots-Tag', 'noindex, nofollow, noarchive')->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', $r->headers()['Cache-Control'] ?? 'no-store, max-age=0'); }

  private function note(int $status, string $title, string $text): Response {
    return $this->request->wantsJson() ? Response::json(['error' => $text], $status) : new Response(View::render('crm::portal/note', ['title' => $title, 'text' => $text], 'crm::portal/layout'), $status); }

  private function closed(): Response { return $this->note(404, 'This page is not available', 'The link may be old or switched off. Please ask your contact at '.company_name().' for a new one.'); }

  /** The page itself; $errors: shown again after a form without JavaScript was refused, with the text kept. */
  private function page(#[\SensitiveParameter] string $secret, array $c, array $errors = [], bool $keep = true): Response {
    $id = (int) $c['id']; $r = $this->request; $projects = Portal::projects($id); $folders = Portal::folders($id);
    $folder = $r->int('folder_id') ?: $r->int('folder'); $f = $folder ? (array_column($folders, null, 'id')[$folder] ?? null) : null;
    $project = $f && isset($projects[$f['project_id']]) ? (int) $f['project_id'] : ($r->has('project_id') ? $r->int('project_id') : (count($projects) === 1 ? (int) array_key_first($projects) : null));
    $all = $r->query('all') === '1'; $requests = Portal::requests($id, $all ? 300 : 11);
    return new Response(View::render('crm::portal/page', ['title' => 'Hello, '.$c['name'], 'c' => $c, 'base' => '/c/'.$secret, 'projects' => $projects, 'folders' => $folders, 'project' => $project, 'folder' => $f && !$f['is_inbox'] ? (int) $f['id'] : 0,
      'requests' => $all ? $requests : array_slice($requests, 0, 10), 'more' => !$all && count($requests) > 10, 'text' => $keep ? mb_substr($r->str('text'), 0, Portal::TEXT) : '', 'errors' => $errors, 'sent' => $r->query('sent') === '1', 'max' => Storage::mediaMax(), 'scripts' => ['js/files.js', 'js/portal.js']], 'crm::portal/layout'), $errors ? 422 : 200); }

  public function show(#[\SensitiveParameter] string $secret): Response { return $this->guard($secret, 'page', fn (array $c) => $this->page($secret, $c)); }

  public function folder(#[\SensitiveParameter] string $secret, int $folder_id): Response {
    return $this->guard($secret, 'page', function (array $c) use ($secret, $folder_id) {
      $d = Portal::folder((int) $c['id'], $folder_id) ?? throw new HttpException(404);
      return new Response(View::render('crm::portal/folder', ['title' => Portal::folderName($d), 'c' => $c, 'base' => '/c/'.$secret, 'd' => $d, 'fp' => Portal::files($d), 'open' => in_array($d['status'], ['active', 'on_hold'], true), 'scripts' => ['js/files.js']], 'crm::portal/layout')); }); }

  /** A file of a folder the client can see: shown in the page (photo, video, sound, PDF) or, with ?dl=1 and for every other type, a download. */
  public function file(#[\SensitiveParameter] string $secret, int $file_id): Response {
    return $this->guard($secret, 'file', function (array $c) use ($file_id) {
      $f = Portal::file((int) $c['id'], $file_id) ?? throw new HttpException(404);
      return Response::file(Storage::path($f['disk_path']), $f['original_name'], $f['mime'], $this->request->query('dl') !== '1' && in_array($f['mime'], Storage::INLINE, true)); }); }

  /** The whole form in one go (without JavaScript). */
  public function submit(#[\SensitiveParameter] string $secret): Response {
    return $this->guard($secret, 'send', function (array $c) use ($secret) {
      $r = $this->request;
      /* PHP drops a body above its limit: fields and files are gone, only the length tells why */
      if (!$r->all() && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { throw new ValidationException(['file' => 'These files are too large to send at once. Please send fewer at a time.']); }
      $files = $r->files('files'); $once = $r->str('once');
      $text = is_string($t = $r->body('text')) ? $t : '';
      /* the button pressed twice: the form is taken before anything is saved, so two posts at the same moment are one request too; a refused form is free again */
      $form = 'portal-once:'.$c['id'].':'.$once;
      if ($once !== '' && !RateLimiter::hit($form, 1, 3600)) { return Response::redirect(url('/c/'.$secret).'?sent=1', 303); }
      try { $id = Portal::create($c, $text, $r->int('project_id'), $r->int('folder_id'), (bool) $files); }
      catch (\Throwable $e) { RateLimiter::clear($form); throw $e; }
      $bad = []; $ok = 0;
      foreach ($files as $f) { try { Portal::addFile($c, $id, $f); $ok++; } catch (ValidationException $e) { $bad['f'.count($bad)] = str_limit($f['name'], 60).': '.preg_replace('/ Allowed: .*/', '', implode(' ', $e->errors)); } }
      $sent = $ok || trim($text) !== '';
      if ($sent) { Portal::send($c, $id); }
      if ($bad) { return $this->page($secret, $c, ($sent ? ['file' => 'Your request was sent, but these files did not arrive:'] : []) + $bad, !$sent); }
      return Response::redirect(url('/c/'.$secret).'?sent=1', 303); }); }

  /* With JavaScript: start the request, send the files one after the other, then hand it over. */

  public function start(#[\SensitiveParameter] string $secret): Response {
    return $this->guard($secret, 'send', function (array $c) {
      $r = $this->request;
      return Response::json(['id' => Portal::create($c, is_string($t = $r->body('text')) ? $t : '', $r->int('project_id'), $r->int('folder_id'), $r->int('files') > 0)]); }); }

  public function upload(#[\SensitiveParameter] string $secret, int $id): Response {
    return $this->guard($secret, 'upload', function (array $c) use ($id) {
      $f = $this->request->file('file');
      if (!$f) { return Response::json(['error' => 'This file is too large.'], (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 1048576 ? 413 : 422); }
      Portal::addFile($c, $id, $f);
      return Response::json(['ok' => true]); }); }

  public function send(#[\SensitiveParameter] string $secret, int $id): Response {
    return $this->guard($secret, 'send', function (array $c) use ($id) { Portal::send($c, $id, is_string($t = $this->request->body('text')) ? $t : null); return Response::json(['ok' => true]); }); } }
