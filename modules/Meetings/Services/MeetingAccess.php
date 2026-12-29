<?php
namespace Modules\Meetings\Services;
use Core\{DB, Gate, ValidationException};
use Modules\Crm\Services\ClientAccess;
use Modules\Projects\Services\ProjectAccess;

/**
 * Record-level access to meeting transcripts: managers (meetings.manage, Super Admin) see everything including the unmatched inbox;
 * everyone else sees transcripts they own or recorded with their own note-taker as well (meeting_copies), transcripts of clients they may see, and transcripts of client-less (internal) projects they may see.
 * Project managers (whoever holds meetings.use) also see the meetings of their team: owned by a team member, or with a team member invited (then not the
 * ones a Super Admin or HR organises, those may be about the person).
 */
final class MeetingAccess {
  public static function manager(array $u): bool { return ($u['role_slug'] ?? '') === 'super_admin' || Gate::allows('meetings.manage', $u); }

  private static array $teams = [];
  public static function flush(): void { self::$teams = []; }

  /** [team user ids, private organiser ids] of a project manager: everyone who reports to them (at any level) plus the members of the projects they manage. No Super Admins; other project managers and HR only when they report to them. */
  public static function team(array $u): array {
    if (!($me = (int) ($u['id'] ?? 0)) || !Gate::allows('meetings.use', $u)) { return [[], []]; }
    if (isset(self::$teams[$me])) { return self::$teams[$me]; }
    $under = []; $role = []; $private = []; $peer = [];
    foreach (DB::all("SELECT u.id, u.manager_id, r.slug, ".Gate::holdsSql().' AS lead FROM users u JOIN roles r ON r.id=u.role_id', ['meetings.use']) as $r) { $id = (int) $r['id']; $role[$id] = $r['slug']; $under[(int) $r['manager_id']][] = $id; if ($r['slug'] === 'super_admin' || Gate::hasRole(['id' => $id, 'role_slug' => $r['slug']], 'hr')) { $private[] = $id; $peer[$id] = 1; } elseif ($r['lead'] && ($r['slug'] !== 'employee' || Gate::extraRoles($id))) { $peer[$id] = 1; } }
    $team = []; $todo = [$me];
    while ($todo) { foreach ($under[array_pop($todo)] ?? [] as $id) { if ($id !== $me && !isset($team[$id]) && $role[$id] !== 'super_admin') { $team[$id] = 1; $todo[] = $id; } } }
    if (feature_on('projects')) { foreach (DB::column('SELECT DISTINCT pm.user_id FROM project_members pm JOIN projects p ON p.id=pm.project_id WHERE p.manager_id=?', [$me]) as $id) { if ((int) $id !== $me && !isset($peer[(int) $id])) { $team[(int) $id] = 1; } } }
    return self::$teams[$me] = [array_keys($team), $private]; }

  /** SQL for "a meeting of my team" as [' OR (...)', params], or ['', []] without a team. $owner / $activity: columns with the owner and the log entry id. */
  public static function teamSql(array $u, string $owner, string $activity): array {
    [$team, $private] = self::team($u);
    if (!$team) { return ['', []]; }
    $in = DB::in($team); $not = $private ? " AND COALESCE($owner,0) NOT IN ".DB::in($private) : '';
    return [" OR $owner IN $in OR (EXISTS (SELECT 1 FROM meeting_attendees mta WHERE mta.activity_id=$activity AND mta.user_id IN $in)$not)", [...$team, ...$team, ...$private]]; }

  private static function teamSees(array $u, int $owner, int $activity): bool {
    [$team, $private] = self::team($u);
    if (!$team) { return false; }
    return in_array($owner, $team, true) || ($activity && !in_array($owner, $private, true) && DB::value('SELECT 1 FROM meeting_attendees WHERE activity_id=? AND user_id IN '.DB::in($team).' LIMIT 1', [$activity, ...$team])); }

  /** [sql, params] limiting meeting_transcripts alias $a to visible rows. */
  public static function scope(array $u, string $a = 'mt'): array {
    if (self::manager($u)) { return ['1=1', []]; }
    [$cw, $cp] = ClientAccess::where($u, "$a.client_id");
    [$pw, $pp] = feature_on('projects') ? ProjectAccess::scope($u, "$a.project_id") : ['0=1', []];
    [$tw, $tp] = self::teamSql($u, "$a.owner_id", "$a.activity_id");
    [$team, $private] = self::team($u); $cs = ''; $cq = [];
    if ($team) { $cs = ' OR k.user_id IN '.DB::in($team).($private ? " AND COALESCE($a.owner_id,0) NOT IN ".DB::in($private) : ''); $cq = [...$team, ...$private]; }
    return ["($a.owner_id=? OR EXISTS (SELECT 1 FROM meeting_copies k WHERE k.transcript_id=$a.id AND (k.user_id=?$cs)) OR ($a.client_id IS NOT NULL AND $cw) OR ($a.client_id IS NULL AND $a.project_id IS NOT NULL AND $pw)$tw)", [(int) $u['id'], (int) $u['id'], ...$cq, ...$cp, ...$pp, ...$tp]]; }

  public static function canSee(array $u, array $t): bool {
    if (self::manager($u) || (int) ($t['owner_id'] ?? 0) === (int) $u['id'] || self::copy([(int) $u['id']], $t)) { return true; }
    if (!empty($t['client_id']) ? ClientAccess::canSee($u, (int) $t['client_id']) : !empty($t['project_id']) && feature_on('projects') && ProjectAccess::canSee($u, (int) $t['project_id'])) { return true; }
    if (self::teamSees($u, (int) ($t['owner_id'] ?? 0), (int) ($t['activity_id'] ?? 0))) { return true; }
    [$team, $private] = self::team($u);
    return $team && !in_array((int) ($t['owner_id'] ?? 0), $private, true) && self::copy($team, $t); }

  /** Did one of these members record the meeting with a note-taker of their own? $t needs its id. */
  private static function copy(array $uids, array $t): bool { return !empty($t['id']) && DB::value('SELECT 1 FROM meeting_copies WHERE transcript_id=? AND user_id IN '.DB::in($uids).' LIMIT 1', [(int) $t['id'], ...$uids]); }

  /** Sort, re-run the summary, create tasks from action items: whoever sees it and may write client logs, or its owner / a manager. */
  public static function canEdit(array $u, array $t): bool { return self::canSee($u, $t) && (self::manager($u) || (int) ($t['owner_id'] ?? 0) === (int) $u['id'] || Gate::allows('crm.clients.manage', $u) || self::copy([(int) $u['id']], $t)); }

  public static function canDelete(array $u, array $t): bool { return self::manager($u) || (int) ($t['owner_id'] ?? 0) === (int) $u['id']; }

  /** May the user put a log on this client / project (target of sorting or a manual upload)? */
  public static function canTarget(array $u, ?int $clientId, ?int $projectId): bool {
    if (!Gate::allows('crm.clients.manage', $u) || (!$clientId && !$projectId)) { return false; }
    if ($clientId && !ClientAccess::canSee($u, $clientId)) { return false; }
    return !$projectId || (feature_on('projects') && ProjectAccess::canSee($u, $projectId)); }
  /** Validated [client id, project id] for a new log / upload: the project decides the client; both must be visible and writable for $u. */
  public static function target(array $u, ?int $cid, ?int $pid, bool $required, string $missing = 'Pick a client, a project, or both.'): array {
    if ($pid) {
      $pr = feature_on('projects') ? DB::first('SELECT id, client_id FROM projects WHERE id=?', [$pid]) : null;
      if (!$pr) { throw new ValidationException(['project_id' => 'Pick one of your projects.']); }
      if ($cid && (int) $pr['client_id'] !== $cid) { throw new ValidationException(['project_id' => 'That project does not belong to the chosen client.']); }
      $cid = $pr['client_id'] ? (int) $pr['client_id'] : null; }
    if (!$cid && !$pid) { if ($required) { throw new ValidationException(['client_id' => $missing]); } return [null, null]; }
    if (!self::canTarget($u, $cid, $pid)) { throw new ValidationException(['client_id' => 'Choose one of your clients or projects.']); }
    return [$cid, $pid]; } }
