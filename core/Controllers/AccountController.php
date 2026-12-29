<?php
namespace Core\Controllers;
use Core\{Audit, Auth, Controller, DB, Response, Storage, ValidationException};

final class AccountController extends Controller {
  /** With HR records on, this is the Login & security section of the own employee page. */
  public function edit(): Response {
    $u = $this->user(); $head = null; $page = \Modules\Hr\Services\ProfilePage::class;
    if (profile_url() !== '/account' && class_exists($page)) { $head = $page::head($page::person((int) $u['id']), $page::record((int) $u['id']), 'account'); }
    return $this->view('account/edit', ['title' => 'My account', 'u' => $u, 'head' => $head, 'styles' => $head ? ['css/hr.css'] : []]); }

  public function update(): Response {
    $d = $this->validate(['name' => 'required|max:150', 'phone' => 'nullable|phone', 'whatsapp' => 'nullable|phone'], ['whatsapp' => 'WhatsApp number']);
    DB::update('users', $d + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$this->uid()]);
    Audit::log('account.update', 'user', $this->uid());
    $this->flash('Profile updated.');
    return $this->back(); }

  public function password(): Response {
    $row = DB::first('SELECT password_hash FROM users WHERE id=?', [$this->uid()]);
    if (!password_verify((string) $this->request->input('current_password'), $row['password_hash'])) { $this->flash('Current password is incorrect.', 'error'); return $this->back(); }
    $p = (string) $this->request->input('password');
    if ($e = Auth::validatePassword($p)) { $this->flash($e, 'error'); return $this->back(); }
    if ($p !== $this->request->input('password_confirmation')) { $this->flash('Passwords do not match.', 'error'); return $this->back(); }
    DB::update('users', ['password_hash' => Auth::hash($p)], 'id=?', [$this->uid()]);
    DB::delete('password_resets', 'user_id=?', [$this->uid()]);
    Auth::bumpSessions($this->uid());
    $dev = Auth::revokeDevices($this->uid()); $apps = Auth::revokeApps($this->uid());
    Auth::login($this->uid(), (int) DB::value('SELECT session_version FROM users WHERE id=?', [$this->uid()]));
    Audit::log('account.password_changed', 'user', $this->uid(), array_filter(['devices' => $dev, 'ai_apps' => $apps]));
    $this->flash('Password changed. Other sessions were signed out'.($dev ? ' and the desktop tracker has to sign in again.' : '.').($apps ? ' Connect your AI apps again under AI apps.' : ''));
    return $this->redirect('/account'); }

  public function theme(): Response {
    $t = $this->request->str('theme');
    if (!in_array($t, ['system', 'light', 'dark'], true)) { return $this->json(['ok' => false], 422); }
    DB::update('users', ['theme' => $t], 'id=?', [$this->uid()]);
    return $this->json(['ok' => true]); }

  public function avatar(): Response {
    $old = $this->user()['avatar'];
    if ($this->request->str('remove') === '1') { $path = null; }
    else { $f = $this->request->file('photo') ?? $this->request->file('avatar') ?? throw new ValidationException(['photo' => 'Choose an image.']); $path = Storage::avatar($f); }
    DB::update('users', ['avatar' => $path], 'id=?', [$this->uid()]);
    if ($old && $old !== $path) { @unlink(Storage::path($old)); }
    $this->flash($path ? 'Photo updated.' : 'Photo removed.');
    return $this->back(); }

  /** Avatars and client logos are private files; any signed-in user may view them. */
  public function showAvatar(string $file): Response {
    if (!preg_match('/^[a-f0-9]{32}\.(png|jpe?g|webp|gif)$/', $file)) { return Response::error(404, 'Not found'); }
    \Core\Session::release(); /* read-only: a page of avatars loads in parallel and must not queue on the session lock */
    $like = 'avatars/%/'.$file;
    $path = DB::value('SELECT avatar FROM users WHERE avatar LIKE ? LIMIT 1', [$like]);
    if (!$path) { try { $path = DB::value('SELECT logo FROM clients WHERE logo LIKE ? LIMIT 1', [$like]); } catch (\Throwable) { $path = null; } }
    if (!$path || !is_file(Storage::path($path))) { return Response::error(404, 'Not found'); }
    return Response::file(Storage::path($path), $file, null, true)->header('Cache-Control', 'private, max-age=86400'); } }
