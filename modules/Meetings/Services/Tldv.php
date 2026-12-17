<?php
namespace Modules\Meetings\Services;
use Modules\Ai\Services\{AiException, Http};

/**
 * tl;dv public API (https://pasta.tldv.io/v1alpha1, x-api-key header): GET /meetings?page=&limit= lists meetings (newest first), then
 * GET /meetings/{id}/transcript and /meetings/{id}/notes for each new one. External id "tldv:<id>". Meetings without a transcript or notes yet
 * (still processing) are skipped and picked up on a later run (each run re-reads the last day).
 */
final class Tldv implements Notetaker {
  public const URL = 'https://pasta.tldv.io/v1alpha1';
  /** Tests: fn(url, headers, body (null for GET), timeout): ['code','json','raw']. */
  public static ?\Closure $transport = null;
  private const PAGES = 4;
  private const LIMIT = 50;

  public static function meta(): array {
    return ['key' => 'tldv', 'label' => 'tl;dv', 'header' => 'x-api-key', 'icon' => 'sparkles', 'interval' => 15, 'backoff' => 30, 'max' => 10,
      'hint' => 'In tl;dv open Settings › Personal settings › API keys and create a key (the API is part of the Business plan).', 'docs' => 'https://doc.tldv.io',
      'blurb' => 'tl;dv records Google Meet, Zoom and Teams. New meetings arrive every 15 minutes with the transcript and notes (up to 10 per run).']; }

  /** JSON of a GET, or null when $optional and the resource does not exist (404). */
  public static function get(string $key, string $path, array $q = [], bool $optional = false): ?array {
    $url = self::URL.$path.($q ? '?'.http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '');
    $h = ['x-api-key: '.$key];
    try { $r = self::$transport ? (self::$transport)($url, $h, null, 30) : Http::get($url, $h, 30); }
    catch (AiException) { throw new NotetakerError('Could not reach tl;dv. Try again later.', 'network'); }
    try { return Notetakers::check('tl;dv', $r); }
    catch (NotetakerError $e) { if ($optional && $e->kind === 'missing') { return null; } throw $e; } }

  public static function test(string $key): string { self::get($key, '/meetings', ['page' => 1, 'limit' => 1]); return ''; }

  /** Meetings that happened since the date; pages stop once a page reaches older meetings. */
  public static function since(string $key, string $since): array {
    $from = strtotime($since); $out = [];
    for ($page = 1; $page <= self::PAGES; $page++) {
      $j = self::get($key, '/meetings', ['page' => $page, 'limit' => self::LIMIT]) ?? [];
      $rows = $j['results'] ?? $j['meetings'] ?? $j['data'] ?? (array_is_list($j) ? $j : []);
      $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
      $older = false;
      foreach ($rows as $m) {
        if (empty($m['id']) || !is_scalar($m['id'])) { continue; }
        $at = self::start($m);
        if ($at && strtotime($at) < $from) { $older = true; continue; }
        $out[] = ['id' => 'tldv:'.$m['id'], 'at' => $at, 'raw' => $m]; }
      $pages = (int) ($j['pages'] ?? $j['totalPages'] ?? 0);
      if ($older || count($rows) < self::LIMIT || ($pages && $page >= $pages)) { break; } }
    return Notetakers::oldestFirst($out); }

  /** Transcript and notes of one listed meeting (two requests). */
  public static function doc(string $key, array $item): ?array {
    $id = (string) $item['raw']['id'];
    if (!preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $id)) { return null; }
    $t = self::get($key, '/meetings/'.rawurlencode($id).'/transcript', [], true);
    $n = self::get($key, '/meetings/'.rawurlencode($id).'/notes', [], true);
    return self::toDoc($item['raw'], $t, $n); }

  private static function start(array $m): ?string { return Parser::when($m['happenedAt'] ?? $m['startedAt'] ?? $m['createdAt'] ?? $m['date'] ?? null); }

  /** tl;dv meeting + transcript + notes responses to a parsed document. */
  public static function toDoc(array $m, ?array $transcript = null, ?array $notes = null): array {
    $segs = $transcript['data'] ?? $transcript['transcript'] ?? $transcript['segments'] ?? ($transcript && array_is_list($transcript) ? $transcript : []);
    $pairs = [];
    foreach (is_array($segs) ? $segs : [] as $s) {
      if (!is_array($s)) { continue; }
      $sp = $s['speaker'] ?? $s['speakerName'] ?? null;
      $pairs[] = [is_array($sp) ? ($sp['name'] ?? null) : $sp, $s['text'] ?? $s['content'] ?? '']; }
    $people = [];
    foreach ([$m['organizer'] ?? null, ...(is_array($m['invitees'] ?? null) ? $m['invitees'] : []), ...(is_array($m['participants'] ?? null) ? $m['participants'] : [])] as $p) {
      if (is_array($p)) { $people[] = ['name' => $p['name'] ?? null, 'email' => $p['email'] ?? null]; } elseif (is_string($p)) { $people[] = str_contains($p, '@') ? ['name' => null, 'email' => $p] : ['name' => $p, 'email' => null]; } }
    $note = null;
    if ($notes) {
      $note = $notes['markdownContent'] ?? $notes['markdown'] ?? $notes['content'] ?? $notes['notes'] ?? $notes['text'] ?? $notes['data'] ?? null;
      if (is_array($note)) { $note = implode("\n", array_filter(array_map(static fn ($x) => is_array($x) ? (string) ($x['text'] ?? $x['content'] ?? '') : (string) $x, $note), static fn ($x) => trim($x) !== '')); } }
    $dur = $m['duration'] ?? null;
    $dur = is_numeric($dur) && $dur > 0 ? (int) max(1, round((float) $dur / 60)) : null;
    return ['title' => mb_substr(trim((string) ($m['name'] ?? $m['title'] ?? '')) ?: 'tl;dv meeting', 0, 190), 'meeting_at' => self::start($m), 'duration_min' => $dur && $dur < 1440 ? $dur : null,
      'participants' => Parser::people('', $people), 'text' => Notetakers::lines($pairs), 'summary' => is_string($note) && trim($note) !== '' ? trim($note) : null,
      'external_id' => !empty($m['id']) ? 'tldv:'.$m['id'] : null, 'tool' => 'tldv', 'format' => 'tldv', 'file_name' => null]; } }
