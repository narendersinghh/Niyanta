<?php
namespace Modules\Meetings\Services;
use Core\{Audit, DB, Notify, Settings, Validator};

/**
 * ONE ingestion pipeline for every source (manual upload / paste, notes inbox, Fireflies / Fathom / tl;dv):
 * parse > dedupe (Same: reference or words of any copy merged before, video link, or time with title, people and wording) >
 * detect client / project > store > link to the given log, or create the meeting log (explicit target or high confidence from an automatic source),
 * otherwise "To sort" > queue the Goraiya summary. Niyanta never records audio: the text always comes from the meeting platform or a notes tool.
 */
final class MeetingService {
  public const PENDING = 'Goraiya is preparing the AI summary of this meeting. It appears here automatically when ready.';
  public const MAX_TEXT = 400000;

  public static function autoCreate(): bool { return Settings::bool('meetings.auto_create', true); }

  /**
   * @param array $doc parsed document (Parser::parse shape)
   * @param array $meta source, owner_id, user (acting user row for scoping, null = unrestricted), client_id / project_id (explicit target), explicit_reason,
   *   confirmed (user picked the target: create the log now), auto (automatic source), activity_id (attach to this log), emails (extra participant e-mails), sender_email
   * @return array id, duplicate, activity_id, status, confidence, created_log, client_id, project_id
   */
  public static function ingest(array $doc, array $meta): array { return Same::alone(static fn () => self::take($doc, $meta)); }

  private static function take(array $doc, array $meta): array {
    $text = trim(mb_substr((string) ($doc['text'] ?? ''), 0, self::MAX_TEXT));
    $summary = trim((string) ($doc['summary'] ?? ''));
    if ($text === '' && $summary === '') { throw new \InvalidArgumentException('The transcript or notes are empty.'); }
    if ($text === '') { $text = $summary; }
    $doc['participants'] = Parser::people('', $doc['participants'] ?? []);
    /* what an export says is not trusted to fit: up to a week of minutes, ids up to the size of the column */
    $min = (int) ($doc['duration_min'] ?? 0); $doc['duration_min'] = $min > 0 && $min <= 10080 ? $min : null;
    if (isset($doc['external_id'])) { $doc['external_id'] = mb_substr((string) $doc['external_id'], 0, 190); }
    foreach ($meta['emails'] ?? [] as $e) { $doc['participants'][] = ['name' => null, 'email' => strtolower($e)]; }
    $doc['participants'] = Parser::people('', $doc['participants']);
    $hash = Parser::hash($text);
    $title = Parser::title((string) ($doc['title'] ?? ''));
    $now = date('Y-m-d H:i:s');
    if (!empty($meta['auto']) && Same::gone($doc['external_id'] ?? null, $hash)) { throw new \InvalidArgumentException('This meeting was deleted in Niyanta.'); }
    $owner = (int) ($meta['owner_id'] ?? 0); $doc = ['title' => $title, 'source' => $meta['source'] ?? 'upload'] + $doc;
    $doc['link'] = Same::link($doc['link'] ?? null) ?? ($owner && !empty($doc['meeting_at']) ? Same::link(GoogleCalendar::linkAt($owner, (string) $doc['meeting_at'], $title)) : null);
    if ($hit = Same::find($doc, $text, $owner ?: null)) {
      [$old, $how] = $hit;
      /* the one record opens for the owner of this copy when it proves they were there; without proof and without access their notes stay a record of their own */
      $there = isset(Notetakers::PROVIDERS[$doc['source']]) || $how === 'words' || ($owner && Same::there($old, $owner));
      if ($how !== 'signs' || $there || !$owner || MeetingAccess::canSee($meta['user'] ?? DB::find('users', $owner), $old)) { return self::merge($old, $doc, $text, $hash, $meta, $owner && $there); } }
    $det = Detector::detect(['user' => $meta['user'] ?? null, 'project_id' => $meta['project_id'] ?? null, 'client_id' => $meta['client_id'] ?? null, 'explicit_reason' => $meta['explicit_reason'] ?? null,
      'title' => $title, 'text' => $text, 'emails' => array_filter(array_column($doc['participants'], 'email'))]);
    $row = ['owner_id' => $meta['owner_id'] ?? null, 'source' => $meta['source'] ?? 'upload', 'tool' => $doc['tool'] ?? null, 'external_id' => $doc['external_id'] ?? null, 'content_hash' => $hash, 'link_key' => $doc['link'], 'title' => $title,
      'meeting_at' => $doc['meeting_at'] ?? null, 'duration_min' => $doc['duration_min'] ?? null, 'participants' => json_encode($doc['participants'], JSON_UNESCAPED_UNICODE), 'transcript' => $text, 'source_summary' => $summary !== '' && $summary !== $text ? mb_substr($summary, 0, 60000) : null,
      'chars' => mb_strlen($text), 'file_name' => $doc['file_name'] ?? null, 'sender_email' => $meta['sender_email'] ?? null, 'client_id' => $det['client_id'], 'project_id' => $det['project_id'], 'confidence' => $det['confidence'],
      'reasons' => json_encode($det['reasons'], JSON_UNESCAPED_UNICODE), 'status' => 'to_sort', 'summary_status' => Summarizer::available() ? 'new' : 'skipped', 'created_at' => $now, 'updated_at' => $now];
    $id = DB::insert('meeting_transcripts', $row);
    Same::remember($id, $doc['external_id'] ?? null, $hash);
    $t = DB::find('meeting_transcripts', $id);
    $created = false;
    if (!empty($meta['activity_id'])) { self::link($t, (int) $meta['activity_id']); }
    elseif (!empty($meta['auto']) && $owner && self::autoCreate() && ($plan = Same::planned($doc, $owner))) { self::link($t, $plan); $created = true; }
    elseif ((!empty($meta['confirmed']) || (!empty($meta['auto']) && $det['confidence'] === 'high' && self::autoCreate())) && ($det['client_id'] || $det['project_id'])) { self::createLog($t); $created = true; }
    $t = DB::find('meeting_transcripts', $id);
    Audit::log('meetings.transcript.ingest', 'meeting', $id, ['source' => $row['source'], 'tool' => $row['tool'], 'confidence' => $det['confidence'], 'status' => $t['status'], 'log' => $t['activity_id']], $meta['owner_id'] ?? null);
    if (!empty($meta['auto'])) { self::notify($t, $created); }
    return ['id' => $id, 'duplicate' => false, 'activity_id' => $t['activity_id'] ? (int) $t['activity_id'] : null, 'status' => $t['status'], 'confidence' => $det['confidence'], 'created_log' => $created, 'client_id' => $t['client_id'], 'project_id' => $t['project_id']]; }

  /**
   * Standalone upload (Meetings page, MCP add_meeting) of parsed $doc by $u. $in: title, occurred_at, client_id, project_id (optional target, checked with
   * MeetingAccess::target). Logged now when a target is given, else kept in To sort. Returns ingest()'s result, or ['logged' => Attach::duplicateLog()] when already logged.
   */
  public static function upload(array $u, array $doc, array $in): array {
    $d = Validator::make($in, ['title' => 'nullable|max:190', 'occurred_at' => 'nullable|datetime', 'client_id' => 'nullable|integer', 'project_id' => 'nullable|integer'], ['occurred_at' => 'Date & time']);
    [$cid, $pid] = MeetingAccess::target($u, $d['client_id'] ?: null, $d['project_id'] ?: null, false);
    if ($d['title']) { $doc['title'] = $d['title']; }
    if ($d['occurred_at']) { $doc['meeting_at'] = date('Y-m-d H:i:s', strtotime($d['occurred_at'])); }
    if ($dup = Attach::duplicateLog($doc, $u)) { return ['logged' => $dup]; }
    return self::ingest($doc, ['source' => $doc['source'] ?? 'upload', 'owner_id' => (int) $u['id'], 'user' => $u, 'client_id' => $cid, 'project_id' => $pid, 'confirmed' => (bool) ($cid || $pid), 'explicit_reason' => 'Chosen when uploading']); }

  /** Keep one record: the longer text wins, missing details are filled in, the existing log is reused, and $there gives the owner of this copy access. */
  private static function merge(array $old, array $doc, string $text, ?string $hash, array $meta, bool $there): array {
    $up = [];
    if (mb_strlen($text) > (int) $old['chars'] && $old['purged_at'] === null) { $up += ['transcript' => $text, 'content_hash' => $hash, 'chars' => mb_strlen($text)]; }
    foreach (['external_id' => 'external_id', 'meeting_at' => 'meeting_at', 'duration_min' => 'duration_min', 'tool' => 'tool', 'file_name' => 'file_name', 'link_key' => 'link'] as $k => $f) { if (empty($old[$k]) && !empty($doc[$f])) { $up[$k] = $doc[$f]; } }
    if (empty($old['source_summary']) && !empty($doc['summary']) && $doc['summary'] !== $text) { $up['source_summary'] = mb_substr((string) $doc['summary'], 0, 60000); }
    $people = Parser::people('', array_merge(json_decode((string) $old['participants'], true) ?: [], $doc['participants'] ?? []));
    if (count($people) > count(json_decode((string) $old['participants'], true) ?: [])) { $up['participants'] = json_encode($people, JSON_UNESCAPED_UNICODE); }
    if (empty($old['owner_id']) && !empty($meta['owner_id'])) { $up['owner_id'] = $meta['owner_id']; }
    if ($up) { DB::update('meeting_transcripts', $up + ['updated_at' => date('Y-m-d H:i:s')], 'id=?', [$old['id']]); }
    Same::remember((int) $old['id'], $doc['external_id'] ?? null, $hash);
    if ($there) { Same::copies([(int) $old['id']], (int) $meta['owner_id'], $doc['tool'] ?? $meta['source'] ?? null); }
    $t = DB::find('meeting_transcripts', (int) $old['id']);
    if (!$t['activity_id'] && !empty($meta['activity_id'])) { self::link($t, (int) $meta['activity_id']); }
    elseif (!$t['activity_id'] && ($t['status'] === 'to_sort' || !empty($meta['confirmed'])) && (!empty($meta['project_id']) || !empty($meta['client_id'])) && (!empty($meta['confirmed']) || !empty($meta['auto']))) { /* a dismissed copy is logged when a person chooses the client now */
      $det = Detector::detect(['user' => $meta['user'] ?? null, 'project_id' => $meta['project_id'] ?? null, 'client_id' => $meta['client_id'] ?? null, 'title' => $t['title'], 'text' => (string) $t['transcript']]);
      if ($det['client_id'] || $det['project_id']) { DB::update('meeting_transcripts', ['client_id' => $det['client_id'], 'project_id' => $det['project_id'], 'confidence' => $det['confidence'], 'reasons' => json_encode($det['reasons'])], 'id=?', [$t['id']]); self::createLog(DB::find('meeting_transcripts', (int) $t['id'])); } }
    elseif (!$t['activity_id'] && $t['status'] === 'to_sort' && !empty($meta['auto']) && !empty($meta['owner_id']) && self::autoCreate()) { /* this copy may know the client although the first one did not */
      if ($plan = Same::planned($doc, (int) $meta['owner_id'])) { self::link($t, $plan); }
      else {
        $det = Detector::detect(['user' => $meta['user'] ?? null, 'title' => $doc['title'], 'text' => (string) $t['transcript'], 'emails' => array_filter(array_column($people, 'email'))]);
        if ($det['confidence'] === 'high' && ($det['client_id'] || $det['project_id'])) { DB::update('meeting_transcripts', ['client_id' => $det['client_id'], 'project_id' => $det['project_id'], 'confidence' => 'high', 'reasons' => json_encode($det['reasons'], JSON_UNESCAPED_UNICODE)], 'id=?', [$t['id']]); self::createLog(DB::find('meeting_transcripts', (int) $t['id'])); } } }
    $t = DB::find('meeting_transcripts', (int) $old['id']);
    Audit::log('meetings.transcript.merge', 'meeting', (int) $t['id'], ['source' => $meta['source'] ?? null, 'updated' => array_keys($up)], $meta['owner_id'] ?? null);
    return ['id' => (int) $t['id'], 'duplicate' => true, 'activity_id' => $t['activity_id'] ? (int) $t['activity_id'] : null, 'status' => $t['status'], 'confidence' => $t['confidence'], 'created_log' => false, 'client_id' => $t['client_id'], 'project_id' => $t['project_id']]; }

  /** Attach a transcript to an existing log entry (its client and project win). */
  public static function link(array $t, int $activityId): void {
    $a = DB::first('SELECT id, client_id, project_id FROM client_activities WHERE id=?', [$activityId]);
    if (!$a) { return; }
    DB::update('meeting_transcripts', ['activity_id' => $activityId, 'status' => 'linked', 'client_id' => $a['client_id'], 'project_id' => $a['project_id'], 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$t['id']]);
    $t = DB::find('meeting_transcripts', (int) $t['id']);
    if ($t['summary_status'] === 'done') { Summarizer::writeToLog($t); } elseif ($t['summary_status'] === 'skipped') { self::fillBody($t); } }

  /** Create the meeting log (client_activities type meeting) for a sorted transcript, or link it to the matching scheduled meeting (Schedule::match). */
  public static function createLog(array $t): int {
    $at = $t['meeting_at'] ?: $t['created_at'];
    if ($sid = Schedule::match($t['client_id'] ? (int) $t['client_id'] : null, $t['project_id'] ? (int) $t['project_id'] : null, $at)) {
      self::link($t, $sid);
      Audit::log('meetings.log.link_scheduled', 'meeting', (int) $t['id'], ['activity_id' => $sid], $t['owner_id'] ? (int) $t['owner_id'] : null);
      return $sid; }
    $aid = DB::insert('client_activities', ['client_id' => $t['client_id'] ?: null, 'project_id' => $t['project_id'] ?: null, 'type' => 'meeting', 'title' => mb_substr((string) $t['title'], 0, 190), 'body' => self::placeholder($t), 'is_internal' => 0, 'occurred_at' => $at, 'user_id' => $t['owner_id'] ?: null, 'created_at' => date('Y-m-d H:i:s')]);
    DB::update('meeting_transcripts', ['activity_id' => $aid, 'status' => 'linked', 'updated_at' => date('Y-m-d H:i:s')], 'id=?', [$t['id']]);
    $t = DB::find('meeting_transcripts', (int) $t['id']);
    if ($t['summary_status'] === 'done') { Summarizer::writeToLog($t); }
    Audit::log('meetings.log.create', $t['client_id'] ? 'client' : 'project', (int) ($t['client_id'] ?: $t['project_id']), ['activity_id' => $aid, 'transcript_id' => (int) $t['id'], 'confidence' => $t['confidence']], $t['owner_id'] ? (int) $t['owner_id'] : null);
    return $aid; }

  /** Body of a new log until the summary is ready (or the notes themselves when AI summaries are off). */
  public static function placeholder(array $t): string {
    if ($t['summary_status'] !== 'skipped') { return self::PENDING; }
    return self::plainBody($t); }

  /** AI off or not set up: a readable excerpt of the notes tool's own summary or the notes. */
  public static function plainBody(array $t): string {
    $src = trim((string) ($t['source_summary'] ?: $t['transcript']));
    $head = 'Meeting notes from '.Recap::label($t['tool'], $t['source']).'. AI summary is off, open the full transcript for every detail.';
    return mb_substr($head."\n\n".$src, 0, 4900); }

  /** Write the notes excerpt into a linked log whose body is empty or still the placeholder. */
  public static function fillBody(array $t): void {
    if (!$t['activity_id']) { return; }
    $body = (string) DB::value('SELECT body FROM client_activities WHERE id=?', [$t['activity_id']]);
    if (trim($body) === '' || $body === self::PENDING) { DB::update('client_activities', ['body' => self::plainBody($t)], 'id=?', [$t['activity_id']]); } }

  /** Automatic arrivals: the owner (or the account team / project manager) hears about a new log; unmatched notes go to "To sort". */
  private static function notify(array $t, bool $created): void {
    $url = '/meetings/'.$t['id'];
    $to = $t['owner_id'] ? [(int) $t['owner_id']] : [];
    if (!$to && $t['client_id']) { $to = array_map('intval', DB::column('SELECT user_id FROM client_managers WHERE client_id=?', [$t['client_id']])); }
    if (!$to && $t['project_id']) { $to = array_filter([(int) DB::value('SELECT manager_id FROM projects WHERE id=?', [$t['project_id']])]); }
    if ($created) { foreach (array_unique($to) as $uid) { Notify::user($uid, 'Meeting notes logged: '.$t['title'], 'Added to the client log automatically. Review the summary and action items.', $url, false, 'message'); } return; }
    if ($t['owner_id']) { Notify::user((int) $t['owner_id'], 'Meeting notes to sort: '.$t['title'], 'Pick the client and project for these notes.', '/meetings?tab=all#to-sort', false, 'message'); return; }
    Notify::permission('meetings.manage', 'Meeting notes to sort: '.$t['title'], 'Notes arrived without a clear client or project.', '/meetings?tab=all#to-sort'); }

  /** How long meetings are kept, in days (0 = for ever); dismissed notes go sooner. */
  public const DISMISSED_DAYS = 30;
  public static function keepDays(): int { return max(0, (int) trim((string) Settings::get('meetings.keep_days', '180'))); }

  /** Nightly: delete dismissed notes after 30 days and meetings older than the chosen time. Entries in client and project logs stay; internal meetings have no log, so they go completely (their Google Calendar events are left alone). */
  public static function retention(): string {
    $cut = static fn (int $d) => date('Y-m-d H:i:s', strtotime('-'.$d.' days')); $keep = self::keepDays(); $n = [0, 0]; $int = 0;
    foreach (["status='dismissed' AND dismissed_at<?" => self::DISMISSED_DAYS, 'created_at<?' => $keep] as $w => $d) {
      while ($d && ($ids = array_map('intval', DB::column("SELECT id FROM meeting_transcripts WHERE $w ORDER BY id LIMIT 200", [$cut($d)])))) { $k = Same::delete($ids); $n[$w === 'created_at<?' ? 1 : 0] += $k; if (!$k) { break; } } }
    while ($keep && ($ids = array_map('intval', DB::column("SELECT a.id FROM client_activities a WHERE a.type='meeting' AND a.client_id IS NULL AND a.project_id IS NULL AND a.occurred_at<? AND a.created_at<? AND NOT EXISTS (SELECT 1 FROM meeting_transcripts mt WHERE mt.activity_id=a.id) LIMIT 200", [$cut($keep), $cut($keep)])))) {
      DB::delete('meeting_plans', 'activity_id IN '.DB::in($ids), $ids); $k = DB::delete('client_activities', 'id IN '.DB::in($ids), $ids); $int += $k; if (!$k) { break; } }
    DB::delete('meeting_gone', 'deleted_at < ?', [$cut(90)]);
    $m = DB::delete('meeting_mail_log', 'created_at < ?', [date('Y-m-d H:i:s', strtotime('-90 days'))]);
    if ($n[0] + $n[1] + $int) { Audit::log('meetings.retention', 'meeting', null, ['dismissed' => $n[0], 'older' => $n[1], 'internal' => $int, 'keep_days' => $keep]); }
    return "deleted $n[0] dismissed and $n[1] older meetings, $int internal entries, $m inbox log rows"; } }
