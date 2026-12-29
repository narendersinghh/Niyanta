<?php
namespace Core;
use PDO;

/** Thin PDO wrapper. All values are bound; identifiers are validated. */
final class DB {
  private static ?PDO $pdo = null;
  private static array $cfg = [];
  public static int $queries = 0;
  /** Seconds spent in queries this request (shown in the Server-Timing header when config debug or profile is on). */
  public static float $time = 0.0;

  public static function init(array $cfg): void { self::$cfg = $cfg; self::$pdo = null; }

  /** Connection failures that pass by themselves on shared hosting (socket refused or "Operation not permitted", too many connections, server gone, a row lock held too long). */
  public static function transient(\Throwable $e): bool {
    return $e instanceof \PDOException && preg_match('/\[(2002|2003|2006|2013|1040|1203|1226)\]|SQLSTATE\[(HY000|08S01)\] \[(2002|2003|2006|2013|1040|1203|1226)\]|General error: 1205 Lock wait timeout/', $e->getMessage()) === 1; }

  /** Connect, retrying twice (0.25 s, 0.75 s) when the database refuses for a moment. */
  public static function connect(array $c): PDO {
    $dsn = 'mysql:host='.$c['host'].';port='.(int) ($c['port'] ?? 3306).';dbname='.$c['name'].';charset=utf8mb4';
    for ($try = 0; ; $try++) {
      try { $pdo = new PDO($dsn, $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => false, PDO::ATTR_TIMEOUT => 5]); break; }
      catch (\PDOException $e) { if ($try >= 2 || !self::transient($e)) { throw $e; } usleep(($try ? 750000 : 250000) + random_int(0, 250000)); } }
    $pdo->exec("SET NAMES utf8mb4, time_zone='".(new \DateTime())->format('P')."', sql_mode='STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION', innodb_lock_wait_timeout=15"); /* a request waiting on a row lock gives up after 15 s instead of 50 s, so waiting requests do not pile up and use every connection */
    return $pdo; }

  public static function pdo(): PDO {
    if (!self::$pdo && !self::$cfg) { throw new \RuntimeException('Database is not configured.'); }
    return self::$pdo ??= self::connect(self::$cfg); }
  /** Hand the connection back before slow work that needs no database (outbound HTTP, mail, work after the response), so a low
      connection limit is not used up by requests that are only waiting; the next query reconnects. Kept inside a transaction. */
  public static function release(): void { if (self::$pdo && !self::$pdo->inTransaction()) { self::$pdo = null; } }
  public static function syncTimezone(): void { if (self::$pdo) { self::$pdo->exec("SET time_zone='".(new \DateTime())->format('P')."'"); } }

  public static function query(string $sql, array $p = []): \PDOStatement {
    self::$queries++; $t = microtime(true); $pdo = self::pdo();
    $st = $pdo->prepare($sql);
    foreach (array_values($p) as $i => $v) { $st->bindValue($i + 1, is_bool($v) ? (int) $v : $v, is_int($v) || is_bool($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR)); }
    for ($try = 0; ; $try++) { try { $st->execute(); break; } catch (\PDOException $e) { if ($try >= 2 || $pdo->inTransaction() || !self::deadlock($e)) { throw $e; } usleep(random_int(10000, 60000)); } }
    self::$time += microtime(true) - $t;
    return $st; }

  public static function all(string $sql, array $p = []): array { return self::query($sql, $p)->fetchAll(); }
  /**
   * Rows one at a time, unbuffered (exports): neither PHP nor the MySQL client library holds the whole result, so memory stays
   * flat however many rows. No other query may run on the connection until the loop has finished.
   */
  public static function cursor(string $sql, array $p = []): \Generator {
    $pdo = self::pdo();
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    try { $st = self::query($sql, $p); }
    finally { $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); }
    try { while (($r = $st->fetch()) !== false) { yield $r; } }
    finally { $st->closeCursor(); } }
  public static function first(string $sql, array $p = []): ?array { $r = self::query($sql, $p)->fetch(); return $r === false ? null : $r; }
  public static function value(string $sql, array $p = []): mixed { $r = self::query($sql, $p)->fetchColumn(); return $r === false ? null : $r; }
  public static function column(string $sql, array $p = []): array { return self::query($sql, $p)->fetchAll(PDO::FETCH_COLUMN); }
  /** Key => value pairs from first two columns. */
  public static function pairs(string $sql, array $p = []): array { return self::query($sql, $p)->fetchAll(PDO::FETCH_KEY_PAIR); }
  public static function find(string $table, int $id): ?array { return self::first('SELECT * FROM '.self::id($table).' WHERE id=? LIMIT 1', [$id]); }

  public static function insert(string $table, array $data): int {
    $cols = array_map([self::class, 'id'], array_keys($data));
    self::query('INSERT INTO '.self::id($table).' ('.implode(',', $cols).') VALUES ('.implode(',', array_fill(0, count($data), '?')).')', array_values($data));
    return (int) self::pdo()->lastInsertId(); }

  /** Insert many rows sharing the same columns in one statement. */
  public static function insertMany(string $table, array $rows): void {
    if (!$rows) { return; }
    $cols = array_map([self::class, 'id'], array_keys(reset($rows)));
    $ph = '('.implode(',', array_fill(0, count($cols), '?')).')';
    foreach (array_chunk($rows, 200) as $chunk) {
      $vals = [];
      foreach ($chunk as $r) { array_push($vals, ...array_values($r)); }
      self::query('INSERT INTO '.self::id($table).' ('.implode(',', $cols).') VALUES '.implode(',', array_fill(0, count($chunk), $ph)), $vals); } }

  /** $where uses ? placeholders, e.g. update('users', [...], 'id=?', [5]) */
  public static function update(string $table, array $data, string $where, array $p = []): int {
    $set = implode(',', array_map(static fn ($c) => self::id($c).'=?', array_keys($data)));
    return self::query('UPDATE '.self::id($table).' SET '.$set.' WHERE '.$where, [...array_values($data), ...$p])->rowCount(); }

  public static function delete(string $table, string $where, array $p = []): int { return self::query('DELETE FROM '.self::id($table).' WHERE '.$where, $p)->rowCount(); }

  /** $fn in one transaction (joins an open one). After a deadlock it runs again, so $fn must not keep results of an undone try in by-reference variables. */
  public static function transaction(callable $fn): mixed {
    $pdo = self::pdo();
    if ($pdo->inTransaction()) { return $fn(); }
    for ($try = 0; ; $try++) {
      $pdo->beginTransaction();
      try { $r = $fn(); $pdo->commit(); return $r; }
      catch (\Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); } /* else already ended by the server (lost connection, DDL): keep the real error */
        if ($try >= 2 || !self::deadlock($e)) { throw $e; }
        usleep(random_int(10000, 60000)); } } }

  /** Two requests waited for each other's rows and the server undid this one: safe to run again. */
  private static function deadlock(\Throwable $e): bool { return $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1213; }

  /** Server-side pagination. Returns items, total, page, pages, per. A first page that is not full needs no count query. */
  public static function paginate(string $sql, array $p = [], int $per = 20, ?int $page = null): array {
    $page = max(1, $page ?? (int) ($_GET['page'] ?? 1));
    $items = $page === 1 ? self::all($sql.' LIMIT '.$per.' OFFSET 0', $p) : null;
    $total = $items !== null && count($items) < $per ? count($items) : (int) self::value(self::countSql($sql), $p);
    $pages = max(1, (int) ceil($total / $per));
    $page = min($page, $pages);
    $items ??= self::all($sql.' LIMIT '.$per.' OFFSET '.(($page - 1) * $per), $p);
    return compact('items', 'total', 'page', 'pages', 'per'); }

  /**
   * SQL counting the rows of a list query: its columns and ORDER BY are dropped, so MySQL can count in an index instead of
   * reading every row in full. Queries where that could change the count or the ? order (DISTINCT, GROUP BY, UNION, HAVING, LIMIT,
   * aggregates or ? in the columns, ? in ORDER BY) are counted as a derived table.
   */
  public static function countSql(string $sql): string {
    $safe = 'SELECT COUNT(*) FROM ('.$sql.') t';
    /* the same text with quoted strings and everything in parentheses blanked out: what is left is the outer query */
    $top = preg_replace_callback("/'(?:[^'\\\\]|\\\\.|'')*'/s", static fn ($m) => str_repeat('_', strlen($m[0])), $sql);
    do { $top = preg_replace_callback('/\([^()]*\)/', static fn ($m) => str_repeat('_', strlen($m[0])), $top, -1, $n); } while ($n);
    if (!preg_match('/^\s*SELECT\s.*?\sFROM\s/is', $top, $h) || preg_match('/["`()#]|--|\/\*|\b(DISTINCT|GROUP|UNION|HAVING|LIMIT|FOR|COUNT_|SUM_|MIN_|MAX_|AVG_|GROUP_CONCAT_)/i', $top)) { return $safe; }
    $from = strlen($h[0]) - 5; $end = preg_match('/\sORDER\s+BY\s/i', $top, $o, PREG_OFFSET_CAPTURE) ? $o[0][1] : strlen($sql);
    return str_contains(substr($sql, 0, $from), '?') || str_contains(substr($sql, $end), '?') ? $safe : 'SELECT COUNT(*) '.trim(substr($sql, $from, $end - $from)); }

  /** Build "IN (?,?,?)" placeholder list. */
  public static function in(array $vals): string { return '('.($vals ? implode(',', array_fill(0, count($vals), '?')) : 'NULL').')'; }

  public static function id(string $name): string {
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) { throw new \InvalidArgumentException('Invalid identifier'); }
    return '`'.$name.'`'; }

  public static function like(string $s): string { return '%'.addcslashes($s, '%_\\').'%'; } }
