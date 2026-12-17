<?php
namespace Modules\Meetings\Services;
use Modules\Ai\Services\{AiException, Http};

/**
 * Fathom public API (https://api.fathom.ai/external/v1, X-Api-Key header): GET /meetings with created_after, the transcript, summary and action items
 * included, cursor pagination (next_cursor > cursor). Each person connects their own key under Meetings › Connections. External id "fathom:<recording_id>".
 * Fields are read defensively: anything missing is left empty.
 */
final class Fathom implements Notetaker {
  public const URL = 'https://api.fathom.ai/external/v1';
  /** Tests: fn(url, headers, body (null for GET), timeout): ['code','json','raw']. */
  public static ?\Closure $transport = null;
  private const PAGES = 5;

  public static function meta(): array {
    return ['key' => 'fathom', 'label' => 'Fathom', 'header' => 'X-Api-Key', 'icon' => 'camera', 'interval' => 15, 'backoff' => 30, 'max' => 40,
      'hint' => 'In Fathom open Settings › API Access and generate an API key (each team member uses their own).', 'docs' => 'https://developers.fathom.ai',
      'blurb' => 'Fathom records Zoom, Google Meet and Teams calls. New meetings arrive every 15 minutes with the transcript, summary and action items.']; }

  public static function get(string $key, string $path, array $q = []): array {
    $url = self::URL.$path.($q ? '?'.http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '');
    $h = ['X-Api-Key: '.$key];
    try { $r = self::$transport ? (self::$transport)($url, $h, null, 30) : Http::get($url, $h, 30); }
    catch (AiException) { throw new NotetakerError('Could not reach Fathom. Try again later.', 'network'); }
    return Notetakers::check('Fathom', $r); }

  public static function test(string $key): string {
    $j = self::get($key, '/meetings');
    $by = (self::rows($j)[0] ?? [])['recorded_by'] ?? null;
    return is_array($by) ? (string) ($by['email'] ?? $by['name'] ?? '') : ''; }

  /** Meetings created since the date, following next_cursor for up to PAGES pages. */
  public static function since(string $key, string $since): array {
    $q = ['created_after' => gmdate('Y-m-d\TH:i:s\Z', strtotime($since)), 'include_transcript' => 'true', 'include_summary' => 'true', 'include_action_items' => 'true'];
    $out = []; $seen = [];
    for ($i = 0; $i < self::PAGES; $i++) {
      $j = self::get($key, '/meetings', $q);
      foreach (self::rows($j) as $m) {
        $id = $m['recording_id'] ?? $m['id'] ?? null;
        if (!is_scalar($id) || (string) $id === '') { continue; }
        $out[] = ['id' => 'fathom:'.$id, 'at' => self::start($m), 'raw' => $m]; }
      $next = $j['next_cursor'] ?? null;
      if (!is_string($next) || $next === '' || isset($seen[$next])) { break; }
      $seen[$next] = true; $q['cursor'] = $next; }
    return Notetakers::oldestFirst($out); }

  public static function doc(string $key, array $item): ?array { return self::toDoc($item['raw']); }

  private static function rows(array $j): array { $r = $j['items'] ?? $j['meetings'] ?? $j['data'] ?? (array_is_list($j) ? $j : []); return is_array($r) ? array_values(array_filter($r, 'is_array')) : []; }
  private static function start(array $m): ?string { return Parser::when($m['recording_start_time'] ?? $m['scheduled_start_time'] ?? $m['created_at'] ?? null); }

  /** Fathom meeting object to a parsed document. */
  public static function toDoc(array $m): array {
    $pairs = []; $people = [];
    foreach ((array) ($m['transcript'] ?? []) as $s) {
      if (!is_array($s)) { continue; }
      $sp = $s['speaker'] ?? null;
      $who = is_array($sp) ? ($sp['display_name'] ?? $sp['name'] ?? null) : (is_string($sp) ? $sp : ($s['speaker_name'] ?? null));
      if (is_array($sp) && !empty($sp['matched_calendar_invitee_email'])) { $people[] = ['name' => $who, 'email' => $sp['matched_calendar_invitee_email']]; }
      $pairs[] = [$who, $s['text'] ?? '']; }
    foreach ((array) ($m['calendar_invitees'] ?? []) as $p) { if (is_array($p)) { $people[] = ['name' => $p['name'] ?? null, 'email' => $p['email'] ?? null]; } }
    if (is_array($m['recorded_by'] ?? null)) { $people[] = ['name' => $m['recorded_by']['name'] ?? null, 'email' => $m['recorded_by']['email'] ?? null]; }
    $parts = [];
    $sum = $m['default_summary'] ?? null;
    $sum = is_array($sum) ? ($sum['markdown_formatted'] ?? $sum['text'] ?? null) : $sum;
    if (is_string($sum) && trim($sum) !== '') { $parts[] = trim($sum); }
    $acts = [];
    foreach ((array) ($m['action_items'] ?? []) as $a) {
      $d = is_array($a) ? trim((string) ($a['description'] ?? $a['text'] ?? '')) : trim((string) $a);
      if ($d === '') { continue; }
      $as = is_array($a) && is_array($a['assignee'] ?? null) ? trim((string) ($a['assignee']['name'] ?? $a['assignee']['email'] ?? '')) : '';
      $acts[] = '- '.$d.($as !== '' ? ' ('.$as.')' : ''); }
    if ($acts) { $parts[] = "Action items:\n".implode("\n", $acts); }
    $start = self::start($m); $end = Parser::when($m['recording_end_time'] ?? $m['scheduled_end_time'] ?? null);
    $dur = $start && $end && strtotime($end) > strtotime($start) ? (int) max(1, round((strtotime($end) - strtotime($start)) / 60)) : null;
    $id = $m['recording_id'] ?? $m['id'] ?? null;
    return ['title' => mb_substr(trim((string) ($m['title'] ?? '')) ?: trim((string) ($m['meeting_title'] ?? '')) ?: 'Fathom meeting', 0, 190), 'meeting_at' => $start, 'duration_min' => $dur && $dur < 1440 ? $dur : null,
      'participants' => Parser::people('', $people), 'text' => Notetakers::lines($pairs), 'summary' => $parts ? implode("\n\n", $parts) : null,
      'external_id' => is_scalar($id) && (string) $id !== '' ? 'fathom:'.$id : null, 'tool' => 'fathom', 'format' => 'fathom', 'file_name' => null]; } }
