<?php
namespace Modules\Crm\Services;
use Core\{Audit, Crypto, DB};

/**
 * The private page of a client: /c/<secret>, one secret (256 random bits) per client. Whoever has the address may use the page, so the
 * secret is kept encrypted (to copy the link again) and as a hash (to find the client) and never goes to a log or audit entry.
 * What the page may show is decided in Portal.
 */
final class ClientLink {
  public static function on(): bool { return feature_on('client_links'); }
  public static function hash(#[\SensitiveParameter] string $secret): string { return hash('sha256', $secret); }

  private static function row(int $client): ?array { return DB::first('SELECT * FROM client_links WHERE client_id=?', [$client]); }

  /** Link of a client, made when first asked for: [url (null: cannot be read, a new link is needed), enabled, created_at]. */
  public static function get(int $client, ?int $uid): array {
    if (!$r = self::row($client)) {
      $s = Crypto::token(32);
      if (DB::query('INSERT IGNORE INTO client_links (client_id, token_hash, token_enc, enabled, created_by, created_at) VALUES (?,?,?,1,?,?)', [$client, self::hash($s), Crypto::encrypt($s), $uid, date('Y-m-d H:i:s')])->rowCount()) { Audit::log('crm.client_link.create', 'client', $client); }
      $r = self::row($client) ?? throw new \RuntimeException('Client link not saved'); } /* two people at once: both get the one that was stored first */
    $s = Crypto::decrypt($r['token_enc']);
    return ['url' => $s !== null && hash_equals($r['token_hash'], self::hash($s)) ? absolute_url('/c/'.$s) : null, 'enabled' => (bool) $r['enabled'], 'created_at' => $r['created_at']]; }

  /** A new secret; the old address stops working at once. */
  public static function renew(int $client, ?int $uid): void {
    $s = Crypto::token(32); $h = self::hash($s); $x = Crypto::encrypt($s); $now = date('Y-m-d H:i:s');
    DB::query('INSERT INTO client_links (client_id, token_hash, token_enc, enabled, created_by, created_at) VALUES (?,?,?,1,?,?) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash), token_enc=VALUES(token_enc), enabled=1, created_by=VALUES(created_by), created_at=VALUES(created_at)', [$client, $h, $x, $uid, $now]);
    Audit::log('crm.client_link.renew', 'client', $client); }

  public static function enable(int $client, bool $on): void {
    if (DB::update('client_links', ['enabled' => (int) $on], 'client_id=?', [$client])) { Audit::log($on ? 'crm.client_link.on' : 'crm.client_link.off', 'client', $client); } }

  /** The client behind a secret, or null: wrong or old secret, link switched off, client inactive, feature off. Callers answer all of them alike. */
  public static function find(#[\SensitiveParameter] string $secret): ?array {
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $secret) || !self::on()) { return null; }
    return DB::first("SELECT c.id, c.name, c.company, c.status FROM client_links l JOIN clients c ON c.id=l.client_id WHERE l.token_hash=? AND l.enabled=1 AND c.status<>'inactive'", [self::hash($secret)]); } }
