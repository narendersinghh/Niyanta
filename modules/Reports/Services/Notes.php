<?php
namespace Modules\Reports\Services;
use Core\{AlreadyDone, Audit, DB, Notify, View};
use Modules\Projects\Services\ProjectAccess;

/**
 * Notes written to a person from the reports. Only that person and holders of reports.view can read them. The notification and the
 * dashboard card never show the text or the kind of note (a screen may be shared); the activity log keeps neither.
 */
final class Notes {
  public const TYPES = ['suggestion' => ['Suggestion', 'message', 'sky'], 'complaint' => ['Complaint', 'alert', 'peach'], 'idea' => ['Idea', 'sparkles', 'lav'], 'appreciation' => ['Appreciation', 'star', 'mint']];
  private const COLS = 'SELECT n.*, a.name AS author, a.avatar AS author_avatar, p.name AS project FROM report_notes n LEFT JOIN users a ON a.id=n.author_id LEFT JOIN projects p ON p.id=n.project_id';

  /** Newest notes about a person (report pages, reports.view only). */
  public static function about(int $uid, int $limit = 50): array { return DB::all(self::COLS.' WHERE n.user_id=? ORDER BY n.id DESC LIMIT '.max(1, $limit), [$uid]); }
  /** Unread notes per person for a list: [user id => n]. */
  public static function unreadBy(): array { return array_map('intval', DB::pairs('SELECT user_id, COUNT(*) FROM report_notes WHERE read_at IS NULL GROUP BY user_id')); }

  /** The person's own page, unread first. A project they cannot open is not named. */
  public static function mine(array $u): array {
    $p = DB::paginate(self::COLS.' WHERE n.user_id=? ORDER BY n.read_at IS NOT NULL, n.id DESC', [(int) $u['id']], 20);
    foreach ($p['items'] as &$n) { if ($n['project_id'] && (!feature_on('projects') || !ProjectAccess::canSee($u, (int) $n['project_id']))) { $n['project_id'] = $n['project'] = null; } }
    unset($n);
    return $p; }

  public static function add(array $by, int $to, string $type, string $body, ?int $project): int {
    $id = DB::insert('report_notes', ['user_id' => $to, 'author_id' => (int) $by['id'], 'type' => $type, 'body' => $body, 'project_id' => $project, 'created_at' => date('Y-m-d H:i:s')]);
    Audit::log('reports.note.create', 'user', $to, ['note_id' => $id]);
    Notify::user($to, $by['name'].' left you a note', 'Open Niyanta to read it.', '/reports/my-notes?note='.$id, false, 'message');
    return $id; }

  /** Mark a note of $u as read; false when it already was. */
  public static function read(int $uid, int $id): bool { return DB::update('report_notes', ['read_at' => date('Y-m-d H:i:s')], 'id=? AND user_id=? AND read_at IS NULL', [$id, $uid]) > 0; }

  /** One short reply by the person; the writer hears about it. */
  public static function reply(array $u, array $note, string $text): void {
    $now = date('Y-m-d H:i:s');
    if (!DB::update('report_notes', ['reply' => $text, 'replied_at' => $now], 'id=? AND user_id=? AND replied_at IS NULL', [(int) $note['id'], (int) $u['id']])) { throw new AlreadyDone('You already replied to this note.'); }
    self::read((int) $u['id'], (int) $note['id']);
    Audit::log('reports.note.reply', 'user', (int) $u['id'], ['note_id' => (int) $note['id']]);
    if ($note['author_id'] && (int) $note['author_id'] !== (int) $u['id']) { Notify::user((int) $note['author_id'], $u['name'].' replied to your note', 'Open the report to read it.', '/reports/members/'.(int) $u['id'].'#notes', false, 'message'); } }

  /** The writer may take a note back until it has been read; its notification goes with it. */
  public static function withdraw(array $note): bool {
    if (!DB::delete('report_notes', 'id=? AND read_at IS NULL', [(int) $note['id']])) { return false; }
    DB::delete('notifications', 'user_id=? AND url=? AND read_at IS NULL', [(int) $note['user_id'], '/reports/my-notes?note='.(int) $note['id']]);
    Audit::log('reports.note.delete', 'user', (int) $note['user_id'], ['note_id' => (int) $note['id']]);
    return true; }

  /** Dashboard card while there are unread notes: who wrote, nothing else. */
  public static function widget(array $u): string|array {
    $rows = DB::all('SELECT a.name, n.created_at FROM report_notes n LEFT JOIN users a ON a.id=n.author_id WHERE n.user_id=? AND n.read_at IS NULL ORDER BY n.id DESC LIMIT 50', [(int) $u['id']]);
    return $rows ? ['html' => View::partial('reports::partials/widget', ['rows' => $rows]), 'attention' => attention(count($rows), 'New note about your work', 'New notes about your work', '/reports/my-notes', 'message', 'From '.($rows[0]['name'] ?? 'a colleague'))] : ''; } }
