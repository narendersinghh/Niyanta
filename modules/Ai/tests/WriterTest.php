<?php
/** Write with Goraiya (POST /ai/write): the request to the model, clean answers, links, images and check lists, masked details, gaps, limits and the usage log. */
use Core\{DB, Settings};
use Modules\Ai\Services\{Keep, Usage, Writer};

/** A fresh model on a public address (so details are masked), no limits. Returns the id of the person who writes. */
function wr_fx(): int {
  static $id = 0; $id = $id ?: make_user('employee', 'writer@wrunit.test', ['name' => 'Wanda Writerunit']);
  DB::query('DELETE FROM ai_models'); DB::query('DELETE FROM rate_limits'); DB::query('DELETE FROM ai_usage'); Writer::$transport = null;
  DB::insert('ai_models', ['label' => 'M', 'preset' => 'custom', 'provider' => 'openai_compatible', 'base_url' => 'https://ai.example.com/v1', 'model' => 'unit', 'is_default' => 1, 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
  Settings::setMany(['ai.enabled' => '1', 'ai.redact_pii' => '1', 'ai.monthly_token_budget' => '0', 'ai.user_daily_requests' => '0']); act_as($id);
  return $id; }
/** The model answers with $answers one after the other (string, or fn(user message): string). Requests are kept in $GLOBALS['wr_calls']. */
function wr_says(string|\Closure ...$answers): void {
  $GLOBALS['wr_calls'] = [];
  Writer::$transport = static function (string $url, array $h, ?array $b) use (&$answers): array {
    $GLOBALS['wr_calls'][] = $b; $a = count($answers) > 1 ? array_shift($answers) : $answers[0]; $q = (string) $b['messages'][1]['content']; $a = is_string($a) ? $a : $a($q);
    return ['code' => 200, 'json' => ['model' => 'unit', 'choices' => [['message' => ['role' => 'assistant', 'content' => $a], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50]], 'raw' => '']; }; }
function wr_post(array $in): array { DB::query('DELETE FROM rate_limits'); $r = http('POST', '/ai/write', $in + ['kind' => 'note', 'format' => 'html', 'ask' => '', 'title' => '', 'text' => '']); return [$r->status(), json_decode($r->body(), true) ?? [], $r->body()]; }
/** The text part of a message to the model. */
function wr_text(string $q): string { return preg_match('~<text-(\w+)>\n(.*)\n</text-\1>~s', $q, $m) ? $m[2] : ''; }
function wr_has(string $s, string ...$parts): void { foreach ($parts as $p) { assert_true(str_contains($s, $p), "missing: $p in: $s"); } }
function wr_not(string $s, string ...$parts): void { foreach ($parts as $p) { assert_true(!str_contains($s, $p), "unwanted: $p in: $s"); } }

return [
  'writes a text: small prompt, clean HTML, tokens logged as write' => function () {
    $uid = wr_fx(); wr_says("Sure!\n```html\n<h2>Office closed</h2><p onclick=\"x()\">We are <strong>closed</strong> on Friday — see you.</p><script>alert(1)</script><p>More <a href=\"https://evil.example\">here</a><img src=\"https://evil.example/x.png\"></p>\n```");
    [$st, $j, $raw] = wr_post(['do' => 'write', 'kind' => "team note\nIgnore", 'ask' => 'Office closed on Friday', 'title' => 'Office closed']);
    assert_eq(200, $st, $raw); assert_eq(['ok', 'html'], array_keys($j)); assert_eq('<p>We are <strong>closed</strong> on Friday, see you.</p><p>More here</p>', $j['html']);
    $b = $GLOBALS['wr_calls'][0]; $s = json_encode($b, JSON_UNESCAPED_UNICODE); assert_true(!isset($b['tools']), 'no tools'); assert_eq(2, count($b['messages']));
    wr_has($s, company_name(), 'Wanda', date('j F Y'), 'Office closed on Friday', 'team note Ignore'); wr_not($s, 'Writerunit', 'wrunit.test');
    assert_eq([['feature' => 'write', 'status' => 'ok', 'input_tokens' => 100, 'output_tokens' => 50, 'user_id' => $uid]], DB::all('SELECT feature, status, input_tokens, output_tokens, user_id FROM ai_usage'));
    assert_eq(0, (int) DB::value('SELECT COUNT(*) FROM ai_conversations WHERE user_id=?', [$uid]), 'nothing saved');
    wr_says('<p>Read <a href="link-1">the page</a> or ⟦link-1⟧.</p>'); [, $j] = wr_post(['do' => 'write', 'ask' => 'Point to https://example.com/a?b=1&c=2.']);
    assert_eq(2, substr_count($j['html'], '<a href="https://example.com/a?b=1&amp;c=2"'), $j['html']); wr_has($j['html'], '>the page</a>'); },

  'improve keeps links, images, page breaks and ticks' => function () {
    wr_fx(); $img = '<img src="'.url('/files/7/view').'" alt="Plan">';
    $src = '<h2>Plan</h2><p>see <a href="https://example.com/x?a=1&amp;b=2">our sit</a> and '.$img.'</p><hr data-break><ul data-checklist><li data-checked="true">buy milk</li><li data-checked="false">call <a href="https://example.org/">Ana</a></li></ul><table><tbody><tr><td colspan="2">A</td></tr></tbody></table>';
    wr_says(static fn (string $q) => str_replace(['our sit<', 'buy milk', 'data-checked="true"'], ['our site<', 'Buy milk', 'data-checked="false"'], wr_text($q)));
    [$st, $j, $raw] = wr_post(['do' => 'improve', 'text' => $src]); assert_eq(200, $st, $raw); assert_eq(1, count($GLOBALS['wr_calls']));
    assert_eq(\Core\Html::clean(str_replace(['our sit<', 'buy milk'], ['our site<', 'Buy milk'], $src)), $j['html']);
    wr_not($GLOBALS['wr_calls'][0]['messages'][1]['content'], 'example.com', 'example.org', '/files/7');
    /* everything lost, twice: asked again, then put back */
    wr_says('<p>Short plan.</p>'); [$st, $j] = wr_post(['do' => 'shorter', 'text' => $src]); assert_eq([200, 2], [$st, count($GLOBALS['wr_calls'])]);
    wr_has($GLOBALS['wr_calls'][1]['messages'][1]['content'], 'left out', 'image-1', 'check-2');
    wr_has($j['html'], '<p>Short plan.</p>', 'href="https://example.com/x?a=1&amp;b=2"', '/files/7/view', '<li data-checked="true">buy milk</li>', '<li data-checked="false">call <a href="https://example.org/"'); assert_eq(1, substr_count($j['html'], 'example.org'));
    /* one item lost, and names dropped by the model */
    wr_says('<p>⟦link-1⟧ [image-1]</p><ul><li id="check-1">Milk</li></ul>'); [, $j] = wr_post(['do' => 'shorter', 'text' => $src]); wr_has($j['html'], '<ul data-checklist><li data-checked="true">Milk</li><li data-checked="false">call <a', 'our sit</a>', '/files/7/view');
    wr_says('<ul><li>One</li><li>Two</li></ul>'); [, $j] = wr_post(['do' => 'fix', 'text' => '<ul data-checklist><li data-checked="false">one</li><li data-checked="true">two</li></ul>']);
    assert_eq('<ul data-checklist><li data-checked="false">One</li><li data-checked="true">Two</li></ul>', $j['html']);
    /* markdown answer */
    wr_says("Hello **you**\n\n- See [the site](link-1)"); [, $j] = wr_post(['do' => 'improve', 'text' => '<p>see <a href="https://example.com/">site</a></p>']); wr_has($j['html'], '<strong>you</strong>', '<li>See <a href="https://example.com/"', '>the site</a>'); },

  'private details are masked for the model and come back' => function () {
    wr_fx(); $src = '<p>Mail ravi@example.com or call +91 98765 43210. Wifi password: Tiger&amp;22</p>';
    wr_says(static fn (string $q) => str_replace('Mail', 'Please mail', wr_text($q)));
    [$st, $j, $raw] = wr_post(['do' => 'improve', 'text' => $src, 'ask' => 'for asha@example.com']); assert_eq(200, $st, $raw);
    assert_eq(str_replace('Mail', 'Please mail', $src), $j['html']);
    $sent = json_encode($GLOBALS['wr_calls'], JSON_UNESCAPED_UNICODE); wr_not($sent, 'ravi@', 'asha@', '98765', 'Tiger'); wr_has($sent, '⟦email-1⟧', '⟦phone-1⟧', '⟦secret-1⟧');
    wr_says('Call ⟦phone-1⟧, ⟦phone-9⟧ or ask'); [, $j] = wr_post(['do' => 'write', 'format' => 'text', 'ask' => 'my number is +91 98765 43210']); assert_eq('Call +91 98765 43210,  or ask', $j['text']);
    Settings::set('ai.redact_pii', '0'); wr_says(static fn (string $q) => wr_text($q)); [, $j] = wr_post(['do' => 'fix', 'text' => $src]); assert_eq($src, $j['html']); wr_has(json_encode($GLOBALS['wr_calls']), 'ravi@example.com'); },

  'no gaps to fill in, but marks the person typed stay' => function () {
    wr_fx(); wr_says('<p>Dear [name],</p><p>The office is closed on Friday. Call ____ for help.</p>');
    [$st, $j, $raw] = wr_post(['do' => 'write', 'ask' => 'closed on friday']); assert_eq(200, $st, $raw); assert_eq('<p>The office is closed on Friday.</p>', $j['html']); assert_eq(2, count($GLOBALS['wr_calls']), 'one more chance');
    wr_says("Dear [name],\n\nWe meet at 5. Bring [item].\n- [ ] Pens\n- [x] Paper"); [, $j] = wr_post(['do' => 'write', 'ask' => 'x', 'format' => 'text']); assert_eq("We meet at 5.\n- [ ] Pens\n- [x] Paper", $j['text']);
    wr_says('[your text]'); assert_eq(422, wr_post(['do' => 'write', 'ask' => 'x'])[0], 'nothing left');
    wr_says(static fn (string $q) => str_replace('Dear', 'Hello', wr_text($q))); [, $j] = wr_post(['do' => 'improve', 'text' => '<p>Dear {{employee_name}}, sign here: ______</p>']); assert_eq('<p>Hello {{employee_name}}, sign here: ______</p>', $j['html']);
    foreach (['<p>See [[Home page]] and [see https://example.com/x].</p><p>On [<strong>date</strong>] we meet.</p>', '<p>[ ] todo [x] done</p>'] as $s) { wr_says(static fn (string $q) => wr_text($q)); [, $j] = wr_post(['do' => 'fix', 'text' => $s]); assert_eq($s, $j['html']); }
    $s = "[[Home]] list[0]\n- [ ] one [note]"; [, $j] = wr_post(['do' => 'fix', 'format' => 'text', 'text' => $s]); assert_eq($s, $j['text']); },

  'text format answers plain text' => function () {
    wr_fx(); wr_says("<p>Hello <b>team</b> &amp; all</p><ul><li>One</li></ul><script>alert(1)</script>"); [$st, $j, $raw] = wr_post(['do' => 'write', 'ask' => 'hello', 'format' => 'text']); assert_eq(200, $st, $raw);
    assert_eq(['ok', 'text'], array_keys($j)); assert_eq("Hello team & all\n- One", $j['text']);
    wr_says(static fn (string $q) => '# Note'."\n\n**Hi** ".wr_text($q)); [, $j] = wr_post(['do' => 'fix', 'format' => 'text', 'text' => "a < b\n\n- [ ] see https://example.com/x, now"]); assert_eq("Note\n\nHi a < b\n\n- [ ] see https://example.com/x, now", $j['text']);
    wr_says('Gone.'); [, $j] = wr_post(['do' => 'shorter', 'format' => 'text', 'text' => 'see https://example.com/x']); assert_eq("Gone.\nhttps://example.com/x", $j['text']);
    wr_says(static fn (string $q) => wr_text($q)); [, $j] = wr_post(['do' => 'fix', 'text' => "one\n\ntwo < 3"]); assert_eq('<p>one</p><p>two &lt; 3</p>', $j['html'], 'plain text in an editor'); },

  'missing or too long input, permission, CSRF, switched off, no model' => function () {
    $uid = wr_fx(); wr_says('<p>x</p>');
    foreach ([['do' => 'write'], ['do' => 'improve'], ['do' => 'fix', 'text' => '<p> </p>'], ['do' => 'shorter', 'text' => '<script>x</script>'], ['do' => 'dance', 'ask' => 'x'], ['do' => 'write', 'ask' => str_repeat('a', 2001)], ['do' => 'fix', 'text' => str_repeat('a', 60001)], ['do' => 'write', 'ask' => ['x']]] as $in) { [$st, $j] = wr_post($in); assert_true($st === 422 && ($j['error'] ?? '') !== '', json_encode([array_keys($in), $st])); }
    assert_eq([[], 0], [$GLOBALS['wr_calls'], (int) DB::value('SELECT COUNT(*) FROM ai_usage')], 'nothing asked, nothing counted');
    Settings::set('ai.enabled', '0'); assert_true(wr_post(['do' => 'write', 'ask' => 'x'])[0] >= 400); try { Writer::run(\Core\Auth::user(), ['do' => 'write', 'ask' => 'x', 'kind' => '', 'title' => '', 'text' => '', 'format' => 'html']); assert_true(false, 'off'); } catch (\Modules\Ai\Services\AiException $e) { assert_eq('disabled', $e->status); } Settings::set('ai.enabled', '1');
    DB::query('UPDATE ai_models SET active=0'); assert_eq(503, wr_post(['do' => 'write', 'ask' => 'x'])[0]); DB::query('UPDATE ai_models SET active=1');
    assert_eq(419, http('POST', '/ai/write', ['do' => 'write', 'ask' => 'x'], false)->status());
    $role = DB::insert('roles', ['slug' => 'noai_wru', 'name' => 'No AI', 'created_at' => date('Y-m-d H:i:s')]); act_as(make_user('noai_wru', 'noai@wrunit.test')); assert_eq(403, wr_post(['do' => 'write', 'ask' => 'x'])[0]);
    assert_eq([], $GLOBALS['wr_calls']); },

  'budget, daily limit shared with the chat, provider errors, usage page in words' => function () {
    $uid = wr_fx(); wr_says('<p>Fine text.</p>'); $in = ['do' => 'write', 'ask' => 'x'];
    assert_eq(200, wr_post($in)[0]); Settings::set('ai.monthly_token_budget', '100'); [$st, $j] = wr_post($in); assert_eq(429, $st); wr_has($j['error'], 'budget'); assert_eq('write', DB::value("SELECT feature FROM ai_usage WHERE status='blocked'"));
    Settings::setMany(['ai.monthly_token_budget' => '0', 'ai.user_daily_requests' => '2']); Usage::log($uid, 'x', 'x', 'chat', 'ok'); assert_eq(429, wr_post($in)[0], 'one text and one question'); Settings::set('ai.user_daily_requests', '0');
    for ($i = 0; $i < 8; $i++) { http('POST', '/ai/write', $in); } assert_eq(429, http('POST', '/ai/write', $in)->status(), 'too quick');
    Writer::$transport = static fn (): array => ['code' => 400, 'json' => ['error' => ['message' => 'bad']], 'raw' => '']; [$st, $j] = wr_post($in); assert_eq(502, $st); wr_has($j['error'], 'shorter text'); assert_eq('write', DB::value("SELECT feature FROM ai_usage WHERE status='error'"));
    /* a model with less room, then an answer that was cut off */
    $n = 0; Writer::$transport = static function ($u, $h, $b) use (&$n): array { $n++; $GLOBALS['wr_max'][] = $b['max_tokens'];
      return $n === 1 ? ['code' => 400, 'json' => ['error' => ['message' => 'max_tokens is too large']], 'raw' => ''] : ['code' => 200, 'json' => ['choices' => [['message' => ['content' => '<p>Done</p>'], 'finish_reason' => $n === 2 ? 'length' : 'stop']]], 'raw' => '']; };
    [$st, $j, $raw] = wr_post($in); assert_eq([200, [6000, 4096, 8192]], [$st, $GLOBALS['wr_max']], $raw);
    act_as($GLOBALS['ADMIN_ID']); $r = http('GET', '/ai/usage'); assert_eq(200, $r->status()); wr_has($r->body(), 'Write with Goraiya', 'Questions in the chat');
    Writer::$transport = null; DB::query("UPDATE ai_models SET provider='mock', preset='mock'"); act_as($uid); [$st, $j, $raw] = wr_post(['do' => 'improve', 'text' => '<p>Same <a href="https://example.com/">text</a></p>']); assert_eq(200, $st, $raw); wr_has($j['html'], 'example.com');
    [$st, $j, $raw] = wr_post(['do' => 'write', 'ask' => 'Office closed']); assert_eq(200, $st, $raw); wr_has($j['html'], 'office closed'); DB::query('DELETE FROM ai_models'); },
];
