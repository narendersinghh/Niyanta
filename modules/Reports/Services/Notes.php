<?php
namespace Modules\Reports\Services;
use Core\{AlreadyDone, Audit, DB, Gate, Notify, View};
use Modules\Projects\Services\ProjectAccess;

/**
 * Notes written to a person from the reports, each about one thing: the performance of a period, one result, a project, client, task or meeting.
 * Only that person and holders of reports.view can read them. The notification and the dashboard card name what the note is about, never its
 * text or kind (a screen may be shared); the activity log keeps neither.
 */
final class Notes {
  public const TYPES = ['suggestion' => ['Suggestion', 'message', 'sky'], 'complaint' => ['Complaint', 'alert', 'peach'], 'idea' => ['Idea', 'sparkles', 'lav'], 'appreciation' => ['Appreciation', 'star', 'mint']];
  /** What a note can be about: [name, icon]. */
  public const SUBJECTS = ['performance' => ['Performance', 'trend-up'], 'stat' => ['Result', 'target'], 'project' => ['Project', 'folder'], 'client' => ['Client', 'building'], 'task' => ['Task', 'check-square'], 'meeting' => ['Meeting', 'calendar']];
  private const COLS = 'SELECT n.*, a.name AS author, a.avatar AS author_avatar, u.name AS person, u.avatar AS person_avatar FROM report_notes n LEFT JOIN users a ON a.id=n.author_id JOIN users u ON u.id=n.user_id';

  /** Newest notes about a person (report pages, reports.view only). */
  public static function about(int $uid, int $limit = 50): array { return DB::all(self::COLS.' WHERE n.user_id=? ORDER BY n.id DESC LIMIT '.max(1, $limit), [$uid]); }
  /** Newest notes about a project or a client (and that client's projects), to whomever they were written. */
  public static function on(string $kind, int $id, int $limit = 50): array { return DB::all(self::COLS.' WHERE n.'.($kind === 'project' ? 'project_id' : 'client_id').'=? ORDER BY n.id DESC LIMIT '.max(1, $limit), [$id]); }
  /** Unread notes per person for a list: [user id => n]. */
  public static function unreadBy(): array { return array_map('intval', DB::pairs('SELECT user_id, COUNT(*) FROM report_notes WHERE read_at IS NULL GROUP BY user_id')); }

  /** The person's own page, unread first. */
  public static function mine(array $u): array { return DB::paginate(self::COLS.' WHERE n.user_id=? ORDER BY n.read_at IS NOT NULL, n.id DESC', [(int) $u['id']], 20); }

  /**
   * What a note is about, from the dialog's value: performance, stat:<tile>, project|client|task|meeting:<id>. $on is the report page it was written on (members/6), which a
   * stat belongs to. The wording is built here from the real record or number, never taken from the browser. null = no such thing.
   */
  public static function subject(string $about, string $on, int $to, Period $p): ?array {
    [$kind, $key] = explode(':', $about, 2) + [1 => '']; $id = (int) $key; $o = ['subject' => $kind, 'subject_id' => null, 'label' => null, 'span' => null, 'project_id' => null, 'client_id' => null];
    if ($kind === 'performance') { return ['label' => 'Overall performance', 'span' => $p->label()] + $o; }
    if ($kind === 'stat') {
      if (!preg_match('#^(managers|members|projects|clients)/(\d+)$#', $on, $m) || !isset(Reports::tabs()[$m[1]]) || !$d = Reports::detail($m[1], (int) $m[2], $p)) { return null; }
      foreach (Tiles::detail($m[1], $d, $p) as $t) {
        if (Tiles::key($t[0]) !== $key) { continue; }
        $who = in_array($m[1], ['managers', 'members'], true) ? ((int) $m[2] === $to ? '' : ' ('.$d['row']['name'].')') : ' ('.$d['row']['name'].')';
        return ['label' => str_limit($t[0].': '.$t[1].$who, 250), 'span' => $p->label(), 'project_id' => $m[1] === 'projects' ? (int) $m[2] : null, 'client_id' => $m[1] === 'clients' ? (int) $m[2] : ($m[1] === 'projects' && $d['row']['client_id'] ? (int) $d['row']['client_id'] : null)] + $o; }
      return null; }
    $r = match ($kind) {
      'project' => feature_on('projects') ? DB::first('SELECT p.name AS label, p.id AS project_id, p.client_id FROM projects p WHERE p.id=?', [$id]) : null,
      'client' => feature_on('clients') ? DB::first("SELECT COALESCE(NULLIF(c.company,''), c.name) AS label, c.id AS client_id FROM clients c WHERE c.id=?", [$id]) : null,
      'task' => feature_on('projects') ? DB::first('SELECT t.title AS label, t.project_id, p.client_id FROM tasks t JOIN projects p ON p.id=t.project_id WHERE t.id=?', [$id]) : null,
      'meeting' => feature_on('meetings') ? DB::first("SELECT a.title AS label, a.occurred_at, a.project_id, a.client_id FROM client_activities a WHERE a.id=? AND a.type='meeting' AND (a.client_id IS NOT NULL OR a.project_id IS NOT NULL)", [$id]) : null,
      default => null };
    return $r ? ['subject_id' => $id, 'label' => str_limit($r['label'], 250), 'span' => isset($r['occurred_at']) ? fdate($r['occurred_at']) : null, 'project_id' => $r['project_id'] ?? null, 'client_id' => $r['client_id'] ?? null] + $o : null; }

  /** The same in a sentence: "project Website", "\"Overdue now: 5\"". */
  private static function phrase(array $n): string {
    return match ($n['subject'] ?? null) { null => '', 'performance' => 'your performance', 'stat' => '"'.$n['label'].'"', 'project', 'client' => $n['subject'].' '.$n['label'], default => $n['subject'].' "'.$n['label'].'"' }; }

  /** Where the thing can be opened, or null when the reader may not (its name is shown either way: the writer chose to tell them). */
  public static function link(array $n, array $u): ?string {
    $pid = (int) $n['project_id']; $project = $pid && feature_on('projects') && ProjectAccess::canSee($u, $pid);
    return match ($n['subject']) {
      'project' => $project ? url('/projects/'.$pid) : null,
      'task' => $project ? url('/tasks/'.(int) $n['subject_id']) : null,
      'client' => $n['client_id'] && feature_on('clients') && Gate::allows('crm.clients.view', $u) && \Modules\Crm\Services\ClientAccess::canSee($u, (int) $n['client_id']) ? url('/clients/'.(int) $n['client_id']) : null,
      'meeting' => feature_on('meetings') && DB::value('SELECT 1 FROM client_activities a WHERE a.id=? AND (a.user_id=? OR EXISTS (SELECT 1 FROM meeting_attendees ma WHERE ma.activity_id=a.id AND ma.user_id=?))', [(int) $n['subject_id'], (int) $u['id'], (int) $u['id']]) ? url('/meetings/event/'.(int) $n['subject_id']) : null,
      default => null }; }

  /** $about: Notes::subject(). The person is told what the note is about. */
  public static function add(array $by, int $to, string $type, string $body, ?array $about = null): int {
    $id = DB::insert('report_notes', ['user_id' => $to, 'author_id' => (int) $by['id'], 'type' => $type, 'body' => $body, 'created_at' => date('Y-m-d H:i:s')] + ($about ?? []));
    Audit::log('reports.note.create', 'user', $to, ['note_id' => $id, 'about' => $about['subject'] ?? null]);
    Notify::user($to, $by['name'].' left you a note'.($about ? ' about '.self::phrase($about) : ''), (!empty($about['span']) ? $about['span'].'. ' : '').'Open it to read and reply.', '/reports/my-notes?note='.$id, false, 'message');
    return $id; }

  /** Mark a note of $u as read; false when it already was. */
  public static function read(int $uid, int $id): bool { return DB::update('report_notes', ['read_at' => date('Y-m-d H:i:s')], 'id=? AND user_id=? AND read_at IS NULL', [$id, $uid]) > 0; }

  /** One short reply by the person; the writer hears about it. */
  public static function reply(array $u, array $note, string $text): void {
    $now = date('Y-m-d H:i:s');
    if (!DB::update('report_notes', ['reply' => $text, 'replied_at' => $now], 'id=? AND user_id=? AND replied_at IS NULL', [(int) $note['id'], (int) $u['id']])) { throw new AlreadyDone('You already replied to this note.'); }
    self::read((int) $u['id'], (int) $note['id']);
    Audit::log('reports.note.reply', 'user', (int) $u['id'], ['note_id' => (int) $note['id']]);
    if ($note['author_id'] && (int) $note['author_id'] !== (int) $u['id']) { Notify::user((int) $note['author_id'], $u['name'].' replied to your note'.($note['subject'] ? ' about '.str_replace('your performance', 'their performance', self::phrase($note)) : ''), 'Open the report to read it.', '/reports/members/'.(int) $u['id'].'#note-'.(int) $note['id'], false, 'message'); } }

  /** The writer may take a note back until it has been read; its notification goes with it. */
  public static function withdraw(array $note): bool {
    if (!DB::delete('report_notes', 'id=? AND read_at IS NULL', [(int) $note['id']])) { return false; }
    DB::delete('notifications', 'user_id=? AND url=? AND read_at IS NULL', [(int) $note['user_id'], '/reports/my-notes?note='.(int) $note['id']]);
    Audit::log('reports.note.delete', 'user', (int) $note['user_id'], ['note_id' => (int) $note['id']]);
    return true; }

  /** Dashboard card while there are unread notes: who wrote, nothing else. */
  public static function widget(array $u): string|array {
    $rows = DB::all('SELECT a.name, n.subject, n.label, n.created_at FROM report_notes n LEFT JOIN users a ON a.id=n.author_id WHERE n.user_id=? AND n.read_at IS NULL ORDER BY n.id DESC LIMIT 50', [(int) $u['id']]);
    return $rows ? ['html' => View::partial('reports::partials/widget', ['rows' => $rows, 'about' => $rows && $rows[0]['subject'] ? self::phrase($rows[0]) : '']), 'attention' => attention(count($rows), 'New note about your work', 'New notes about your work', '/reports/my-notes', 'message', 'From '.($rows[0]['name'] ?? 'a colleague').($rows[0]['subject'] ? ' about '.self::phrase($rows[0]) : ''))] : ''; } }
