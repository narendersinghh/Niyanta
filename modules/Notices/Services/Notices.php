<?php
namespace Modules\Notices\Services;
use Core\{Auth, DB, Gate, Notify, View};
use Modules\Attendance\Services\Team;

/** Who reads and who writes notices, SOPs and guidelines. People with notices.manage write for everyone, team leads (notices.team) for their own team members. */
final class Notices {
  /** kind => [one, many, icon, colour, what it is for] */
  public const KINDS = ['notice' => ['Notice', 'Notices', 'megaphone', 'peach', 'News to know now'], 'sop' => ['SOP', 'SOPs', 'clipboard', 'sky', 'Steps to follow at work'], 'guide' => ['Guideline', 'Guidelines', 'book', 'mint', 'Rules and tips to keep in mind']];

  public static function manages(?array $u = null): bool { return Gate::allows('notices.manage', $u); }

  public static function writes(?array $u = null): bool { return Gate::any(['notices.manage', 'notices.team'], $u); }

  /** [sql, params]: notice alias n is meant for this person. */
  public static function forSql(int $uid): array {
    $lead = 'SELECT manager_id FROM users WHERE id=? AND manager_id IS NOT NULL'; $p = [$uid];
    if (feature_on('projects')) { $lead .= " UNION SELECT lp.manager_id FROM project_members lm JOIN projects lp ON lp.id=lm.project_id WHERE lm.user_id=? AND lp.manager_id IS NOT NULL AND lp.status IN ('active','on_hold')"; $p[] = $uid; }
    return ["(n.audience='all' OR (n.audience='team' AND n.created_by<>? AND n.created_by IN ($lead)) OR (n.audience='people' AND EXISTS (SELECT 1 FROM notice_people np WHERE np.notice_id=n.id AND np.user_id=?)))", [$uid, ...$p, $uid]]; }

  /** [sql, params]: notices the user may open: meant for them, written by them, or all with notices.manage. */
  public static function scope(array $u): array {
    if (self::manages($u)) { return ['1=1', []]; }
    [$w, $p] = self::forSql((int) $u['id']);
    return ['(n.created_by=? OR '.$w.')', [(int) $u['id'], ...$p]]; }

  public static function find(int $id, array $u): ?array {
    [$w, $p] = self::scope($u);
    return DB::first("SELECT n.*, a.name AS author, a.avatar AS author_avatar FROM notices n LEFT JOIN users a ON a.id=n.created_by WHERE n.id=? AND $w", [$id, ...$p]); }

  public static function canEdit(array $n, ?array $u = null): bool { $u ??= Auth::user(); return self::manages($u) || (self::writes($u) && (int) $n['created_by'] === (int) $u['id']); }

  /** id => name of the people the user may write for. */
  public static function people(array $u): array {
    if (self::manages($u)) { return DB::pairs("SELECT id, name FROM users WHERE status='active' ORDER BY name"); }
    $ids = Gate::allows('notices.team', $u) ? Team::ids((int) $u['id']) : [];
    return $ids ? DB::pairs('SELECT id, name FROM users WHERE id IN '.DB::in($ids).' ORDER BY name', $ids) : []; }

  /** [sql, params] for lists: $where on alias n, pinned on top, then the latest; is_new = meant for $uid, written by somebody else and not opened yet. */
  public static function listSql(int $uid, string $where, array $p): array {
    [$f, $fp] = self::forSql($uid);
    return ["SELECT n.id, n.kind, n.title, LEFT(n.body_text, 400) AS body_text, n.audience, n.pinned, n.created_by, n.created_at, n.updated_at, a.name AS author, (r.read_at IS NULL AND (n.created_by IS NULL OR n.created_by<>?) AND $f) AS is_new,
      (SELECT COUNT(*) FROM files f WHERE f.entity_type='notice' AND f.entity_id=n.id) AS files, (SELECT COUNT(*) FROM notice_people c WHERE c.notice_id=n.id) AS people
      FROM notices n LEFT JOIN users a ON a.id=n.created_by LEFT JOIN notice_reads r ON r.notice_id=n.id AND r.user_id=".$uid." WHERE $where ORDER BY n.pinned DESC, n.updated_at DESC, n.id DESC", [$uid, ...$fp, ...$p]]; }

  /** Notices of one person for the page of that person, limited to what the viewer may see. */
  public static function ofPerson(int $uid, array $viewer): array {
    [$w, $p] = self::forSql($uid);
    if ($uid !== (int) $viewer['id']) { [$s, $sp] = self::scope($viewer); $w .= ' AND '.$s; $p = [...$p, ...$sp]; }
    [$q, $p] = self::listSql($uid, $w, $p);
    return DB::all($q.' LIMIT 100', $p); }

  private static function newSql(int $uid): array {
    [$w, $p] = self::forSql($uid);
    return ["FROM notices n WHERE $w AND (n.created_by IS NULL OR n.created_by<>?) AND NOT EXISTS (SELECT 1 FROM notice_reads r WHERE r.notice_id=n.id AND r.user_id=?)", [...$p, $uid, $uid]]; }

  /** Notices the signed-in person has not opened yet. */
  public static function badge(): int { static $n = []; $id = (int) Auth::id(); if (!isset($n[$id])) { [$q, $p] = self::newSql($id); $n[$id] = (int) DB::value('SELECT COUNT(*) '.$q, $p); } return $n[$id]; }

  /** "Everyone", "Asha's team", "3 people". */
  public static function audience(array $n, ?int $me = null): string {
    return match ($n['audience']) { 'all' => 'Everyone', 'team' => (int) $n['created_by'] === (int) $me ? 'My team' : explode(' ', (string) ($n['author'] ?: 'Former'))[0]."'s team", default => (int) $n['people'] === 1 ? 'One person' : (int) $n['people'].' people' }; }

  /** Active people a notice is meant for, without its author. */
  public static function recipients(array $n): array {
    $ids = match ($n['audience']) { 'all' => array_map('intval', array_column(Gate::usersWith('notices.view'), 'id')), 'team' => $n['created_by'] ? Team::ids((int) $n['created_by']) : [], default => array_map('intval', DB::column("SELECT np.user_id FROM notice_people np JOIN users u ON u.id=np.user_id AND u.status='active' WHERE np.notice_id=?", [(int) $n['id']])) };
    return array_values(array_diff(array_unique($ids), [(int) $n['created_by']])); }

  /** Tell people in Niyanta (email only when switched on in the settings). */
  public static function tell(array $n, array $ids, bool $changed = false): void {
    $k = self::KINDS[$n['kind']][0]; $by = (string) (Auth::user()['name'] ?? ''); $me = (int) Auth::id();
    foreach ($ids as $id) { if ($id !== $me) { Notify::user($id, ($changed ? $k.' updated: ' : 'New '.($k === 'SOP' ? $k : lcfirst($k)).': ').$n['title'], ($by !== '' ? $by.': ' : '').str_limit(preg_replace('/\s+/u', ' ', (string) $n['body_text']), 160), '/notices/'.$n['id'], true, 'megaphone'); } } }

  public static function markRead(int $id, int $uid): void { DB::query('INSERT IGNORE INTO notice_reads (notice_id, user_id, read_at) VALUES (?,?,?)', [$id, $uid, date('Y-m-d H:i:s')]); }

  public static function fileAccess(array $u, int $id, array $file, string $mode = 'view'): bool { $n = self::find($id, $u); return $n && ($mode !== 'delete' || self::canEdit($n, $u)); }

  public static function widget(array $u): string {
    [$q, $p] = self::newSql((int) $u['id']);
    $rows = DB::all('SELECT n.id, n.kind, n.title, n.updated_at '.$q.' ORDER BY n.pinned DESC, n.updated_at DESC LIMIT 4', $p);
    return $rows ? View::partial('notices::partials/widget', ['rows' => $rows, 'n' => self::badge()]) : ''; }

  public static function search(string $q, array $u): array {
    if (!Gate::allows('notices.view', $u)) { return []; }
    [$w, $p] = self::scope($u); $like = DB::like($q);
    $rows = DB::all("SELECT n.id, n.kind, n.title FROM notices n WHERE (n.title LIKE ? OR n.body_text LIKE ?) AND $w ORDER BY n.title LIKE ? DESC, n.updated_at DESC LIMIT 6", [$like, $like, ...$p, $like]);
    return $rows ? ['Notices & guides' => array_map(static fn ($r) => ['title' => $r['title'], 'meta' => self::KINDS[$r['kind']][0], 'icon' => self::KINDS[$r['kind']][2], 'url' => '/notices/'.$r['id']], $rows)] : []; } }
