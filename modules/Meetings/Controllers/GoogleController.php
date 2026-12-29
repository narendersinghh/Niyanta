<?php
namespace Modules\Meetings\Controllers;
use Core\{Controller, Crypto, ErrorLog, Response, Session};
use Modules\Meetings\Services\{Google, GoogleCalendar, GoogleError};

/** A member's own Google Calendar: connect (OAuth redirect and callback), refresh and disconnect. Everything here works on the signed-in member's connection only. */
final class GoogleController extends Controller {
  private const KEY = 'google_oauth';

  /** While a Super Admin is logged in as the member, only the real person may touch the connection. */
  private function personal(): void { if (!Google::personal()) { Session::forget(self::KEY); $this->abort(403, 'Only '.$this->user()['name'].' can connect, refresh or disconnect this Google Calendar.'); } }

  private function home(): string { return $this->can('meetings.use') ? '/meetings?tab=connections' : '/meetings/my'; }

  /** To Google's consent page. State and PKCE verifier stay in the session; they work once and for 10 minutes. */
  public function connect(): Response {
    $this->personal();
    $to = local_path($this->request->str('to'), $this->home());
    if (!Google::configured()) { $this->flash('Google Calendar is not set up for your company yet.', 'info'); return $this->redirect($to); }
    if (!Crypto::available()) { $this->flash('Google Calendar cannot be connected: the PHP sodium extension is switched off on the server.', 'error'); return $this->redirect($to); }
    $state = Crypto::token(24);
    [$url, $verifier] = Google::authUrl($state, (string) $this->user()['email']);
    Session::put(self::KEY, ['state' => $state, 'verifier' => $verifier, 'uid' => $this->uid(), 'at' => time(), 'to' => $to]);
    return $this->redirect($url); }

  public function callback(): Response {
    $this->personal();
    $s = Session::get(self::KEY); Session::forget(self::KEY);
    $to = is_array($s) ? local_path($s['to'] ?? '', $this->home()) : $this->home();
    if (!is_array($s) || (int) $s['uid'] !== $this->uid() || $s['at'] < time() - 600 || !hash_equals((string) $s['state'], $this->request->str('state'))) { $this->flash('That Google sign-in has expired. Please connect again.', 'error'); return $this->redirect($to); }
    $code = $this->request->str('code');
    if ($code === '') { $this->flash($this->request->str('error') === 'access_denied' ? 'Google Calendar was not connected.' : 'Google did not finish the sign-in. Please try again.', 'info'); return $this->redirect($to); }
    try { $email = Google::connect($this->uid(), $code, (string) $s['verifier']); }
    catch (GoogleError $e) { $this->flash($e->getMessage(), 'error'); return $this->redirect($to); }
    catch (\Throwable $e) { ErrorLog::record('server', 'exception', $e::class.': '.$e->getMessage(), $e->getFile(), $e->getLine(), [], 'GET /meetings/google/callback'); $this->flash('Google Calendar could not be connected. Please try again.', 'error'); return $this->redirect($to); } /* logged without the address: it holds the sign-in code */
    try { GoogleCalendar::sync(Google::row($this->uid()), true); } catch (GoogleError) { /* the scheduled job reads it in a few minutes */ }
    $this->flash('Google Calendar connected'.($email !== '' ? ' as '.$email : '').'.');
    return $this->redirect($to); }

  public function refresh(): Response {
    $this->personal();
    $c = Google::row($this->uid());
    if (!$c) { $this->flash('Connect Google Calendar first.', 'info'); return $this->back(); }
    try { GoogleCalendar::sync($c, true); $this->flash('Your calendar is up to date.'); }
    catch (GoogleError $e) { $this->flash($e->getMessage(), 'error'); }
    return $this->back(); }

  public function disconnect(): Response {
    $this->personal();
    Google::disconnect($this->uid());
    $this->flash('Google Calendar disconnected. Your tokens and calendar copy were deleted here.');
    return $this->back(); } }
