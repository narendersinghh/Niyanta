<?php
namespace Modules\Mcp\Controllers;
use Core\{Controller, Response, Session};
use Modules\Mcp\Services\{Mcp, Tokens};

/** "AI apps (MCP)": each person's personal access tokens and connected apps, with setup help; Super Admins see and revoke everyone's. */
final class AppsController extends Controller {
  private const PAGE = ['styles' => ['css/mcp.css']];

  public function index(): Response {
    $uid = $this->uid();
    return $this->view('mcp::apps', ['title' => 'AI apps (MCP)', 'pats' => Tokens::pats($uid), 'apps' => Tokens::apps($uid), 'fresh' => Session::getFlash('mcp_token'), 'on' => Mcp::enabled(), 'writable' => Mcp::writable(), 'url' => Mcp::url()] + self::PAGE); }

  public function store(): Response {
    if (!Mcp::enabled()) { $this->flash('Connecting AI apps is switched off in this workspace.', 'error'); return $this->redirect('/account/ai-apps'); }
    try { [$plain] = Tokens::createPat($this->uid(), $this->request->str('name'), $this->request->int('days', 90)); }
    catch (\DomainException $e) { $this->flash($e->getMessage(), 'error'); return $this->redirect('/account/ai-apps'); }
    /* shown once on the next page, then only its hash exists */
    Session::flash('mcp_token', ['token' => $plain, 'name' => mb_substr($this->request->str('name'), 0, 100)]);
    $this->flash('Token created. Copy it now: it is shown only once.');
    return $this->redirect('/account/ai-apps#new-token'); }

  public function revokeToken(int $id): Response {
    $this->flash(Tokens::revokePat($id, $this->uid()) ? 'Token revoked. Apps using it are disconnected.' : 'That token was already revoked.');
    return $this->redirect('/account/ai-apps'); }

  public function revokeApp(int $id): Response {
    $this->flash(Tokens::revokeGrant($id, $this->uid()) ? 'App disconnected.' : 'That app was already disconnected.');
    return $this->redirect('/account/ai-apps'); }

  /** Super Admin: every active token and connected app in the workspace. */
  public function admin(): Response {
    return $this->view('mcp::admin', ['title' => 'AI apps (MCP)', 'pats' => Tokens::pats(null), 'apps' => Tokens::apps(null), 'on' => Mcp::enabled(), 'writable' => Mcp::writable(), 'url' => Mcp::url()] + self::PAGE); }

  public function adminRevokeToken(int $id): Response {
    $this->flash(Tokens::revokePat($id) ? 'Token revoked.' : 'That token was already revoked.');
    return $this->redirect('/admin/ai-apps'); }

  public function adminRevokeApp(int $id): Response {
    $this->flash(Tokens::revokeGrant($id) ? 'App disconnected.' : 'That app was already disconnected.');
    return $this->redirect('/admin/ai-apps'); } }
