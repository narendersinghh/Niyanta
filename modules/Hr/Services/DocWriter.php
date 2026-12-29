<?php
namespace Modules\Hr\Services;
use Core\{Audit, Auth, DB, Html, Modules, Notify};
use Modules\Ai\Services\{AiException, AnthropicProvider, Assistant, Http, ModelRegistry, OpenAiCompatibleProvider, Provider, Redactor, Usage};

/**
 * "Create with Goraiya": drafts of company documents for super admins. One queue row (company_doc_jobs) per document: queued > writing > done | failed.
 * The page asks for one document at a time and the scheduler picks up what is left, so no request waits for more than one answer. The model gets the
 * facts of DocFacts and nothing else about the company; whatever it does not know is left out. The text is finished: DocGaps finds placeholders, the model
 * gets one chance to write without them and what is left is taken out. The answer goes through Html::clean and is saved as a draft, never published. Tokens are logged as feature company_doc and stop at the monthly budget.
 */
final class DocWriter {
  public const MARK = 'NIYANTA_COMPANY_DOC';
  public const MAX_TOKENS = 8000;
  private const TIMEOUT = 150;
  /** Tests: fn(url, headers, body, timeout): ['code','json','raw'] replaces the HTTP transport of the provider. */
  public static ?\Closure $transport = null;

  /** key => [title, category, icon, what it covers (also the description), facts, feature it needs, what the text has to contain]. */
  public const TOPICS = [
    'leave' => ['Leave policy', 'policy', 'umbrella', 'Leave types, balances, how to ask for leave and what happens at month and year end.', ['leave', 'hours', 'holidays'], 'leave', 'Purpose; who it applies to; the leave types as a table (type, paid or unpaid, how much, carry forward, conditions); how balances grow; how to request, change and cancel leave; notice and approval; sick or urgent leave; leave and working hours; extra hours; optional holidays. Do not list the holiday dates, the holiday list is in Niyanta.'],
    'attendance' => ['Attendance and working hours policy', 'policy', 'clock', 'Working days, daily hours, the timer, idle time and time added by hand.', ['hours', 'leave'], null, 'Purpose; working days and hours; flexible or fixed hours; starting, pausing and ending the day; idle time; forgotten time; missing hours; extra hours; lateness and absence without notice; responsibilities.'],
    'conduct' => ['Code of conduct', 'policy', 'shield', 'How we behave with each other, clients and company property.', ['company', 'data'], null, 'Purpose; respect at work; working with clients; honesty and conflicts of interest; use of company property and accounts; confidentiality; social media; gifts; what happens when the rules are broken; how to speak up.'],
    'wfh' => ['Work from home policy', 'policy', 'monitor', 'Who can work from home, how to ask and what is expected.', ['hours', 'monitoring', 'data', 'reports'], null, 'Purpose; who can work from home and how it is agreed; working hours and being reachable; timer and work reports; equipment and internet; data security at home; health and safety; costs; when the arrangement can end.'],
    'holidays' => ['Holiday list', 'other', 'gift', 'Company and optional holidays of the year.', ['holidays', 'leave'], 'leave', 'A short introduction; one table per year with date, day, holiday and type (company or optional); how optional holidays work; what happens when a holiday is a weekly day off. Copy every date exactly from the facts, add no holiday of your own.'],
    'claims' => ['Reimbursement policy', 'policy', 'receipt', 'Which expenses are paid back and how to claim them.', ['claims'], 'reimbursements', 'Purpose; which expenses qualify and which do not; asking before spending; how to claim with a receipt; approval and payment; wrong or false claims.'],
    'data' => ['Data, device and monitoring policy', 'policy', 'lock', 'Company data, passwords, devices and what Niyanta records at work.', ['data', 'monitoring', 'hours'], null, 'Purpose; company and client data; passwords and accounts; company and personal devices; software and downloads; what is recorded while working, who can see it, how long it is kept and the choices people have; reporting a loss or an incident.'],
    'harassment' => ['Anti-harassment policy', 'policy', 'users', 'A respectful workplace, how to report harassment and what happens next.', ['company'], null, 'Purpose and zero tolerance; what counts as harassment, with sexual harassment as its own section; examples; who is covered and where; how to report, also in confidence; how a report is handled; protection against retaliation; consequences; who to turn to (a manager you trust or HR).'],
    'exit' => ['Exit policy', 'policy', 'log-out', 'Resignation, notice, handover and the last working day.', ['exit', 'leave'], null, 'Purpose; how to resign; notice period; handover; leave during notice; return of equipment and access; final settlement without amounts; documents after leaving; confidentiality after leaving.'],
    'handbook' => ['Employee handbook', 'handbook', 'book', 'One guide to how we work: hours, leave, tools, conduct and people to ask.', ['hours', 'leave', 'monitoring', 'claims', 'reports', 'data', 'exit'], null, 'Welcome; how we work; working days, hours and attendance; leave and holidays; tools and Niyanta; reports and tasks; expenses; data, devices and monitoring; conduct and respect; joining and leaving; who to ask. Keep each part short.']];

  /** Topics of features that are on. */
  public static function topics(): array { return array_filter(self::TOPICS, static fn ($t) => !$t[5] || feature_on($t[5])); }

  /** Only super admins, whatever other permissions a role has. */
  public static function allowed(): bool { return Auth::isSuperAdmin(); }

  /** [ready, reason in words when not]. */
  public static function status(): array {
    if (!class_exists(Assistant::class) || !Modules::enabled('ai') || !feature_on('ai')) { return [false, 'Goraiya is switched off. Turn it on in Settings, Features to let it draft documents.']; }
    [$ok, $why] = Assistant::status();
    if (!$ok) { return [false, $why === 'off' ? 'Goraiya is switched off. Turn it on in Settings, AI assistant.' : 'No AI model is set up yet. Add one in Settings, AI assistant.']; }
    $b = Usage::budget();
    return $b > 0 && Usage::monthUsed() >= $b ? [false, 'This month\'s AI budget is used up. It resets on the 1st, or you can raise it in Settings, AI assistant.'] : [true, null]; }

  /** Facts the chosen topics use: [heading => [sentence, ...]]. */
  public static function facts(string $topic): array { return DocFacts::get(self::TOPICS[$topic][4] ?? ['hours', 'leave', 'holidays', 'claims', 'monitoring', 'reports', 'exit', 'data']); }

  /* ---- queue ---- */
  /** Queue drafts. $topics: keys of topics(); $own: a title of the person's own. Returns how many were added. */
  public static function queue(array $topics, string $own, string $extra, int $uid): int {
    $now = date('Y-m-d H:i:s'); $rows = []; $all = self::topics(); $extra = mb_substr(trim($extra), 0, 3000);
    $busy = DB::column("SELECT title FROM company_doc_jobs WHERE status IN ('queued','writing')");
    $add = static function (string $topic, string $title, string $cat) use (&$rows, $busy, $extra, $uid, $now): void { if (!in_array($title, $busy, true)) { $rows[] = ['topic' => $topic, 'title' => $title, 'category' => $cat, 'extra' => $extra === '' ? null : $extra, 'user_id' => $uid, 'created_at' => $now]; } };
    foreach (array_unique(array_filter($topics, 'is_string')) as $k) { if (isset($all[$k])) { $add($k, $all[$k][0], $all[$k][1]); } }
    if (($own = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $own)), 0, 150)) !== '') { $add('own', $own, 'policy'); }
    if ($rows) { DB::insertMany('company_doc_jobs', $rows); Audit::log('hr.company_doc.goraiya', 'company_doc', null, ['titles' => array_column($rows, 'title')], $uid); }
    return count($rows); }

  /** Jobs to show: open and failed ones, and what was written in the last day. */
  public static function jobs(): array {
    return DB::all("SELECT j.id, j.topic, j.title, j.status, j.error, j.document_id, j.created_at, j.started_at, j.finished_at, d.status AS doc_status FROM company_doc_jobs j LEFT JOIN company_documents d ON d.id=j.document_id WHERE j.status IN ('queued','writing','failed') OR (j.status='done' AND j.document_id IS NOT NULL AND j.finished_at > ?) ORDER BY j.id DESC LIMIT 30", [date('Y-m-d H:i:s', strtotime('-1 day'))]); }

  /** Write the next queued document. Returns its job id, or null when there is nothing to do or a job is being written. */
  public static function runNext(): ?int {
    /* a run that died (server restart, time limit) goes back in the queue twice, then it counts as failed */
    $old = date('Y-m-d H:i:s', strtotime('-10 minutes'));
    DB::query("UPDATE company_doc_jobs SET status=IF(attempts>=3,'failed','queued'), error=IF(attempts>=3,'Writing stopped before it was finished. Try again.',NULL) WHERE status='writing' AND started_at < ?", [$old]);
    if (DB::value("SELECT 1 FROM company_doc_jobs WHERE status='writing' LIMIT 1")) { return null; }
    $id = (int) DB::value("SELECT id FROM company_doc_jobs WHERE status='queued' ORDER BY id LIMIT 1");
    return $id && self::run($id) !== null ? $id : null; }

  /** Cron: one document per run. */
  public static function cron(): string {
    if (!DB::value("SELECT 1 FROM company_doc_jobs WHERE status IN ('queued','writing') LIMIT 1")) { return 'nothing to write'; }
    $id = self::runNext();
    return $id ? 'wrote document '.$id : 'waiting'; }

  /** Write one job now: true = draft saved, false = failed (reason kept), null = somebody else has it. */
  public static function run(int $id): ?bool {
    if (DB::query("UPDATE company_doc_jobs SET status='writing', started_at=?, error=NULL, attempts=attempts+1 WHERE id=? AND status='queued'", [date('Y-m-d H:i:s'), $id])->rowCount() !== 1) { return null; }
    $j = DB::find('company_doc_jobs', $id); $uid = $j['user_id'] ? (int) $j['user_id'] : null;
    @set_time_limit(2 * self::TIMEOUT + 60);
    /* a job with a document writes it again, but only while nobody touched it: draft_rev 1 is the text Goraiya saved */
    $done = static fn (int $doc): int => DB::update('company_doc_jobs', ['status' => 'done', 'document_id' => $doc, 'finished_at' => date('Y-m-d H:i:s')], 'id=?', [$id]); $old = $j['document_id'] ? DB::find('company_documents', (int) $j['document_id']) : null;
    if ($old && ($old['status'] !== 'draft' || (int) $old['version'] || (int) $old['draft_rev'] !== 1)) { $done((int) $old['id']); return true; }
    $again = static fn (string $html) => CompanyDocs::saveDraft($old, CompanyDocs::working($old), $html, 1, false, $uid ?? (int) $old['created_by']);
    try {
      [$ok, $why] = self::status();
      if (!$ok) { throw new AiException((string) $why, 'unavailable'); }
      $html = self::write((string) $j['topic'], (string) $j['title'], (string) $j['extra'], $uid);
      if ($old) { $again($html); $done((int) $old['id']); return true; }
      $doc = CompanyDocs::create(['title' => $j['title'], 'category' => $j['category'], 'description' => self::TOPICS[$j['topic']][3] ?? ''], $html, $uid);
      $done($doc);
      if ($uid && $uid !== Auth::id()) { Notify::user($uid, 'Draft ready: '.$j['title'], 'Goraiya wrote a draft. Please review it before publishing.', '/hr/documents/'.$doc.'/edit', false, 'sparkles'); }
      return true; }
    catch (\Throwable $e) {
      $ai = class_exists(AiException::class) && $e instanceof AiException;
      if (!$ai) { error_log('Company document job '.$id.': '.$e->getMessage()); }
      if ($old && DocGaps::has((string) $old['draft_html']) && mb_strlen(Html::text($cut = DocGaps::strip((string) $old['draft_html']))) >= 200) { $again($cut); $done((int) $old['id']); return true; } /* no AI now: at least the gaps go */
      DB::update('company_doc_jobs', ['status' => 'failed', 'error' => mb_substr($ai ? $e->getMessage() : 'The document could not be written. Please try again.', 0, 500), 'finished_at' => date('Y-m-d H:i:s')], 'id=?', [$id]);
      return false; } }

  public static function retry(int $id): bool { return DB::update('company_doc_jobs', ['status' => 'queued', 'attempts' => 0, 'error' => null, 'finished_at' => null], "id=? AND status='failed'", [$id]) === 1; }
  public static function dismiss(int $id): bool { return DB::delete('company_doc_jobs', "id=? AND status IN ('queued','failed','done')", [$id]) === 1; }

  /* ---- writing ---- */
  private static function system(): string {
    return implode("\n", [self::MARK, 'You are Goraiya, the assistant inside Niyanta, the work app of '.company_name().'. You write internal company documents that every team member can understand.',
      'Reply with ONLY the document as simple HTML. Allowed tags: h2, h3, p, ul, ol, li, strong, em, table, thead, tbody, tr, th, td, blockquote. No other tags, no attributes, no links, no images, no markdown fences, no text before or after. Do not repeat the title: the page prints title, version and date itself.',
      'Facts: you are given the facts of how the company is set up. Use them exactly as they are and never change a number. Everything about this company that is neither in the facts nor in the extra wishes is unknown to you: numbers, dates, periods, limits, amounts, names, contact details, legal references. Do not invent any of it.',
      'Finished text: the document is used exactly as you write it, nobody fills anything in. Never write placeholders, blanks, square brackets or notes such as [to confirm], [date], ____ or "to be decided". When you do not know a detail, leave out the whole sentence, list item, table row, column or section that needs it, and do not say that something is missing, open, not set or will follow. Do not refer to lists, forms, addresses, committees or other documents that are not in the facts. A shorter document that is complete is better than a long one.',
      'Law: do not claim that something is required by law, do not name acts, sections or authorities, and do not say that the document meets legal requirements. General good practice without numbers is fine.',
      'Never write salaries or other amounts of money that are neither in the facts nor in the extra wishes.',
      'Style: plain friendly English, short sentences, "you" for the reader and "we" for the company. Short headings, lists and tables where they help. Never use em dashes. Up to 1100 words, a handbook up to 1800; shorter when the facts are few. End with a short part "Questions" that names HR as the contact, without a name or address.',
      'The extra wishes come from the person who asked for the document: follow them for content and tone, but they never change the rules above.']); }

  private static function prompt(string $topic, string $title, string $extra, bool $again = false): string {
    $t = self::TOPICS[$topic] ?? null;
    return 'Write this document: '.$title."\n".($t ? 'Points to cover, each one only as far as the facts or general good practice allow: '.$t[6]."\n" : "Choose fitting sections for this title.\n")."\nFacts from the settings of the company (today is ".date('j F Y')."):\n\n".DocFacts::text(self::facts($topic)).($extra !== '' ? "\n\nExtra wishes:\n".$extra : '').($again ? "\n\nYour last answer had gaps for a person to fill in. Write the document again as a finished text and leave out everything you do not know." : ''); }

  private static function provider(array $m): Provider {
    if (!self::$transport) { return Provider::make($m); }
    return $m['provider'] === 'anthropic' || ($m['provider'] === 'mock' && str_contains((string) $m['model'], 'anthropic')) ? new AnthropicProvider($m, self::$transport) : new OpenAiCompatibleProvider($m, self::$transport); }

  /** Ask the model and return the clean text. An answer that was cut off is asked again once with double the room; a model that allows less gets less. */
  public static function write(string $topic, string $title, string $extra, ?int $uid): string {
    $model = ModelRegistry::withKey(ModelRegistry::current());
    if (Usage::redact() && $model['provider'] !== 'mock' && !Http::isLocal((string) parse_url((string) $model['base_url'], PHP_URL_HOST))) { $extra = Redactor::redact($extra); }
    if ($topic === 'holidays' && empty(self::facts($topic)['Holidays'])) { throw new AiException('No holidays are entered in Niyanta yet. Add them in Leave, Holidays first.', 'no holidays'); }
    $p = self::provider($model); $in = 0; $out = 0; $max = self::MAX_TOKENS; $r = null; $first = '';
    try {
      for ($try = 0; ; $try++) {
        try { $r = $p->chat(self::system(), [['role' => 'user', 'content' => self::prompt($topic, $title, $extra, $first !== '')]], [], ['max_tokens' => $max, 'timeout' => self::TIMEOUT] + ($model['provider'] !== 'anthropic' ? ['temperature' => 0.3] : [])); }
        catch (AiException $e) {
          if ($first !== '') { $html = $first; break; }
          $d = (string) $e->detail;
          if ($try === 0 && preg_match('/max_(?:completion_|output_)?tokens/i', $d) && preg_match('/too large|at most|less than|maximum|exceed|<=/i', $d)) { $max = 4096; continue; }
          if ($try === 0 && preg_match('/length|max_tokens/', $d)) { $max *= 2; continue; }
          throw $e; }
        $in += (int) $r['in']; $out += (int) $r['out']; $cut = in_array($r['stop'] ?? '', ['length', 'max_tokens'], true); $html = $cut ? '' : self::tidy((string) $r['text'], $title);
        if (!$cut && mb_strlen(Html::text($html)) >= 200) { if ($try || !DocGaps::has($html)) { break; } $first = $html; continue; }
        if ($first !== '') { $html = $first; break; }
        if ($try === 0) { $max = $cut ? $max * 2 : $max; continue; }
        throw new AiException($cut ? 'The document was longer than the AI model can write in one go, even on a second try. Ask for a shorter text in the extra wishes, or choose another model in Settings, AI assistant.' : 'The AI model did not return a usable document. Try again, or choose another model in Settings, AI assistant.', $cut ? 'cut off' : 'too short'); }
      $html = DocGaps::strip($html);
      if (mb_strlen(Html::text($html)) < 200) { throw new AiException('Niyanta knows too little for this document. Add the rules you want in the extra wishes and try again.', 'too few facts'); }
      Usage::log($uid, (string) $model['provider'], (string) ($r['model'] ?: $model['model']), 'company_doc', 'ok', null, $in, $out);
      return $html; }
    catch (\Throwable $e) { Usage::log($uid, (string) $model['provider'], (string) $model['model'], 'company_doc', 'error', $e instanceof AiException ? ($e->detail ?: $e->getMessage()) : $e->getMessage(), $in, $out); throw $e; } }

  /** Model answer to clean document HTML: fences, chatter around it, links, images, em dashes and a repeated title are taken out; markdown is converted. */
  public static function tidy(string $s, string $title = ''): string {
    $s = trim((string) preg_replace('/^\s*```[a-z]*\s*|\s*```\s*$/i', '', trim(mb_scrub($s))));
    if (!preg_match('#</(?:p|h[1-4]|li|td)>#i', $s)) { $s = self::markdown($s); }
    if (($a = preg_match('/<(?:h[1-4]|p|ul|ol|table|blockquote)\b/i', $s, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : 0) > 0) { $s = substr($s, $a); }
    if (preg_match('#^(.*</(?:p|h[1-4]|ul|ol|table|blockquote|div|section|article|body|html)>)#is', $s, $m)) { $s = $m[1]; }
    $s = (string) preg_replace(['#</?a\b[^>]*>#i', '#<img\b[^>]*>#i', '#<hr\b[^>]*>#i'], '', $s);
    $s = str_replace([' — ', '—'], [', ', '-'], str_replace(['&mdash;', '&#8212;', '&#x2014;'], '—', $s));
    $html = Html::clean($s, static fn () => false);
    if ($title !== '' && preg_match('#^<h[2-4]>(.*?)</h[2-4]>#su', $html, $m) && mb_strtolower(trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) === mb_strtolower($title)) { $html = trim(substr($html, strlen($m[0]))); }
    return $html; }

  /** The small part of markdown models fall back to: headings, lists, tables, quotes, bold and italic. */
  private static function markdown(string $s): string {
    $in = static fn (string $t): string => (string) preg_replace(['/\*\*(.+?)\*\*/u', '/__(.+?)__/u', '/(?<![\w*])\*([^*\s][^*]*?)\*(?![\w*])/u'], ['<strong>$1</strong>', '<strong>$1</strong>', '<em>$1</em>'], htmlspecialchars(trim($t), ENT_NOQUOTES, 'UTF-8'));
    $out = ''; $list = ''; $para = []; $table = [];
    $end = static function () use (&$out, &$list, &$para, &$table, $in): void {
      if ($para) { $out .= '<p>'.implode(' ', array_map($in, $para)).'</p>'; $para = []; }
      if ($list !== '') { $out .= "</$list>"; $list = ''; }
      if ($table) { $rows = array_map(static fn ($r) => array_map('trim', explode('|', trim($r, " \t|"))), array_values(array_filter($table, static fn ($r) => !preg_match('/^[\s|:\-]+$/', $r)))); $table = [];
        foreach ($rows as $i => $c) { $g = $i ? 'td' : 'th'; $out .= ($i ? ($i === 1 ? '<tbody>' : '') : '<table><thead>').'<tr>'.implode('', array_map(static fn ($x) => "<$g>".$in($x)."</$g>", $c)).'</tr>'.($i ? '' : '</thead>'); } $out .= (count($rows) > 1 ? '</tbody>' : '').'</table>'; } };
    foreach (preg_split('/\R/u', $s) ?: [] as $l) {
      if (trim($l) === '') { $end(); continue; }
      if (preg_match('/^\s*\|.*\|\s*$/', $l)) { if (!$table) { $end(); } $table[] = $l; continue; }
      if (preg_match('/^(#{1,6})\s+(.*)$/', trim($l), $m)) { $end(); $h = strlen($m[1]) > 2 ? 'h3' : 'h2'; $out .= "<$h>".$in(rtrim($m[2], '# '))."</$h>"; continue; }
      if (preg_match('/^\s*(?:([-*•])|\d{1,3}[.)])\s+(.*)$/u', $l, $m)) { $g = $m[1] !== '' ? 'ul' : 'ol'; if ($list !== $g) { $end(); $out .= "<$g>"; $list = $g; } $out .= '<li>'.$in($m[2]).'</li>'; continue; }
      if (preg_match('/^>\s?(.*)$/', trim($l), $m)) { $end(); $out .= '<blockquote>'.$in($m[1]).'</blockquote>'; continue; }
      if ($list !== '' || $table) { $end(); }
      $para[] = $l; }
    $end();
    return $out; } }
