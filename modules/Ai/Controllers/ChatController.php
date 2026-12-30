<?php
namespace Modules\Ai\Controllers;
use Core\{App, Audit, Controller, DB, Response};
use Modules\Ai\Services\{Actions, AiException, Assistant, Dictation, Tools, Writer};

/** JSON endpoints behind the chat drawer and the Goraiya button of text fields. Users only ever see their own conversations. */
final class ChatController extends Controller {
  /** /ai opens the drawer on the dashboard (optionally on a conversation). */
  public function index(): Response {
    $c = $this->request->int('c');
    return $this->redirect('/?ai=open'.($c > 0 ? '&c='.$c : '')); }

  public function conversations(): Response {
    $rows = DB::all('SELECT id, title, updated_at FROM ai_conversations WHERE user_id=? ORDER BY updated_at DESC, id DESC LIMIT 30', [$this->uid()]);
    return $this->json(['items' => array_map(static fn ($r) => ['id' => (int) $r['id'], 'title' => $r['title'], 'ago' => ago($r['updated_at'])], $rows)]); }

  /** The chat that holds the question a page asked just before it was left: {id} or {id: 0} when it never arrived. */
  public function asked(): Response { $k = $this->request->str('key'); return $this->json(['id' => $k === '' ? 0 : (int) DB::value('SELECT id FROM ai_conversations WHERE user_id=? AND asked=?', [$this->uid(), $k])]); }

  public function show(int $id): Response {
    $c = Assistant::conversation($this->user(), $id); [$busy, $failed] = Assistant::state($c);
    return $this->json(['id' => (int) $c['id'], 'title' => $c['title'], 'messages' => array_slice($this->messages($id), -80), 'pending' => $busy, 'failed' => $failed]); }

  /** Asked every second or two while an answer is being written: {pending}, {failed} or {message}. */
  public function answer(int $id): Response {
    [$busy, $failed] = Assistant::state(Assistant::conversation($this->user(), $id));
    if ($busy || $failed !== null) { return $this->json($busy ? ['pending' => true] : ['failed' => $failed]); }
    $m = $this->messages($id); $m = end($m);
    return $this->json(['message' => $m && $m['role'] === 'assistant' ? $m : null]); }

  private function messages(int $id): array {
    $msgs = []; $tools = []; $cards = Actions::forMessages($this->uid(), $id);
    foreach (DB::all('SELECT id, role, content, tool_name, created_at FROM ai_messages WHERE conversation_id=? ORDER BY id LIMIT 400', [$id]) as $m) {
      if ($m['role'] === 'tool') { if (!Actions::exists((string) $m['tool_name'])) { $tools[] = $m['tool_name']; } continue; }
      $msgs[] = ['id' => (int) $m['id'], 'role' => $m['role'], 'content' => (string) $m['content'], 'tools' => $m['role'] === 'assistant' ? self::labels($tools) : [], 'actions' => $cards[(int) $m['id']] ?? [], 'at' => fdatetime($m['created_at'])];
      if ($m['role'] === 'assistant') { $tools = []; } }
    return $msgs; }

  public function chat(): Response {
    $text = (string) $this->request->input('message', '');
    if (mb_strlen($text) > 2000) { return $this->json(['error' => 'Please keep your message under 2000 characters.'], 422); }
    \Core\Session::release(); /* the answer can take a minute: the person's other tabs and polls must not wait on the session lock */
    ignore_user_abort(true); /* the person may leave or reload the page: the answer still goes into the chat */
    try { $job = Assistant::start($this->user(), $this->request->int('conversation_id') ?: null, $text, preg_match('/^[a-z0-9]{8,16}$/', $k = $this->request->str('key')) ? $k : ''); }
    catch (AiException $e) { return $this->failed($e); }
    $id = (int) $job['conv']['id'];
    if (App::defers()) {
      App::defer(static function () use ($job): void { try { Assistant::answer($job); } catch (AiException) { /* kept in the conversation, see Assistant::state */ } });
      return $this->json(['conversation' => ['id' => $id, 'title' => $job['conv']['title']], 'pending' => true]); }
    try { $r = Assistant::answer($job); }
    catch (AiException $e) { return $this->failed($e, $id); }
    return $this->json(['conversation' => ['id' => (int) $r['conversation']['id'], 'title' => $r['conversation']['title']], 'message' => ['id' => (int) $r['message']['id'], 'role' => 'assistant', 'content' => $r['message']['content'], 'tools' => self::labels($r['tools']), 'actions' => $r['actions'], 'at' => fdatetime($r['message']['created_at'])]]); }

  /** The button of a card: do the prepared change, or leave it. */
  public function confirm(int $id): Response { return $this->json(['action' => Actions::confirm($this->user(), $id)]); }
  public function cancel(int $id): Response { return $this->json(['action' => Actions::cancel($this->user(), $id)]); }

  /** Write, improve, shorten or correct a text of an editor. The answer is only shown, nothing is saved. */
  public function write(): Response {
    $in = []; foreach (['kind', 'do', 'ask', 'title', 'text', 'format'] as $k) { $v = $this->request->body($k, ''); $in[$k] = is_scalar($v) ? (string) $v : ''; }
    \Core\Session::release(); /* see chat() */
    try { $out = Writer::run($this->user(), $in); }
    catch (AiException $e) { return $this->failed($e); }
    return $this->json(['ok' => true, $in['format'] === 'text' ? 'text' : 'html' => $out]); }

  /** Spoken words as text (js/dictate.js, when the browser itself cannot do it). The recording is read from its temporary file and never kept. */
  public function dictate(): Response {
    $f = $this->request->file('audio');
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) { return $this->json(['error' => 'The recording did not arrive. Please try again.'], 422); }
    \Core\Session::release();
    try { return $this->json(['ok' => true, 'text' => Dictation::text($this->uid(), $f['size'] > Dictation::MAX_BYTES ? str_repeat(' ', Dictation::MAX_BYTES + 1) : (string) file_get_contents($f['tmp_name']), $this->request->str('lang'))]); }
    catch (AiException $e) { return $this->failed($e); } }

  private function failed(AiException $e, int $conv = 0): Response { return $this->json(['error' => $e->getMessage()] + ($conv ? ['conversation' => ['id' => $conv]] : []), match ($e->status) { 'blocked' => 429, 'disabled' => 503, 'invalid' => 422, default => 502 }); }

  public function destroy(int $id): Response {
    Assistant::conversation($this->user(), $id);
    DB::delete('ai_conversations', 'id=? AND user_id=?', [$id, $this->uid()]);
    Audit::log('ai.conversation.delete', 'ai_conversation', $id);
    return $this->json(['ok' => true]); }

  private static function labels(array $names): array { return array_values(array_unique(array_map([Tools::class, 'label'], array_filter($names)))); } }
