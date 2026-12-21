<?php
/* Historie der Sudoku-Seite: eine JSON-Datei pro angemeldetem Benutzer im Ordner „daten“.
   Den Benutzernamen liefert Apache aus der Anmeldung (HTTP Basic Auth, siehe .htaccess).

   GET                    -> {user, seq, entries}
   POST {user?, ops: []}  -> wendet die Änderungen an und liefert denselben Stand
   ops: {op: "add", entry: {...}}, {op: "solve", id, sol}, {op: "del", id}

   Läuft ab PHP 7.0. */

const DATA_DIR = __DIR__ . '/daten';
const MAX_BODY = 4000000;    // Bytes je Anfrage
const MAX_ENTRIES = 20000;   // Einträge je Benutzer

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function fail($code, $msg) {
  http_response_code($code);
  echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
  exit;
}

/* Nur der von Apache geprüfte Name zählt. PHP_AUTH_USER ist ungeprüft und gilt deshalb nur
   für den eingebauten Testserver (php -S). */
$user = '';
foreach (['REMOTE_USER', 'REDIRECT_REMOTE_USER'] as $k) {
  if (isset($_SERVER[$k]) && is_string($_SERVER[$k]) && $_SERVER[$k] !== '') { $user = $_SERVER[$k]; break; }
}
if ($user === '' && PHP_SAPI === 'cli-server' && isset($_SERVER['PHP_AUTH_USER'])) $user = (string)$_SERVER['PHP_AUTH_USER'];
if ($user === '') fail(401, 'Nicht angemeldet. Der Passwortschutz in der .htaccess fehlt oder greift nicht.');

if (!is_dir(DATA_DIR) && !@mkdir(DATA_DIR, 0770)) fail(500, 'Der Ordner „daten“ lässt sich nicht anlegen. Bitte von Hand anlegen und für den Webserver beschreibbar machen.');
if (!is_writable(DATA_DIR)) fail(500, 'Der Ordner „daten“ ist für den Webserver nicht beschreibbar.');
// Die Dateien der Benutzer sind nicht direkt abrufbar
if (!is_file(DATA_DIR . '/.htaccess')) @file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\n");

$name = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $user) ? $user : 'u-' . sha1($user);
$file = DATA_DIR . '/' . $name . '.json';

function load_state($file) {
  if (!is_file($file)) return ['seq' => 0, 'entries' => []];
  $s = json_decode((string)file_get_contents($file), true);
  // Eine beschädigte Datei wird nicht überschrieben
  if (!is_array($s) || !isset($s['entries']) || !is_array($s['entries'])) fail(500, 'Die gespeicherte Historie ist nicht lesbar: ' . basename($file));
  $s['seq'] = isset($s['seq']) ? (int)$s['seq'] : 0;
  $s['entries'] = array_values($s['entries']);
  return $s;
}

function clean_time($t) {
  return is_string($t) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d{1,3})?Z$/', $t) ? $t : null;
}

function clean_entry($e) {
  if (!is_array($e)) return null;
  foreach (['id' => '/^[A-Za-z0-9_-]{1,40}$/', 'puzzle' => '/^[1-9.]{81}$/', 'level' => '/^[a-z]{1,20}$/'] as $k => $re) {
    if (!isset($e[$k]) || !is_string($e[$k]) || !preg_match($re, $e[$k])) return null;
  }
  $base = isset($e['base']) && is_string($e['base']) && preg_match('/^.{0,300}/us', $e['base'], $m) ? $m[0] : '';
  return [
    'id' => $e['id'],
    'nr' => isset($e['nr']) && is_int($e['nr']) && $e['nr'] > 0 ? $e['nr'] : 0,
    'level' => $e['level'],
    'clues' => isset($e['clues']) && is_int($e['clues']) ? max(0, min(81, $e['clues'])) : 0,
    'base' => $base,
    'puzzle' => $e['puzzle'],
    'gen' => clean_time(isset($e['gen']) ? $e['gen'] : null),
    'sol' => clean_time(isset($e['sol']) ? $e['sol'] : null),
  ];
}

function find_entry($s, $id) {
  if (!is_string($id)) return -1;
  foreach ($s['entries'] as $i => $x) if ($x['id'] === $id) return $i;
  return -1;
}

function apply_op(&$s, $op) {
  if (!is_array($op) || !isset($op['op'])) return;
  if ($op['op'] === 'add') {
    $e = clean_entry(isset($op['entry']) ? $op['entry'] : null);
    // Ein schon vorhandener Eintrag bleibt, wie er ist (dieselbe Änderung kann zweimal ankommen)
    if (!$e || find_entry($s, $e['id']) >= 0 || count($s['entries']) >= MAX_ENTRIES) return;
    // Jede Nummer wird nur einmal vergeben, auch wenn zwei Geräte dieselbe vorschlagen
    if ($e['nr'] <= $s['seq']) $e['nr'] = $s['seq'] + 1;
    $s['seq'] = $e['nr'];
    $s['entries'][] = $e;
    return;
  }
  $i = find_entry($s, isset($op['id']) ? $op['id'] : null);
  if ($i < 0) return;
  if ($op['op'] === 'solve') $s['entries'][$i]['sol'] = clean_time(isset($op['sol']) ? $op['sol'] : null);
  elseif ($op['op'] === 'del') array_splice($s['entries'], $i, 1);
}

$method = $_SERVER['REQUEST_METHOD'];
$applied = false;
if ($method === 'GET') {
  $state = load_state($file);
} elseif ($method === 'POST') {
  // Nur JSON: so kann keine fremde Seite über ein Formular Änderungen einschleusen
  $type = isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';
  if (stripos($type, 'application/json') !== 0) fail(415, 'Erwartet wird Content-Type: application/json.');
  $raw = (string)file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
  if (strlen($raw) > MAX_BODY) fail(413, 'Die Anfrage ist zu groß.');
  $body = json_decode($raw, true);
  if (!is_array($body) || !isset($body['ops']) || !is_array($body['ops'])) fail(400, 'Erwartet wird {"ops": [...]}.');

  $lock = fopen($file . '.lock', 'c');
  if (!$lock || !flock($lock, LOCK_EX)) fail(500, 'Die Historie lässt sich nicht sperren.');
  $state = load_state($file);
  // Stammen die Änderungen von einem anderen Benutzer (derselbe Browser, neue Anmeldung), gelten sie hier nicht
  $applied = !isset($body['user']) || $body['user'] === $user;
  if ($applied && $body['ops']) {
    foreach ($body['ops'] as $op) apply_op($state, $op);
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    // Erst vollständig schreiben, dann umbenennen: die Datei ist nie halb geschrieben
    if ($json === false || file_put_contents($file . '.tmp', $json) === false || !rename($file . '.tmp', $file)) {
      fail(500, 'Die Historie lässt sich nicht speichern.');
    }
  }
  flock($lock, LOCK_UN);
  fclose($lock);
} else {
  header('Allow: GET, POST');
  fail(405, 'Nur GET und POST.');
}

echo json_encode(['user' => $user, 'seq' => $state['seq'], 'entries' => $state['entries'], 'applied' => $applied], JSON_UNESCAPED_UNICODE);
