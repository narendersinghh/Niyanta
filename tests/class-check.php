<?php
/* php tests/class-check.php: load every class so PHP checks inheritance (signatures, visibility) the way a request does; a fatal here is a 500 on the site. */
define('NY_ROOT', realpath($argv[1] ?? dirname(__DIR__)));
spl_autoload_register(static function (string $c): void {
  if (str_starts_with($c, 'Core\\')) { $f = NY_ROOT.'/core/'.str_replace('\\', '/', substr($c, 5)).'.php'; }
  elseif (str_starts_with($c, 'Modules\\')) { $f = NY_ROOT.'/modules/'.str_replace('\\', '/', substr($c, 8)).'.php'; }
  else { return; }
  if (is_file($f)) { require_once $f; } });
$bad = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(NY_ROOT)) as $f) {
  $p = $f->getPathname();
  if (!preg_match('#/(core|modules)/.*\.php$#', $p) || preg_match('#/(migrations|tests|views|\.claude)/|module\.php$|/core/(bootstrap|helpers|routes|version|features)\.php$#', $p)) { continue; }
  $src = file_get_contents($p);
  if (!preg_match('/^namespace\s+([^;]+);/m', $src, $ns) || !preg_match('/^(?:final\s+|abstract\s+)?(?:class|interface|trait|enum)\s+(\w+)/m', $src, $cl)) { continue; }
  $c = $ns[1].'\\'.$cl[1];
  try { class_exists($c) || interface_exists($c) || trait_exists($c) || enum_exists($c) || print("not found: $c\n"); }
  catch (\Throwable $e) { $bad++; echo $c.': '.$e->getMessage()."\n"; } }
echo "class check: $bad errors\n"; exit($bad ? 1 : 0);
