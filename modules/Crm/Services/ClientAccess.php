<?php
namespace Modules\Crm\Services;
use Core\{DB, Gate};

/**
 * Record-level client visibility, shared with other modules (AI, Projects, reports).
 * Super Admins and holders of crm.clients.view_all see every client; everyone else only the clients
 * they are assigned to through client_managers (while they hold any client, quotation, invoice or report permission,
 * so finance stays correctly scoped even when the Clients feature itself is switched off).
 */
final class ClientAccess {
  private static array $cache = [];
  private const ANY = ['crm.clients.view', 'crm.quotations.view', 'crm.finance.view', 'crm.reports.view'];

  public static function unrestricted(array $user): bool { return ($user['role_slug'] ?? '') === 'super_admin' || Gate::allows('crm.clients.view_all', $user); }

  /** null = unrestricted, otherwise the list of visible client ids (possibly empty). */
  public static function visibleClientIds(array $user): ?array {
    if (self::unrestricted($user)) { return null; }
    $uid = (int) ($user['id'] ?? 0);
    if (!$uid || !Gate::any(self::ANY, $user)) { return []; }
    return self::$cache[$uid] ??= array_map('intval', DB::column('SELECT client_id FROM client_managers WHERE user_id=?', [$uid])); }

  public static function canSee(array $user, int $clientId): bool {
    if ($clientId <= 0) { return false; }
    $ids = self::visibleClientIds($user);
    return $ids === null ? (bool) DB::value('SELECT 1 FROM clients WHERE id=?', [$clientId]) : in_array($clientId, $ids, true); }

  /** Should a client's name be a link for this person? Asked for every row of a list, so without a query per client. */
  public static function linked(?array $user, int $clientId): bool {
    if (!$user || $clientId <= 0 || !feature_on('clients') || !Gate::allows('crm.clients.view', $user)) { return false; }
    $ids = self::visibleClientIds($user);
    return $ids === null || in_array($clientId, $ids, true); }

  /** SQL condition limiting a client-id column to visible clients: [sql, params]. Uses the indexed client_managers PK. */
  public static function where(array $user, string $col = 'c.id'): array {
    if (self::unrestricted($user)) { return ['1=1', []]; }
    if (!Gate::any(self::ANY, $user)) { return ['1=0', []]; }
    return ['EXISTS (SELECT 1 FROM client_managers cm_s WHERE cm_s.client_id='.$col.' AND cm_s.user_id=?)', [(int) $user['id']]]; }

  public static function flush(): void { self::$cache = []; } }
