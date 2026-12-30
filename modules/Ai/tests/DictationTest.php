<?php
/** Dictation through Niyanta (POST /ai/dictate): who listens, the requests to the providers, limits, nothing stored, the switch. */
use Core\{DB, Settings};
use Modules\Ai\Services\{Dictation, ModelRegistry};

function dc_fx(array $models, string $role = 'employee'): int {
  static $ids = []; $ids[$role] ??= make_user($role, "speaker-$role@dcunit.test");
  foreach (['ai_models', 'rate_limits', 'ai_usage'] as $t) { DB::query("DELETE FROM $t"); }
  foreach ($models as $i => [$preset, $key]) { $p = ModelRegistry::PRESETS[$preset]; DB::insert('ai_models', ['label' => $preset, 'preset' => $preset, 'provider' => $p[1], 'base_url' => $p[2], 'model' => 'chat-model', 'api_key_enc' => $key ? ModelRegistry::encrypt($key) : null, 'is_default' => (int) !$i, 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]); }
  Settings::setMany(['ai.enabled' => '1', 'ai.dictation' => '1', 'ai.monthly_token_budget' => '0', 'ai.user_daily_requests' => '0']); act_as($ids[$role]); return $ids[$role]; }
function dc_wav(int $bytes = 32000): string { return 'RIFF'.pack('V', $bytes + 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', $bytes).str_repeat("\x10\x01", intdiv($bytes, 2)); }
/** Each answer: [code, json]. Requests are kept in $GLOBALS['dc_calls']. */
function dc_says(array ...$a): void {
  $GLOBALS['dc_calls'] = []; Dictation::$transport = static function (string $u, array $h, array|string $b, int $t) use (&$a): array { $GLOBALS['dc_calls'][] = [$u, $h, $b]; $x = count($a) > 1 ? array_shift($a) : $a[0]; return ['code' => $x[0], 'json' => $x[1], 'raw' => (string) json_encode($x[1])]; }; }
function dc_post(?string $wav, string $lang = 'en-IN'): array {
  $f = tempnam(sys_get_temp_dir(), 'dc'); file_put_contents($f, (string) $wav); $_FILES = $wav === null ? [] : ['audio' => ['name' => 'speech.wav', 'type' => 'audio/wav', 'tmp_name' => $f, 'error' => 0, 'size' => strlen($wav)]];
  $r = http('POST', '/ai/dictate', ['lang' => $lang]); $_FILES = []; unlink($f); return [$r->status(), json_decode($r->body(), true) ?? [$r->body()]]; }

return [
  'OpenRouter listens although Claude is the default; the words come back and nothing is stored' => function () {
    $uid = dc_fx([['anthropic', 'sk-ant'], ['openrouter', 'sk-or']]); assert_eq('OpenRouter', Dictation::via());
    dc_says([200, ['text' => "  Create a task\nfor Friday. ", 'usage' => ['seconds' => 1, 'cost' => 0.00001]]]); $wav = dc_wav();
    assert_eq([200, ['ok' => true, 'text' => 'Create a task for Friday.']], dc_post($wav)); [$u, $h, $b] = $GLOBALS['dc_calls'][0];
    assert_eq('https://openrouter.ai/api/v1/audio/transcriptions', $u); assert_true(in_array('Authorization: Bearer sk-or', $h, true), 'key');
    assert_eq(['model' => 'openai/whisper-large-v3-turbo', 'input_audio' => ['data' => base64_encode($wav), 'format' => 'wav'], 'language' => 'en'], $b);
    assert_eq([['feature' => 'dictation', 'status' => 'ok', 'user_id' => $uid, 'model' => 'openai/whisper-large-v3-turbo']], DB::all('SELECT feature, status, user_id, model FROM ai_usage'));
    dc_post($wav, 'mr-IN'); assert_eq(['openai/whisper-large-v3', 'mr'], [$GLOBALS['dc_calls'][1][2]['model'], $GLOBALS['dc_calls'][1][2]['language']], 'the stronger model for Marathi'); },

  'a model that is gone is replaced; other errors are plain and keep the key out of the log' => function () {
    dc_fx([['openrouter', 'sk-or']]); dc_says([404, ['error' => ['message' => 'No such model']]], [200, ['text' => 'Hello']]);
    assert_eq([200, 'Hello'], [($r = dc_post(dc_wav()))[0], $r[1]['text']]); assert_eq('openai/whisper-large-v3', $GLOBALS['dc_calls'][1][2]['model']);
    dc_says([402, ['error' => ['message' => 'no credit for sk-or']]]); [$st, $j] = dc_post(dc_wav()); assert_eq(502, $st); assert_true(!str_contains($j['error'], 'sk-or'), $j['error']); assert_eq(1, count($GLOBALS['dc_calls']));
    $e = (string) DB::value("SELECT error FROM ai_usage WHERE status='error'"); assert_true(str_contains($e, 'no credit for ***'), $e);
    dc_says([400, ['error' => ['message' => 'bad audio']]]); assert_eq([502, 'The recording could not be turned into text. Please try again.'], [($r = dc_post(dc_wav()))[0], $r[1]['error']]);
    dc_says([200, ['words' => []]]); assert_eq(502, dc_post(dc_wav())[0], 'an answer without text'); },

  'OpenAI and Groq get a form with a file, Gemini a chat message' => function () {
    dc_fx([['groq', 'gsk']]); dc_says([200, ['text' => 'Hi']]); $wav = dc_wav(); dc_post($wav, 'hi-IN'); [$u, $h, $b] = $GLOBALS['dc_calls'][0]; assert_eq('https://api.groq.com/openai/v1/audio/transcriptions', $u);
    preg_match('/boundary=(\w+)/', implode("\n", $h), $m); $p = explode('--'.$m[1], $b); assert_eq(6, count($p)); assert_true(str_contains($p[1], "name=\"model\"\r\n\r\nwhisper-large-v3\r\n") && str_contains($p[3], "name=\"language\"\r\n\r\nhi\r\n") && str_contains($p[4], 'filename="speech.wav"') && str_ends_with($p[4], "\r\n\r\n".$wav."\r\n"), 'form');
    dc_fx([['openai', 'sk']]); dc_says([200, ['text' => 'Hi']]); dc_post($wav); assert_true(!str_contains($GLOBALS['dc_calls'][0][2], 'name="language"'), 'finds the language itself');
    dc_fx([['gemini', 'g']]); dc_says([200, ['choices' => [['message' => ['content' => 'Namaste']]], 'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 3]]]); assert_eq('Namaste', dc_post($wav, 'hi-IN')[1]['text']);
    assert_eq(['chat-model', 'wav'], [$GLOBALS['dc_calls'][0][2]['model'], $GLOBALS['dc_calls'][0][2]['messages'][0]['content'][1]['input_audio']['format']]); assert_eq(40, (int) DB::value('SELECT input_tokens FROM ai_usage')); },

  'bad, long and empty recordings never reach the provider; limits, the switch and models that cannot listen' => function () {
    $uid = dc_fx([['openrouter', 'sk-or']]); dc_says([200, ['text' => 'x']]);
    assert_eq(422, dc_post(null)[0]); assert_eq(422, dc_post('<?php echo 1;')[0]); assert_eq(422, dc_post(dc_wav(4000100))[0]); assert_eq([200, ''], [($r = dc_post(dc_wav(4000)))[0], $r[1]['text']]); assert_eq([], $GLOBALS['dc_calls']);
    DB::query('DELETE FROM rate_limits'); for ($i = 0; $i < 15; $i++) { assert_eq(200, dc_post(dc_wav())[0], "try $i"); } assert_eq(429, dc_post(dc_wav())[0]);
    assert_eq(0, Modules\Ai\Services\Usage::userToday($uid), 'dictation does not use up the questions of the day');
    Settings::set('ai.dictation', '0'); assert_eq('', Dictation::via()); assert_eq('OpenRouter', Dictation::via(true)); DB::query('DELETE FROM rate_limits'); assert_eq(503, dc_post(dc_wav())[0]);
    dc_fx([['anthropic', 'a'], ['deepseek', 'b'], ['openai', '']]); assert_eq('', Dictation::via(), 'nobody can listen'); assert_eq(503, dc_post(dc_wav())[0]);
    $sa = dc_fx([['openrouter', 'sk-or']], 'super_admin'); assert_true(str_contains((string) http('GET', '/ai/settings')->body(), 'sent to OpenRouter and not kept'), 'settings say where the sound goes');
    http('POST', '/ai/settings', ['monthly_token_budget' => '0', 'user_daily_requests' => '0', 'max_output_tokens' => '1500']); assert_true(!Dictation::on(), 'switched off'); Settings::set('ai.dictation', '1'); Dictation::$transport = null; DB::query('DELETE FROM ai_models'); },
];
