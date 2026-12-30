<?php
use Core\{Auth, Csrf, Gate, Request, Session, Settings, View};

function e(mixed $v): string { return htmlspecialchars(is_array($v) ? '' : (string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function url(string $path = '/'): string { return Request::base().'/'.ltrim($path, '/'); }
/** A redirect target from user input that stays on this site: one leading slash, no scheme or host, no backslash, whitespace or control characters (browsers drop tabs and newlines, so "/\t/evil.example" would become "//evil.example"). Else $fallback. */
function local_path(mixed $p, string $fallback = '/'): string { return is_string($p) && preg_match('#^/(?![/\\\\])[^\\\\\s\x00-\x1f\x7f]*$#', $p) && strlen($p) <= 2000 ? $p : $fallback; }
function absolute_url(string $path = '/'): string {
  $base = rtrim((string) Core\App::config('app_url', ''), '/');
  if ($base === '') { $r = Request::current(); $base = ($r->isSecure() ? 'https' : 'http').'://'.($_SERVER['HTTP_HOST'] ?? 'localhost').Request::base(); }
  return str_starts_with($path, 'http') ? $path : $base.'/'.ltrim(preg_replace('#^'.preg_quote(Request::base(), '#').'#', '', $path), '/'); }
/** Versioned asset URL (?v=mtime, so .htaccess may cache it for a year); the stat is done once per asset per request (icon() calls this for every icon). */
function asset(string $path): string {
  static $cache = [];
  $path = ltrim($path, '/');
  if (!isset($cache[$path])) { $f = NY_ROOT.'/assets/'.$path; $cache[$path] = url('assets/'.$path).(is_file($f) ? '?v='.filemtime($f) : ''); }
  return $cache[$path]; }
function csrf_token(): string { return Csrf::token(); }
function csrf_field(): string { return '<input type="hidden" name="_token" value="'.e(Csrf::token()).'">'; }
function nonce(): string { return View::nonce(); }
function user(): ?array { return Auth::user(); }
function can(string $perm): bool { return Gate::allows($perm); }
function setting(string $k, mixed $d = null): mixed { return Settings::get($k, $d); }
function old(string $k, mixed $d = ''): mixed { $o = Session::getFlash('old', []); return $o[$k] ?? $d; }
function errors(): array { return Session::getFlash('errors', []); }
function error_for(string $k): string { $e = errors()[$k] ?? null; return $e ? '<div class="field-error">'.e($e).'</div>' : ''; }
function flash(string $msg, string $type = 'success'): void { Session::flash('toast', ['type' => $type, 'msg' => $msg]); }
function partial(string $name, array $data = []): string { return View::partial($name, $data); }
function selected(mixed $a, mixed $b): string { return !is_array($a) && !is_array($b) && (string) $a === (string) $b ? ' selected' : ''; }
function checked(mixed $v): string { return $v ? ' checked' : ''; }

/** Inline SVG icon from the sprite. */
function icon(string $name, string $class = ''): string { return '<svg class="ic '.e($class).'" aria-hidden="true"><use href="'.e(asset('img/icons.svg')).'#'.e($name).'"/></svg>'; }

/** Inline cartoon illustration (assets/img/illustrations/<name>.svg). */
function illus(string $name, string $class = ''): string {
  static $cache = [];
  $f = NY_ROOT.'/assets/img/illustrations/'.basename($name).'.svg';
  if (!isset($cache[$name])) { $cache[$name] = is_file($f) ? (string) file_get_contents($f) : ''; }
  return '<div class="illus '.e($class).'" aria-hidden="true">'.$cache[$name].'</div>'; }

function currency_symbol(): string { return (string) setting('general.currency_symbol', '₹'); }
function money(mixed $v, bool $symbol = true): string {
  $n = number_format((float) $v, 2, '.', setting('general.thousand_sep', ','));
  return $symbol ? currency_symbol().$n : $n; }
function fdate(?string $d, ?string $fmt = null): string { if (!$d || str_starts_with($d, '0000')) { return '-'; } return date($fmt ?? setting('general.date_format', 'd M Y'), strtotime($d)); }
function fdatetime(?string $d): string { return $d ? fdate($d, setting('general.date_format', 'd M Y').' '.setting('general.time_format', 'h:i A')) : '-'; }
function ftime(?string $d): string { return $d ? date(setting('general.time_format', 'h:i A'), strtotime($d)) : '-'; }
function hours(mixed $seconds): string { $s = (int) $seconds; return sprintf('%dh %02dm', intdiv($s, 3600), intdiv($s % 3600, 60)); }
function ago(?string $d): string {
  if (!$d) { return '-'; }
  $s = time() - strtotime($d);
  if ($s < 60) { return 'just now'; }
  foreach ([31536000 => 'y', 2592000 => 'mo', 604800 => 'w', 86400 => 'd', 3600 => 'h', 60 => 'm'] as $u => $l) { if ($s >= $u) { return intdiv($s, $u).$l.' ago'; } }
  return ''; }

function initials(string $name): string { $p = preg_split('/\s+/', trim($name)) ?: ['?']; return mb_strtoupper(mb_substr($p[0], 0, 1).(isset($p[1]) ? mb_substr($p[1], 0, 1) : '')); }
/** Avatar circle; colour derived from the name. */
function avatar(?string $name, ?string $img = null, string $size = ''): string {
  $name ??= '?';
  $palette = ['lav', 'peach', 'sky', 'lav', 'peach', 'pink'];
  $c = $palette[crc32($name) % count($palette)];
  if ($img) { return '<span class="avatar '.$size.'"><img src="'.e(url('avatar/'.basename($img))).'" alt="'.e($name).'" loading="lazy" decoding="async"></span>'; }
  return '<span class="avatar bg-'.$c.' '.$size.'" title="'.e($name).'">'.e(initials($name)).'</span>'; }

/** Avatar with a camera button that uploads a new photo (field "photo") to $action; a remove button when a photo is set. */
function avatar_upload(?string $name, ?string $img, string $action, string $size = 'xl'): string {
  $f = '<form method="post" action="'.e(url($action)).'" enctype="multipart/form-data" class="av-up">'.csrf_field();
  return $f.avatar($name, $img, $size).'<label class="av-up-btn" title="'.($img ? 'Change photo' : 'Add photo').'">'.icon('camera', 'sm').'<span class="sr">'.($img ? 'Change photo' : 'Add photo').'</span><input type="file" name="photo" accept="image/png,image/jpeg,image/webp" data-autosubmit hidden></label>'.($img ? '<button class="av-up-rm" name="remove" value="1" title="Remove photo" data-confirm="Remove this photo?">'.icon('x', 'sm').'<span class="sr">Remove photo</span></button>' : '').'</form>'; }

/** Icon colours of the side menu and the settings list, in turn: neighbours always differ, whatever features are on. */
function menu_color(int $i): string { return ['#0966F4', '#FE8A29', '#0FA38F', '#7C5CFF', '#EC4889', '#0597C7'][$i % 6]; }

/** Status pill with a colour mapped from common statuses. */
function badge(?string $status, ?string $label = null): string {
  $map = ['active' => 'mint', 'done' => 'mint', 'paid' => 'mint', 'approved' => 'mint', 'completed' => 'mint', 'accepted' => 'mint', 'present' => 'mint', 'success' => 'mint', 'finalized' => 'mint', 'won' => 'mint',
    'in_progress' => 'sky', 'sent' => 'sky', 'submitted' => 'sky', 'review' => 'lav', 'partial' => 'lemon', 'pending' => 'lemon', 'draft' => 'gray', 'todo' => 'gray', 'lead' => 'lav', 'on_hold' => 'lemon', 'planning' => 'lav',
    'overdue' => 'red', 'rejected' => 'red', 'cancelled' => 'red', 'failed' => 'red', 'inactive' => 'gray', 'absent' => 'red', 'urgent' => 'red', 'high' => 'peach', 'medium' => 'sky', 'low' => 'gray', 'expired' => 'red', 'lost' => 'red', 'half_day' => 'lemon', 'leave' => 'sky', 'holiday' => 'peach'];
  $s = (string) $status;
  return '<span class="pill pill-'.($map[$s] ?? 'gray').'">'.e($label ?? ucwords(str_replace('_', ' ', $s))).'</span>'; }

/** Pagination links preserving the current query string. */
function pager(array $p): string {
  if (($p['pages'] ?? 1) <= 1) { return ''; }
  $q = $_GET;
  $link = static function (int $n, string $label, bool $active = false, bool $disabled = false) use ($q): string {
    $q['page'] = $n; $al = $label === '&lsaquo;' ? ' aria-label="Previous page"' : ($label === '&rsaquo;' ? ' aria-label="Next page"' : '');
    return $disabled ? '<span class="pg disabled">'.$label.'</span>' : '<a class="pg'.($active ? ' active" aria-current="page' : '').'"'.$al.' href="?'.e(http_build_query($q)).'">'.$label.'</a>'; };
  $h = '<nav class="pager"><span class="muted">'.(int) $p['total'].' records</span><div>'.$link($p['page'] - 1, '&lsaquo;', false, $p['page'] <= 1);
  for ($i = max(1, $p['page'] - 2); $i <= min($p['pages'], $p['page'] + 2); $i++) { $h .= $link($i, (string) $i, $i === $p['page']); }
  return $h.$link($p['page'] + 1, '&rsaquo;', false, $p['page'] >= $p['pages']).'</div></nav>'; }

/** Number tile of the dashboard: number, label and an optional small line below ($bad: red). $num is trusted HTML. All tiles are built here so they stay the same size. */
function kpi_tile(string $color, string $icon, string $num, string $label, string $url, string $sub = '', bool $bad = false, string $title = ''): string {
  return '<a class="tile bg-'.$color.'" href="'.e(url($url)).'"'.($title !== '' ? ' title="'.e($title).'"' : '').'><span class="tile-ic">'.icon($icon).'</span><div><div class="num">'.$num.'</div><div class="lbl">'.e($label).'</div>'.($sub !== '' ? '<small class="tile-sub'.($bad ? ' bad' : '').'">'.e($sub).'</small>' : '').'</div></a>'; }

/** One dashboard "needs your attention" item as a list ([] when $n is 0): red = overdue or blocking, otherwise amber. */
function attention(int $n, string $one, string $many, string $url, string $icon, string $sub = '', bool $red = false): array {
  return $n > 0 ? [['n' => $n, 'label' => $n === 1 ? $one : $many, 'url' => $url, 'icon' => $icon, 'sub' => $sub, 'red' => $red]] : []; }

/** Empty state with illustration. */
function empty_state(string $title, string $text = '', string $illus = 'empty-box', string $actionHtml = ''): string {
  return '<div class="empty">'.illus($illus, 'empty-illus').'<h3>'.e($title).'</h3>'.($text ? '<p class="muted">'.e($text).'</p>' : '').$actionHtml.'</div>'; }

/** WhatsApp number of a person row: their own WhatsApp number, else their phone. */
function wa_number(array $u): ?string { return ($u['whatsapp'] ?? null) ?: ($u['phone'] ?? null); }
function wa_link(?string $phone, string $text = ''): string { $d = preg_replace('/\D+/', '', (string) $phone); return 'https://wa.me/'.$d.($text ? '?text='.rawurlencode($text) : ''); }
/** Count with its word: plural(1, 'task') = "1 task", plural(3, 'entry', 'entries') = "3 entries". */
function plural(int|float|string $n, string $one, string $many = ''): string { return $n.' '.((float) $n === 1.0 ? $one : ($many ?: $one.'s')); }
/** File size for people: "340 KB", "2.4 MB", "1.2 GB". */
function size_text(int|float $b): string { return $b >= 1073741824 ? round($b / 1073741824, 1).' GB' : ($b >= 1048576 ? round($b / 1048576, 1).' MB' : max($b > 0 ? 1 : 0, (int) round($b / 1024)).' KB'); }
function str_limit(?string $s, int $n = 80): string { $s = (string) $s; return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1).'…' : $s; }
function query_merge(array $add): string { return '?'.http_build_query(array_merge($_GET, $add)); }

/** Rows per page a list may show: ?per=N from the "Show" menu above a table (only these values, so a URL cannot ask for 100000 rows). */
const PER_PAGE = [10, 20, 30, 50, 100];
function per_page(int $default = 20, ?string $list = null): int {
  $n = (int) ($list !== null ? ui_pref($list, 'per', array_map('strval', PER_PAGE), '0') : ($_GET['per'] ?? 0));
  return in_array($n, PER_PAGE, true) ? $n : $default; }

/**
 * A list's display choice (grid/table layout, rows per page) remembered in a cookie for a year: ?$key= sets it, a reload
 * or a link without it keeps the last choice. Only the allowed values are ever stored or returned.
 */
function ui_pref(string $list, string $key, array $allowed, string $default): string {
  $ck = 'ny_'.preg_replace('/[^a-z0-9_]/', '', $list.'_'.$key); $v = $_GET[$key] ?? null;
  if (is_string($v) && in_array($v, $allowed, true)) {
    if (($_COOKIE[$ck] ?? null) !== $v && PHP_SAPI !== 'cli' && !headers_sent()) { /* CLI (tests): requests share one process, nothing is remembered */
      $r = \Core\Request::current();
      setcookie($ck, $v, ['expires' => time() + 31536000, 'path' => (\Core\Request::base() ?: '').'/', 'secure' => $r && $r->isSecure(), 'httponly' => true, 'samesite' => 'Lax']);
      $_COOKIE[$ck] = $v; }
    return $v; }
  $c = $_COOKIE[$ck] ?? null;
  return is_string($c) && in_array($c, $allowed, true) ? $c : $default; }

/** "Show [30] per page" select for a GET filter form (auto-submits; page resets to 1). */
function per_page_select(int $default = 20, ?string $list = null): string {
  $cur = per_page($default, $list); $o = ''; $ns = array_unique([...PER_PAGE, $default]); sort($ns);
  foreach ($ns as $n) { $o .= '<option value="'.$n.'"'.($n === $cur ? ' selected' : '').'>'.$n.'</option>'; }
  return '<label class="per-page" title="Rows per page"><span class="xs muted">Show</span><select name="per" data-autosubmit aria-label="Rows per page">'.$o.'</select></label>'; }

/** Product name is fixed; the customer's company identity is configurable. */
function app_name(): string { return 'Niyanta'; }
function company_name(): string {
  $n = trim((string) setting('company.name', ''));
  if ($n === '') { $legacy = trim((string) setting('branding.app_name', '')); $n = $legacy !== '' && $legacy !== 'Niyanta' ? $legacy : ''; }
  return $n !== '' ? $n : 'Your Company'; }
/** Uploaded company logo URL or null. */
function company_logo_url(): ?string { $l = setting('branding.logo'); return $l ? url('assets/uploads/branding/'.basename((string) $l)) : null; }
/** True when a product feature (core/features.php) is switched on. Use to hide cards, links and options of disabled features. */
function feature_on(string $feature): bool { return Core\Features::enabled($feature); }
/** False when the page at $path belongs to a switched-off module or feature (works in web, cron and tests). */
function route_on(string $path): bool {
  static $cli = null;
  $r = Core\App::router();
  if (!$r->hasRoutes()) { if (!$cli) { $cli = new Core\Router(); Core\Modules::registerRoutes($cli); } $r = $cli; }
  return $r->reachable($path); }

/** The signed-in person's profile: the employee page (Login & security is /account) when the employee directory is on, otherwise the account page. */
function profile_url(): string { return feature_on('employees') && can('hr.directory.view') ? '/hr/employees/'.(int) (user()['id'] ?? 0) : '/account'; }
