<?php
/* VacaySync API – speichert Pläne, Einträge und Gäste in SQLite.
   Zugang: Wer die Plan-ID kennt (Link), sieht und bearbeitet den Plan.
   Jede Person (Browser) hat eine zufällige uid + geheimes Token. Einträge einer Person ändert nur sie selbst
   oder wer den Plan angelegt hat (Admin). Der Admin kann pro Person einen persönlichen Link erzeugen
   (Token pro Plan und Person); wer ihn öffnet, übernimmt in diesem Plan den Eintrag dieser Person.
   E-Mail (Pflicht beim Anlegen eines Plans, sonst freiwillig): Der Server speichert einen HMAC der Adresse (zum Finden) und die
   Adresse verschlüsselt (zum Verschicken, z. B. wenn der Admin einen Link neu schickt). Wer seine Adresse wieder eingibt, bekommt
   an genau diese Adresse einen Einmal-Anmeldelink (#login-<token>); beim Einlösen bekommt das Gerät ein eigenes
   Geheimnis (Tabelle devices), andere Geräte bleiben angemeldet.
   Einladen: Der Admin kann für eine eingetragene Person (Gast) eine Adresse angeben; sie bekommt sofort ihren persönlichen
   Link. Gespeichert wie oben (Tabelle guest_emails). Wer den Plan-Link hat, kann bei diesem Gast „Das bin ich“
   wählen und eine Adresse eingeben – der persönliche Link geht nur dann raus, und nur an diese Adresse, wenn sie passt. */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const ID_RE = '/^[a-z0-9]{4,40}$/';
/* Höchstens so viele Personen pro Liste (Admin, Selbst-Eingetragene und Eingetragene zusammen) */
const MAX_PEOPLE = 15;
const FULL_MSG = 'Diese Liste ist voll.';
/* Höchstens so viele selbst angelegte Listen pro E-Mail-Adresse (über alle Zugänge mit dieser Adresse) */
const MAX_OWN_PLANS = 3;
/* Mit Freischalt-Code (pro Konto, bei Yue per Mail anzufordern): eigene Listen bis 100 Personen, keine Grenze von 3 Listen */
const MAX_PEOPLE_UNLOCKED = 100;
/* Freigeschaltet: dieses Konto oder ein anderes Konto mit derselben Adresse hat einen Code eingelöst */
function unlocked(PDO $db, string $uid): bool {
  $st = $db->prepare('SELECT 1 FROM unlocks WHERE uid = ? OR uid IN (SELECT uid FROM emails WHERE hmac = (SELECT hmac FROM emails WHERE uid = ?)) LIMIT 1'); $st->execute([$uid, $uid]);
  return $st->fetchColumn() !== false;
}
function maxPeople(PDO $db, string $pid): int {
  $owner = planExists($db, $pid);
  return $owner !== null && unlocked($db, $owner) ? MAX_PEOPLE_UNLOCKED : MAX_PEOPLE;
}
const MAX_BODY = 262144;

function out($data, int $code = 200): never {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE);
  exit;
}
/* Fehlermeldungen stehen auf Deutsch im Code; tr() übersetzt sie in die Sprache der Anfrage */
function fail(string $msg, int $code = 400): never { out(['error' => tr($msg)], $code); }
/* ---------- Sprache ----------
   Die Oberfläche schickt ihre Sprache im Header X-Lang (de/en, ohne Header: de). Antworten und Fehlermeldungen kommen in dieser
   Sprache. Mails gehen in der Sprache des Empfängers, falls bekannt (users.lang, Schema 8), sonst in der des Auslösers.
   Texte stehen auf Deutsch im Code; die englischen Fassungen liegen in lang-en.php (deutscher Text => englischer Text). */
const LANGS = ['de', 'en'];
function reqLang(): string { $l = strtolower(substr((string)($_SERVER['HTTP_X_LANG'] ?? ''), 0, 2)); return in_array($l, LANGS, true) ? $l : 'de'; }
$GLOBALS['LANG'] = reqLang();
function tr(string $de, array $vars = []): string {
  static $en = null;
  $s = $de;
  if (($GLOBALS['LANG'] ?? 'de') === 'en') { $en ??= (include __DIR__ . '/lang-en.php'); $s = is_array($en) ? ($en[$de] ?? $de) : $de; }
  foreach ($vars as $k => $v) $s = str_replace('{' . $k . '}', (string)$v, $s);
  return $s;
}
/* Gespeicherte Sprache einer Person (null = unbekannt) */
function langOf(PDO $db, string $uid): ?string {
  $st = $db->prepare('SELECT lang FROM users WHERE uid = ?'); $st->execute([$uid]); $l = $st->fetchColumn();
  return is_string($l) && in_array($l, LANGS, true) ? $l : null;
}
/* Mails in dieser Sprache schreiben (bis zum Ende der Anfrage; Mails kommen immer zuletzt) */
function mailLang(?string $lang): void { $GLOBALS['LANG'] = $lang ?? reqLang(); }
function validId($id): bool { return is_string($id) && preg_match(ID_RE, $id) === 1; }

const SCHEMA_VERSION = 8;
function dataDir(): string {
  static $dir = null; if ($dir !== null) return $dir;
  $d = getenv('VACAYSYNC_DATA') ?: dirname(__DIR__) . '/vacaysync-data';
  /* relativer Pfad (z. B. VACAYSYNC_DATA=.localdata) gilt ab dem Projektordner – der PHP-Testserver
     wechselt sonst in public/, und die Datenbank läge im Web-Ordner */
  if ($d[0] !== '/') $d = dirname(__DIR__) . '/' . $d;
  if (!is_dir($d) && !@mkdir($d, 0700, true)) fail('Speicher nicht verfügbar', 500);
  if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\n");
  return $dir = $d;
}
function db(): PDO {
  $dir = dataDir();
  $pdo = new PDO('sqlite:' . $dir . '/vacaysync.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $pdo->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;');
  /* Schema nur anlegen, wenn die Datenbank älter ist – nicht bei jeder Anfrage (alle 5 s pro Browser) */
  if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() >= SCHEMA_VERSION) return $pdo;
  $pdo->exec('PRAGMA journal_mode=WAL;');
  $pdo->exec('CREATE TABLE IF NOT EXISTS users (uid TEXT PRIMARY KEY, secret_hash TEXT NOT NULL, alias TEXT NOT NULL DEFAULT "", created_at TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS plans (id TEXT PRIMARY KEY, created_by TEXT NOT NULL, data TEXT NOT NULL, updated_at TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS votes (uid TEXT NOT NULL, plan_id TEXT NOT NULL, data TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (uid, plan_id));
    CREATE TABLE IF NOT EXISTS guests (id TEXT PRIMARY KEY, plan_id TEXT NOT NULL, data TEXT NOT NULL, updated_at TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS links (token TEXT PRIMARY KEY, plan_id TEXT NOT NULL, target TEXT NOT NULL, created_at TEXT NOT NULL, UNIQUE (plan_id, target));
    CREATE TABLE IF NOT EXISTS gone (key TEXT PRIMARY KEY, plan_id TEXT NOT NULL, why TEXT NOT NULL DEFAULT "moved", at TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS votes_plan ON votes(plan_id);
    CREATE INDEX IF NOT EXISTS guests_plan ON guests(plan_id);
    CREATE INDEX IF NOT EXISTS plans_owner ON plans(created_by);
    CREATE INDEX IF NOT EXISTS gone_plan ON gone(plan_id);
    CREATE TABLE IF NOT EXISTS devices (secret_hash TEXT PRIMARY KEY, uid TEXT NOT NULL, created_at TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS devices_uid ON devices(uid);
    CREATE TABLE IF NOT EXISTS emails (uid TEXT PRIMARY KEY, hmac TEXT NOT NULL, created_at TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS emails_hmac ON emails(hmac);
    CREATE TABLE IF NOT EXISTS login_tokens (hash TEXT PRIMARY KEY, uid TEXT NOT NULL, expires_at INTEGER NOT NULL);
    CREATE INDEX IF NOT EXISTS login_tokens_uid ON login_tokens(uid);
    CREATE TABLE IF NOT EXISTS rate (key TEXT NOT NULL, at INTEGER NOT NULL);
    CREATE INDEX IF NOT EXISTS rate_key ON rate(key, at);
    CREATE TABLE IF NOT EXISTS guest_emails (guest_id TEXT PRIMARY KEY, plan_id TEXT NOT NULL, hmac TEXT NOT NULL, created_at TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS guest_emails_plan ON guest_emails(plan_id);
    CREATE TABLE IF NOT EXISTS unlocks (code_hash TEXT PRIMARY KEY, uid TEXT NOT NULL, at TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS unlocks_uid ON unlocks(uid);');
  /* Schema 5: Adresse zusätzlich verschlüsselt (enc), damit der Admin Links neu schicken kann */
  foreach (['emails', 'guest_emails'] as $t) {
    $cols = array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('enc', $cols, true)) $pdo->exec("ALTER TABLE $t ADD COLUMN enc TEXT");
  }
  /* Schema 6: wer einen Gast eingetragen hat (Admin oder – neu – jede Person mit E-Mail, z. B. für die Familie) */
  $cols = array_column($pdo->query('PRAGMA table_info(guests)')->fetchAll(PDO::FETCH_ASSOC), 'name');
  if (!in_array('added_by', $cols, true)) {
    $pdo->exec('ALTER TABLE guests ADD COLUMN added_by TEXT');
    $up = $pdo->prepare('UPDATE guests SET added_by = ? WHERE id = ?');
    foreach ($pdo->query('SELECT g.id, g.data, p.created_by FROM guests g LEFT JOIN plans p ON p.id = g.plan_id')->fetchAll(PDO::FETCH_ASSOC) as $r)
      $up->execute([(string)((json_decode($r['data'], true) ?: [])['addedBy'] ?? $r['created_by'] ?? ''), $r['id']]);
  }
  $pdo->exec('CREATE INDEX IF NOT EXISTS guests_added_by ON guests(added_by)');
  /* Schema 8: Sprache der Oberfläche je Person (für Mails an sie) */
  $cols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
  if (!in_array('lang', $cols, true)) $pdo->exec('ALTER TABLE users ADD COLUMN lang TEXT');
  $pdo->exec('PRAGMA user_version = ' . SCHEMA_VERSION);
  return $pdo;
}
function now(): string { return gmdate('c'); }
function enc($v): string { return json_encode($v, JSON_UNESCAPED_UNICODE); }

/* Anmeldung über Header; unbekannte uid wird beim ersten Schreiben registriert */
function auth(PDO $db): string {
  $uid = $_SERVER['HTTP_X_UID'] ?? '';
  $secret = $_SERVER['HTTP_X_SECRET'] ?? '';
  if (!preg_match('/^[a-z0-9]{16,40}$/', $uid) || strlen($secret) < 32 || strlen($secret) > 128) fail('Nicht angemeldet', 401);
  $hash = hash('sha256', $secret);
  $st = $db->prepare('SELECT secret_hash, lang FROM users WHERE uid = ?'); $st->execute([$uid]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  $lang = isset($_SERVER['HTTP_X_LANG']) ? reqLang() : null;
  if ($row === false) {
    $db->prepare('INSERT INTO users (uid, secret_hash, created_at, lang) VALUES (?, ?, ?, ?)')->execute([$uid, $hash, now(), $lang]);
    return $uid;
  }
  if (!hash_equals($row['secret_hash'], $hash)) {
    /* weiteres Gerät, das sich per Anmeldelink aus der E-Mail angemeldet hat */
    $st = $db->prepare('SELECT uid FROM devices WHERE secret_hash = ?'); $st->execute([$hash]);
    if ($st->fetchColumn() !== $uid) fail('Zugang ungültig', 403);
  }
  /* zuletzt benutzte Sprache merken, nur wenn sie sich ändert (sync läuft alle 5 s) */
  if ($lang !== null && $row['lang'] !== $lang) $db->prepare('UPDATE users SET lang = ? WHERE uid = ?')->execute([$lang, $uid]);
  return $uid;
}
/* Wie auth(), aber ohne Fehler und ohne Registrieren: gültige uid oder null */
function authOptional(PDO $db): ?string {
  $uid = $_SERVER['HTTP_X_UID'] ?? ''; $secret = $_SERVER['HTTP_X_SECRET'] ?? '';
  if (!validUid($uid) || strlen($secret) < 32 || strlen($secret) > 128) return null;
  $hash = hash('sha256', $secret);
  $st = $db->prepare('SELECT 1 FROM users WHERE uid = ? AND secret_hash = ? UNION SELECT 1 FROM devices WHERE uid = ? AND secret_hash = ?');
  $st->execute([$uid, $hash, $uid, $hash]);
  return $st->fetchColumn() !== false ? $uid : null;
}

/* ---------- E-Mail ---------- */
const MAIL_FROM = 'noreply@vacaysync.de';
const SITE_URL = 'https://vacaysync.de/';
const LOGIN_TTL = 7 * 86400;
const RATE_PER_ADDRESS = 3, RATE_PER_IP = 10;
/* Schlüssel für den HMAC der Adressen; liegt neben der Datenbank, nie im Repo. Geht er verloren, passt keine gespeicherte Adresse mehr. */
function mailKey(): string {
  $f = dataDir() . '/mail.key';
  $k = @file_get_contents($f);
  if (is_string($k) && strlen($k) === 64) return $k;
  $k = bin2hex(random_bytes(32));
  $tmp = $f . '.' . bin2hex(random_bytes(4));
  if (@file_put_contents($tmp, $k) !== 64 || !@chmod($tmp, 0600)) fail('Speicher nicht verfügbar', 500);
  /* gleichzeitig angelegt? Dann gilt der zuerst geschriebene Schlüssel */
  if (!@link($tmp, $f)) { @unlink($tmp); $k = @file_get_contents($f); if (!is_string($k) || strlen($k) !== 64) fail('Speicher nicht verfügbar', 500); return $k; }
  @unlink($tmp);
  return $k;
}
function cleanEmail($e): ?string {
  $e = mb_strtolower(trim((string)$e));
  return strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false ? $e : null;
}
function emailHmac(string $email): string { return hash_hmac('sha256', 'email:' . $email, mailKey()); }
/* Adresse verschlüsselt (AES-256-GCM, Schlüssel aus mail.key abgeleitet). Nur der Server kann sie lesen, um Links zu verschicken. */
function encKey(): string { return hash_hmac('sha256', 'enc', mailKey(), true); }
function emailEnc(string $email): string {
  $iv = random_bytes(12); $tag = '';
  $ct = openssl_encrypt($email, 'aes-256-gcm', encKey(), OPENSSL_RAW_DATA, $iv, $tag);
  if ($ct === false) fail('Verschlüsselung nicht verfügbar', 500);
  return base64_encode($iv . $tag . $ct);
}
function emailDec(?string $enc): ?string {
  $raw = $enc === null ? false : base64_decode($enc, true);
  if ($raw === false || strlen($raw) < 29) return null;
  $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', encKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
  return $pt === false ? null : $pt;
}
/* Adresse der Seite für Links in Mails. Nie aus dem Host-Header übernehmen (sonst ließe sich ein Link auf eine fremde Seite
   in die Mail schmuggeln) – nur der lokale Testserver nimmt seine eigene Adresse. */
function siteUrl(): string {
  if (PHP_SAPI === 'cli-server') return 'http://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1') . '/';
  return SITE_URL;
}
/* Höchstens $max Versuche pro Stunde je Schlüssel. Gezählt wird jeder Versuch, egal ob die Adresse bekannt ist. */
function rateHit(PDO $db, string $key, int $max): bool {
  $t = time();
  $db->prepare('DELETE FROM rate WHERE at < ?')->execute([$t - 3600]);
  $st = $db->prepare('SELECT COUNT(*) FROM rate WHERE key = ? AND at >= ?'); $st->execute([$key, $t - 3600]);
  if ((int)$st->fetchColumn() >= $max) return true;
  $db->prepare('INSERT INTO rate (key, at) VALUES (?, ?)')->execute([$key, $t]);
  return false;
}
function rateLimit(PDO $db, string $hmac): void {
  $ip = hash_hmac('sha256', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? ''), mailKey());
  $a = rateHit($db, 'ip:' . $ip, RATE_PER_IP);
  $b = !$a && rateHit($db, 'em:' . $hmac, RATE_PER_ADDRESS);
  if ($a || $b) fail('Zu viele Anfragen. Bitte versuch es in einer Stunde noch einmal.', 429);
}
/* Einmal-Anmeldelink für eine uid; auf dem Server liegt nur der Hash */
function loginLink(PDO $db, string $uid): string {
  $db->prepare('DELETE FROM login_tokens WHERE expires_at < ?')->execute([time()]);
  $token = bin2hex(random_bytes(32));
  $db->prepare('INSERT INTO login_tokens (hash, uid, expires_at) VALUES (?, ?, ?)')->execute([hash('sha256', $token), $uid, time() + LOGIN_TTL]);
  return siteUrl() . '#login-' . $token;
}
/* Pläne einer Person: eingetragen oder selbst angelegt */
function plansOf(PDO $db, string $uid): array {
  $st = $db->prepare('SELECT p.id, p.data, p.created_by = ? AS own FROM plans p WHERE p.created_by = ? OR p.id IN (SELECT plan_id FROM votes WHERE uid = ?) OR p.id IN (SELECT plan_id FROM guests WHERE added_by = ?)');
  $st->execute([$uid, $uid, $uid, $uid]);
  $out = [];
  foreach ($st as $r) $out[] = ['id' => $r['id'], 'name' => cleanText(json_decode($r['data'], true)['name'] ?? '', 80), 'own' => (bool)$r['own']];
  usort($out, fn($a, $b) => strcmp($a['name'], $b['name']));
  return $out;
}
/* Liste der Pläne für eine Mail (in der Sprache der Mail, daher erst beim Schreiben übersetzt) */
function planList(array $plans): array {
  return array_map(fn($p) => ($p['name'] !== '' ? $p['name'] : tr('Urlaubsplan')) . ($p['own'] ? tr(' (von dir angelegt)') : ''), $plans);
}
/* Ist eine Person in keinem Plan mehr (weder eingetragen noch Ersteller), wird ihre Adresse gelöscht */
function dropOrphanEmail(PDO $db, string $uid): void {
  if (!plansOf($db, $uid)) $db->prepare('DELETE FROM emails WHERE uid = ?')->execute([$uid]);
}
/* ---------- Mails: Text- und HTML-Fassung aus denselben Bausteinen ----------
   Bausteine: ['p' => Text], ['list' => [Einträge]], ['btn' => [URL, Beschriftung]], ['small' => Text], ['head' => Zwischenüberschrift] */
function loginNotes(): array {
  return [['small' => tr('Der Link gilt 7 Tage und funktioniert einmal. Einen neuen bekommst du jederzeit auf vacaysync.de über „Link per E-Mail neu anfordern“.')],
          ['small' => tr('Gib den Link nicht weiter: Wer ihn öffnet, kann deine Einträge ändern.')]];
}
function guestNotes(): array {
  return [['p' => tr('Mit dem Link trägst du deine Urlaubstage selbst ein und änderst sie jederzeit. Beim ersten Öffnen übernimmst du den Eintrag in deinen Browser. Deine Adresse ist danach hinterlegt, und über „Link per E-Mail neu anfordern“ auf vacaysync.de bekommst du jederzeit einen neuen Link.')],
          ['small' => tr('Gib den Link nicht weiter: Wer ihn öffnet, kann deine Einträge ändern.')]];
}
function hello(string $name): array { return ['p' => $name !== '' ? tr('Hallo {name},', ['name' => $name]) : tr('Hallo,')]; }
/* Fußzeile jeder Mail: warum sie kommt, Kontakt, Impressum und Datenschutz (keine Werbung, kein Newsletter) */
function mailFooter(string $why): array {
  return [tr('Du bekommst diese Mail, weil {why}. Die Mail ist automatisch erstellt und keine Werbung. Weitere Mails kommen nur, wenn ein neuer Link angefordert wird.', ['why' => $why]),
          tr('Nicht erwartet? Dann lösch sie einfach. Fragen, oder du willst keine Mails mehr: kontakt@vacaysync.de')];
}
function mailText(array $blocks, string $why): string {
  $out = [];
  foreach ($blocks as $b) {
    if (isset($b['p'])) $out[] = $b['p'];
    elseif (isset($b['head'])) $out[] = $b['head'];
    elseif (isset($b['small'])) $out[] = $b['small'];
    elseif (isset($b['list'])) $out[] = implode("\n", array_map(fn($x) => '- ' . $x, $b['list']));
    elseif (isset($b['btn'])) $out[] = $b['btn'][1] . ":\n" . $b['btn'][0];
  }
  $site = siteUrl();
  return implode("\n\n", $out) . "\n\n-- \n" . implode("\n", mailFooter($why)) . "\nVacaySync · {$site} · " . tr('Impressum') . ": {$site}impressum.html · " . tr('Datenschutz') . ": {$site}datenschutz.html\n";
}
function mailHtml(string $title, array $blocks, string $why): string {
  /* ENT_HTML401: Apostroph als &#039; (Outlook kennt &apos; nicht) */
  $e = fn($t) => htmlspecialchars($t, ENT_QUOTES | ENT_HTML401, 'UTF-8');
  $font = "font-family:'Atkinson Hyperlegible',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
  $pre = ''; $body = '';
  foreach ($blocks as $b) {
    if (isset($b['p'])) { $pre = $pre ?: ($b === $blocks[0] ? '' : $b['p']); $body .= '<p style="margin:0 0 16px;font-size:16px;line-height:1.55;color:#10282c">' . $e($b['p']) . '</p>'; }
    elseif (isset($b['head'])) $body .= '<p style="margin:20px 0 8px;font-size:13px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#56696b">' . $e($b['head']) . '</p>';
    elseif (isset($b['small'])) $body .= '<p style="margin:0 0 10px;font-size:13px;line-height:1.5;color:#56696b">' . $e($b['small']) . '</p>';
    elseif (isset($b['list'])) {
      $body .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 18px;border-collapse:separate;border-spacing:0 6px">';
      foreach ($b['list'] as $x) $body .= '<tr><td style="padding:9px 14px;background:#f1ece1;border-radius:10px;font-size:15px;color:#10282c"><span style="color:#f2b33d">●</span>&nbsp; ' . $e($x) . '</td></tr>';
      $body .= '</table>';
    } elseif (isset($b['btn'])) {
      [$url, $label] = $b['btn'];
      $body .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:6px 0 8px"><tr><td style="background:#0b6a71;border-radius:12px">'
        . '<a href="' . $e($url) . '" style="display:inline-block;padding:14px 26px;font-size:16px;font-weight:700;color:#ffffff;text-decoration:none;' . $font . '">' . $e($label) . ' →</a></td></tr></table>'
        . '<p style="margin:0 0 20px;font-size:12px;line-height:1.5;color:#56696b">' . $e(tr('Klappt der Knopf nicht? Diese Adresse im Browser öffnen:')) . '<br><a href="' . $e($url) . '" style="color:#0b6a71;word-break:break-all">' . $e($url) . '</a></p>';
    }
  }
  $site = siteUrl(); $foot = '';
  foreach (mailFooter($why) as $f) $foot .= '<p style="margin:0 0 8px">' . $e($f) . '</p>';
  return '<!doctype html><html lang="' . ($GLOBALS['LANG'] ?? 'de') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>' . $e($title) . '</title></head>'
    . '<body style="margin:0;padding:0;background:#f6f1e7;' . $font . '">'
    . '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . $e(mb_substr($pre, 0, 140)) . '</div>'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f1e7"><tr><td align="center" style="padding:28px 12px">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px">'
    . '<tr><td style="background:#0b6a71;border-radius:20px 20px 0 0;padding:26px 28px 24px">'
    . '<div style="font-size:20px;font-weight:700;color:#ffffff;letter-spacing:-.01em"><span style="display:inline-block;width:14px;height:14px;border-radius:7px;background:#f2b33d;vertical-align:-1px;margin-right:8px"></span>Vacay<span style="color:#f2b33d">Sync</span></div>'
    . '<div style="margin-top:14px;font-size:24px;line-height:1.25;font-weight:700;color:#ffffff">' . $e($title) . '</div></td></tr>'
    . '<tr><td style="background:#ffffff;border-radius:0 0 20px 20px;padding:28px 28px 18px">' . $body . '</td></tr>'
    . '<tr><td style="padding:18px 28px 0;font-size:12px;line-height:1.55;color:#56696b">' . $foot
    . '<p style="margin:10px 0 0">VacaySync · <a href="' . $e($site) . '" style="color:#56696b">vacaysync.de</a> · <a href="' . $e($site) . 'impressum.html" style="color:#56696b">' . $e(tr('Impressum')) . '</a> · <a href="' . $e($site) . 'datenschutz.html" style="color:#56696b">' . $e(tr('Datenschutz')) . '</a></p>'
    . '</td></tr></table></td></tr></table></body></html>';
}
/* Versand als multipart/alternative (Text + HTML). Der lokale Testserver (php -S) schreibt die Mail stattdessen als Datei nach <Datenordner>/mail/. */
function sendMail(string $to, string $subject, array $blocks, string $why): bool {
  $boundary = 'vs-' . bin2hex(random_bytes(12));
  $headers = ['From' => 'VacaySync <' . MAIL_FROM . '>', 'Reply-To' => 'kontakt@vacaysync.de', 'MIME-Version' => '1.0',
              'Content-Type' => 'multipart/alternative; boundary="' . $boundary . '"', 'Auto-Submitted' => 'auto-generated'];
  $subj = mb_encode_mimeheader($subject, 'UTF-8', 'Q');
  /* Body durchgehend mit LF wie bisher bei den Text-Mails (PHP mail() unter Linux reicht ihn so an sendmail weiter);
     gemischte CRLF/LF-Zeilenenden können manche MTAs doppelt umwandeln und die Mail zerlegen. */
  $body = "--$boundary\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\n\n" . mailText($blocks, $why)
    . "\n--$boundary\nContent-Type: text/html; charset=UTF-8\nContent-Transfer-Encoding: base64\n\n" . chunk_split(base64_encode(mailHtml($subject, $blocks, $why)), 76, "\n")
    . "--$boundary--\n";
  if (PHP_SAPI === 'cli-server') {
    $dir = dataDir() . '/mail';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $h = ''; foreach ($headers as $k => $v) $h .= "$k: $v\r\n";
    return @file_put_contents($dir . '/' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml', "To: $to\r\nSubject: $subj\r\n$h\r\n$body") !== false;
  }
  return @mail($to, $subj, $body, $headers, '-f' . MAIL_FROM);
}
/* Antwort schon abschicken und danach weiterarbeiten (Mailversand), damit die Wartezeit nichts verrät */
function respondThen(array $data): void {
  http_response_code(200);
  $body = json_encode($data, JSON_UNESCAPED_UNICODE);
  header('Content-Length: ' . strlen($body));
  echo $body;
  if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); else { @ob_end_flush(); flush(); }
  ignore_user_abort(true);
}
/* Persönlicher Link eines Gasts oder einer Person; das Token entsteht beim ersten Mal und bleibt dann gleich */
function personToken(PDO $db, string $pid, string $target): string {
  $st = $db->prepare('SELECT token FROM links WHERE plan_id = ? AND target = ?'); $st->execute([$pid, $target]);
  $token = $st->fetchColumn();
  if ($token !== false) return $token;
  $token = bin2hex(random_bytes(24));
  $db->prepare('INSERT INTO links (token, plan_id, target, created_at) VALUES (?, ?, ?, ?)')->execute([$token, $pid, $target, now()]);
  return $token;
}
function planName(PDO $db, string $pid): string {
  $st = $db->prepare('SELECT data FROM plans WHERE id = ?'); $st->execute([$pid]);
  $raw = $st->fetchColumn();
  return ($raw === false ? '' : cleanText(json_decode($raw, true)['name'] ?? '', 80)) ?: tr('Urlaubsplan');
}
/* Gast in einem Plan: Daten oder null */
function guestIn(PDO $db, string $gid, string $pid): ?array {
  $st = $db->prepare('SELECT data FROM guests WHERE id = ? AND plan_id = ?'); $st->execute([$gid, $pid]);
  $raw = $st->fetchColumn(); return $raw === false ? null : (json_decode($raw, true) ?: []);
}
/* Mail mit persönlichem Link an einen vom Admin eingetragenen Gast (Einladung oder erneut geschickt) */
function mailGuestInvite(PDO $db, string $email, array $guest, string $pid, string $gid, string $adminUid, bool $again): void {
  /* Sprache des Gasts ist unbekannt: Mail in der Sprache des Admins, der sie auslöst */
  $link = siteUrl() . '#link-' . $pid . '.' . personToken($db, $pid, 'g:' . $gid);
  $name = cleanText($guest['name'] ?? '', 40); $admin = aliasOf($db, $adminUid); $plan = planName($db, $pid);
  $v = ['admin' => $admin, 'plan' => $plan];
  $first = $admin !== '' ? tr('{admin} hat dich bei VacaySync in den Urlaubsplan „{plan}“ eingetragen. Hier ist dein persönlicher Link:', $v)
                         : tr('Jemand hat dich bei VacaySync in den Urlaubsplan „{plan}“ eingetragen. Hier ist dein persönlicher Link:', $v);
  $again2 = $admin !== '' ? tr('{admin} schickt dir deinen persönlichen Link zum Urlaubsplan „{plan}“ noch einmal.', $v)
                          : tr('Die Person, die den Plan angelegt hat, schickt dir deinen persönlichen Link zum Urlaubsplan „{plan}“ noch einmal.', $v);
  $blocks = array_merge([hello($name), ['p' => $again ? $again2 : $first], ['btn' => [$link, tr('Zum Urlaubsplan')]]], guestNotes());
  sendMail($email, $again ? tr('Dein Link zum Urlaubsplan „{plan}“', $v) : tr('Du bist im Urlaubsplan „{plan}“', $v), $blocks,
    $admin !== '' ? tr('{admin} dich in den Urlaubsplan „{plan}“ eingetragen und deine Adresse angegeben hat', $v)
                  : tr('die Person, die den Plan angelegt hat, dich in den Urlaubsplan „{plan}“ eingetragen und deine Adresse angegeben hat', $v));
}
function headcount(PDO $db, string $pid): int {
  $st = $db->prepare('SELECT (SELECT COUNT(*) FROM votes WHERE plan_id = ?) + (SELECT COUNT(*) FROM guests WHERE plan_id = ?)'); $st->execute([$pid, $pid]);
  return (int)$st->fetchColumn();
}
function planExists(PDO $db, string $id): ?string {
  $st = $db->prepare('SELECT created_by FROM plans WHERE id = ?'); $st->execute([$id]);
  $v = $st->fetchColumn(); return $v === false ? null : $v;
}
function cleanText($s, int $max): string { return mb_substr(trim((string)$s), 0, $max); }
function validUid($u): bool { return is_string($u) && preg_match('/^[a-z0-9]{16,40}$/', $u) === 1; }
/* Eintrag einer Person in einem Plan (null = nicht eingetragen) */
function voteOf(PDO $db, string $uid, string $pid): ?array {
  $st = $db->prepare('SELECT data FROM votes WHERE uid = ? AND plan_id = ?'); $st->execute([$uid, $pid]);
  $v = $st->fetchColumn(); return $v === false ? null : (json_decode($v, true) ?: []);
}
function aliasOf(PDO $db, string $uid): string {
  $st = $db->prepare('SELECT alias FROM users WHERE uid = ?'); $st->execute([$uid]); return (string)$st->fetchColumn();
}
/* „gone“ merkt sich Einträge, die per Link auf ein anderes Gerät gewandert oder vom Admin entfernt worden sind,
   damit ein Gerät mit altem Stand sie nicht wieder anlegt. Gäste: g:<id> (dauerhaft), Personen: u:<uid>:<plan>
   (bis das Gerät das nächste Mal synchronisiert und den neuen Stand kennt). */
function markGone(PDO $db, string $key, string $pid, string $why = 'moved'): void {
  $db->prepare('INSERT INTO gone (key, plan_id, why, at) VALUES (?, ?, ?, ?) ON CONFLICT(key) DO UPDATE SET why = excluded.why, at = excluded.at')->execute([$key, $pid, $why, now()]);
}
function isGone(PDO $db, string $key): bool {
  $st = $db->prepare('SELECT 1 FROM gone WHERE key = ?'); $st->execute([$key]); return $st->fetchColumn() !== false;
}
/* Einträge „u:<uid>:…“ einer Person. Bereich statt LIKE 'u:<uid>:%': LIKE ignoriert Groß/Klein und kann den
   Primärschlüssel-Index nicht nutzen – bei jedem sync wäre das ein Scan über die ganze Tabelle. */
function goneRange(string $uid): array { return ['u:' . $uid . ':', 'u:' . $uid . ';']; }
function putVote(PDO $db, string $uid, string $pid, array $entry): void {
  $db->prepare('INSERT INTO votes (uid, plan_id, data, updated_at) VALUES (?, ?, ?, ?) ON CONFLICT(uid, plan_id) DO UPDATE SET data = excluded.data, updated_at = excluded.updated_at')
     ->execute([$uid, $pid, enc($entry), now()]);
}
/* Nur die erwarteten Felder eines Eintrags speichern; claimedGuest kommt vom Client nicht mehr durch */
function cleanEntry($e): array {
  $e = is_array($e) ? $e : [];
  $out = ['state' => is_string($e['state'] ?? null) ? cleanText($e['state'], 8) : null,
          'ranges' => array_slice(is_array($e['ranges'] ?? null) ? array_values($e['ranges']) : [], 0, 200),
          'done' => !empty($e['done']), 'updatedAt' => cleanText($e['updatedAt'] ?? now(), 40)];
  if (array_key_exists('ferienState', $e)) $out['ferienState'] = is_string($e['ferienState']) ? cleanText($e['ferienState'], 8) : null;
  return $out;
}

$action = $_GET['a'] ?? '';
if ($action === 'ping') out(['ok' => true]);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Nur POST', 405);
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_BODY) fail('Zu groß', 413);
$raw = file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
if (strlen($raw) > MAX_BODY) fail('Zu groß', 413);
$in = json_decode($raw ?: '{}', true);
if (!is_array($in)) fail('Ungültige Daten');

$db = db();

if ($action === 'requestLogin') {
  /* Link neu anfordern. Antwort immer gleich, damit niemand prüfen kann, wer bei VacaySync ist. */
  $email = cleanEmail($in['email'] ?? '');
  if ($email === null) fail('Bitte gib eine gültige E-Mail-Adresse ein.');
  $hmac = emailHmac($email);
  rateLimit($db, $hmac);
  $st = $db->prepare('SELECT uid FROM emails WHERE hmac = ? ORDER BY created_at'); $st->execute([$hmac]);
  $parts = [];
  foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $who) {
    $plans = plansOf($db, $who);
    if (!$plans) { $db->prepare('DELETE FROM emails WHERE uid = ?')->execute([$who]); continue; }
    $parts[] = [aliasOf($db, $who), $plans, $who];
  }
  /* ältere Einträge (nur HMAC): Adresse ist jetzt bekannt und passt, also verschlüsselt nachtragen */
  $db->prepare('UPDATE emails SET enc = ? WHERE hmac = ? AND enc IS NULL')->execute([emailEnc($email), $hmac]);
  respondThen(['ok' => true]);
  if (!$parts) exit;
  foreach ($parts as &$part) $part[2] = loginLink($db, $part[2]);
  unset($part);
  /* Wer den Link anfordert, ist der Empfänger: Mail in der Sprache der Anfrage */
  if (count($parts) === 1) {
    $blocks = [hello($parts[0][0]), ['p' => tr('hier ist dein Anmeldelink. Damit bist du auf diesem Gerät wieder angemeldet und bearbeitest deine Einträge in:')],
               ['list' => planList($parts[0][1])], ['btn' => [$parts[0][2], tr('Jetzt anmelden')]]];
  } else {
    $blocks = [hello($parts[0][0]), ['p' => tr('zu deiner Adresse gehören mehrere VacaySync-Zugänge, zum Beispiel weil du dich auf verschiedenen Geräten eingetragen hast. Jeder hat seinen eigenen Anmeldelink:')]];
    foreach ($parts as $i => [$alias, $plans, $link]) array_push($blocks, ['head' => tr('Zugang {n}', ['n' => $i + 1]) . ($alias !== '' ? " ($alias)" : '')], ['list' => planList($plans)], ['btn' => [$link, tr('Mit diesem Zugang anmelden')]]);
  }
  sendMail($email, tr('Dein Anmeldelink für VacaySync'), array_merge($blocks, loginNotes()), tr('jemand auf vacaysync.de mit dieser Adresse einen Anmeldelink angefordert hat'));
  exit;
}
if ($action === 'redeemLogin') {
  /* Anmeldelink einlösen: Das Gerät bekommt ein eigenes neues Geheimnis; andere Geräte bleiben angemeldet */
  $token = (string)($in['token'] ?? '');
  if (!preg_match('/^[a-f0-9]{64}$/', $token)) fail('Dieser Anmeldelink ist ungültig.', 404);
  $db->beginTransaction();
  $st = $db->prepare('SELECT uid FROM login_tokens WHERE hash = ? AND expires_at >= ?'); $st->execute([hash('sha256', $token), time()]);
  $who = $st->fetchColumn();
  if ($who === false) { $db->rollBack(); fail('Dieser Anmeldelink ist abgelaufen oder wurde schon benutzt. Fordere einfach einen neuen an.', 404); }
  $db->prepare('DELETE FROM login_tokens WHERE hash = ?')->execute([hash('sha256', $token)]);
  $plans = array_column(plansOf($db, $who), 'id');
  $name = aliasOf($db, $who);
  $cur = authOptional($db);
  if ($cur === $who) { $db->commit(); out(['ok' => true, 'same' => true, 'uid' => $who, 'name' => $name, 'plans' => $plans]); }
  /* Ist der Browser gerade als jemand anderes mit eigenen Plänen angemeldet, fragt die Oberfläche vor dem Wechsel nach */
  $prevHasPlans = $cur !== null && plansOf($db, $cur) !== [];
  $secret = bin2hex(random_bytes(24));
  $db->prepare('INSERT INTO devices (secret_hash, uid, created_at) VALUES (?, ?, ?)')->execute([hash('sha256', $secret), $who, now()]);
  /* höchstens 20 weitere Geräte pro Person; die ältesten fallen heraus */
  $db->prepare('DELETE FROM devices WHERE uid = ? AND secret_hash NOT IN (SELECT secret_hash FROM devices WHERE uid = ? ORDER BY created_at DESC, rowid DESC LIMIT 20)')->execute([$who, $who]);
  $db->commit();
  out(['ok' => true, 'uid' => $who, 'secret' => $secret, 'name' => $name, 'plans' => $plans, 'prevHasPlans' => $prevHasPlans]);
}

$uid = auth($db);

switch ($action) {
  case 'sync': {
    $ids = array_values(array_unique(array_filter((array)($in['plans'] ?? []), 'validId')));
    $ids = array_slice($ids, 0, 100);
    /* eigene Einträge bringen ihre Pläne mit */
    $st = $db->prepare('SELECT plan_id FROM votes WHERE uid = ? UNION SELECT id FROM plans WHERE created_by = ? UNION SELECT plan_id FROM guests WHERE added_by = ?'); $st->execute([$uid, $uid, $uid]);
    $ids = array_values(array_unique(array_merge($ids, $st->fetchAll(PDO::FETCH_COLUMN))));
    $plans = []; $votes = []; $guests = [];
    if ($ids) {
      $q = implode(',', array_fill(0, count($ids), '?'));
      $st = $db->prepare("SELECT id, created_by, data FROM plans WHERE id IN ($q)"); $st->execute($ids);
      foreach ($st as $r) { $p = json_decode($r['data'], true); $p['id'] = $r['id']; $p['createdBy'] = $r['created_by']; $p['creatorName'] = aliasOf($db, $r['created_by']); $p['maxPeople'] = unlocked($db, $r['created_by']) ? MAX_PEOPLE_UNLOCKED : MAX_PEOPLE; $plans[$r['id']] = $p; }
      $live = array_keys($plans);
      if ($live) {
        $q = implode(',', array_fill(0, count($live), '?'));
        $st = $db->prepare("SELECT v.uid, v.plan_id, v.data, u.alias FROM votes v JOIN users u ON u.uid = v.uid WHERE v.plan_id IN ($q)"); $st->execute($live);
        foreach ($st as $r) {
          $votes[$r['uid']] ??= ['alias' => $r['alias'], 'plans' => new stdClass];
          $votes[$r['uid']]['plans']->{$r['plan_id']} = json_decode($r['data'], true);
        }
        $st = $db->prepare("SELECT id, data FROM guests WHERE plan_id IN ($q)"); $st->execute($live);
        foreach ($st as $r) $guests[$r['id']] = json_decode($r['data'], true);
        /* nur ob eine Adresse hinterlegt ist, nie der HMAC selbst */
        $st = $db->prepare("SELECT guest_id FROM guest_emails WHERE plan_id IN ($q)"); $st->execute($live);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $gid) if (isset($guests[$gid])) $guests[$gid]['invited'] = true;
      }
    }
    if (!isset($votes[$uid])) {
      $alias = aliasOf($db, $uid);
      if ($alias !== '') $votes[$uid] = ['alias' => $alias, 'plans' => new stdClass];
    }
    /* Einträge, die inzwischen woanders bearbeitet werden: einmal melden, danach kennt das Gerät den neuen Stand */
    $st = $db->prepare('SELECT plan_id AS planId, why FROM gone WHERE key >= ? AND key < ?'); $st->execute(goneRange($uid));
    $moved = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($moved) $db->prepare('DELETE FROM gone WHERE key >= ? AND key < ?')->execute(goneRange($uid));
    /* Admin sieht nur, wem er einen Link per Mail schicken kann – nie die Adresse */
    $own = array_keys(array_filter($plans, fn($p) => ($p['createdBy'] ?? '') === $uid));
    if ($own) {
      $q = implode(',', array_fill(0, count($own), '?'));
      $st = $db->prepare("SELECT DISTINCT v.uid FROM votes v JOIN emails e ON e.uid = v.uid WHERE v.plan_id IN ($q) AND e.enc IS NOT NULL"); $st->execute($own);
      foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $who) if (isset($votes[$who])) $votes[$who]['mail'] = true;
    }
    /* eigene Adresse: im Klartext für die eigene Ansicht, true bei älteren Einträgen ohne Verschlüsselung */
    $st = $db->prepare('SELECT enc FROM emails WHERE uid = ?'); $st->execute([$uid]);
    $mine = $st->fetch(PDO::FETCH_ASSOC);
    $email = $mine === false ? false : (emailDec($mine['enc']) ?? true);
    out(['plans' => (object)$plans, 'votes' => (object)$votes, 'guests' => (object)$guests, 'missing' => array_values(array_diff($ids, array_keys($plans))), 'moved' => $moved, 'email' => $email, 'unlocked' => unlocked($db, $uid)]);
  }
  case 'savePlan': {
    $p = $in['plan'] ?? null;
    if (!is_array($p) || !validId($p['id'] ?? null)) fail('Ungültiger Plan');
    $p['name'] = cleanText($p['name'] ?? 'Urlaubsplan', 80) ?: 'Urlaubsplan';
    $owner = planExists($db, $p['id']);
    if ($owner !== null && $owner !== $uid) fail('Nur wer den Plan angelegt hat, kann ihn ändern', 403);
    if ($owner === null) {
      $st = $db->prepare('SELECT COUNT(*) FROM plans WHERE created_by = ?'); $st->execute([$uid]);
      if ((int)$st->fetchColumn() >= 200) fail('Zu viele Pläne', 429);
      /* Wer einen Plan anlegt, hinterlegt eine Adresse: Nur darüber bekommt er seine Admin-Rechte zurück */
      $st = $db->prepare('SELECT hmac FROM emails WHERE uid = ?'); $st->execute([$uid]); $hmac = $st->fetchColumn();
      if ($hmac === false) fail('Bitte gib deine E-Mail-Adresse an. Darüber bekommst du deinen Admin-Zugang zurück, falls die Browserdaten gelöscht werden.', 422);
      $st = $db->prepare('SELECT COUNT(*) FROM plans WHERE created_by = ? OR created_by IN (SELECT uid FROM emails WHERE hmac = ?)'); $st->execute([$uid, $hmac]);
      if ((int)$st->fetchColumn() >= MAX_OWN_PLANS && !unlocked($db, $uid)) fail('Mit einer E-Mail-Adresse lassen sich höchstens 3 Listen anlegen. Lösch eine alte Liste, oder fordere bei kontakt@vacaysync.de einen Freischalt-Code an.', 409);
      $owner = $uid;
      $db->prepare('INSERT INTO plans (id, created_by, data, updated_at) VALUES (?, ?, ?, ?)')->execute([$p['id'], $owner, '{}', now()]);
    }
    $p['createdBy'] = $owner; unset($p['creatorName'], $p['maxPeople']);
    $db->prepare('UPDATE plans SET data = ?, updated_at = ? WHERE id = ?')->execute([enc($p), now(), $p['id']]);
    out(['ok' => true]);
  }
  case 'deletePlan': {
    $id = $in['id'] ?? null;
    if (!validId($id)) fail('Ungültige ID');
    $owner = planExists($db, $id);
    if ($owner === null) out(['ok' => true]);
    if ($owner !== $uid) fail('Nur wer den Plan angelegt hat, kann ihn löschen', 403);
    $db->beginTransaction();
    $st = $db->prepare('SELECT uid FROM votes WHERE plan_id = ?'); $st->execute([$id]);
    $affected = array_merge($st->fetchAll(PDO::FETCH_COLUMN), [$uid]);
    $st = $db->prepare('SELECT DISTINCT added_by FROM guests WHERE plan_id = ? AND added_by IS NOT NULL'); $st->execute([$id]);
    $affected = array_merge($affected, $st->fetchAll(PDO::FETCH_COLUMN));
    foreach (['DELETE FROM votes WHERE plan_id = ?', 'DELETE FROM guests WHERE plan_id = ?', 'DELETE FROM links WHERE plan_id = ?', 'DELETE FROM gone WHERE plan_id = ?', 'DELETE FROM guest_emails WHERE plan_id = ?', 'DELETE FROM plans WHERE id = ?'] as $sql) $db->prepare($sql)->execute([$id]);
    foreach (array_unique($affected) as $who) dropOrphanEmail($db, $who);
    $db->commit();
    out(['ok' => true]);
  }
  case 'saveVote': {
    $doc = $in['doc'] ?? null;
    if (!is_array($doc)) fail('Ungültige Daten');
    $db->beginTransaction();
    $db->prepare('UPDATE users SET alias = ? WHERE uid = ?')->execute([cleanText($doc['alias'] ?? '', 40), $uid]);
    $entries = is_array($doc['plans'] ?? null) ? $doc['plans'] : [];
    /* Sich selbst in einen fremden Plan einzutragen geht auch ohne Adresse; den persönlichen Link holt sich
       die Person dann beim Admin der Liste (personLink). */
    $st = $db->prepare('SELECT plan_id FROM votes WHERE uid = ?'); $st->execute([$uid]);
    $had = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    $keep = [];
    foreach ($entries as $pid => $entry) {
      $pid = (string)$pid;
      if (!validId($pid) || !is_array($entry) || planExists($db, $pid) === null) continue;
      if (isGone($db, 'u:' . $uid . ':' . $pid)) continue; /* alter Stand eines Geräts, dessen Eintrag inzwischen woanders liegt */
      if (!isset($had[$pid]) && headcount($db, $pid) >= maxPeople($db, $pid)) { $db->rollBack(); fail(FULL_MSG, 409); }
      $keep[] = $pid;
      putVote($db, $uid, $pid, cleanEntry($entry));
    }
    if ($keep) {
      $q = implode(',', array_fill(0, count($keep), '?'));
      $db->prepare("DELETE FROM votes WHERE uid = ? AND plan_id NOT IN ($q)")->execute(array_merge([$uid], $keep));
    } else $db->prepare('DELETE FROM votes WHERE uid = ?')->execute([$uid]);
    /* nur wenn vorher Einträge da waren – sonst ginge die Adresse verloren, die jemand gerade vor seinem ersten Plan hinterlegt hat */
    if ($had) dropOrphanEmail($db, $uid);
    $db->commit();
    out(['ok' => true]);
  }
  case 'setEmail': {
    /* Eigene Adresse hinterlegen, ändern (ersetzt die alte) oder löschen (email leer). Beim Hinterlegen kommt gleich eine Mail mit Anmeldelink. */
    /* Ändern oder Entfernen macht offene Anmeldelinks ungültig: Sie gingen an die bisherige Adresse (vielleicht ein Tippfehler,
       also eine fremde Person). Beim Ändern kommt gleich ein neuer an die neue Adresse. */
    $raw = trim((string)($in['email'] ?? ''));
    if ($raw === '') {
      /* Entfernen geht immer (E-Mail ist beim Eintragen freiwillig); ohne Adresse hilft nur noch der Zugangslink bzw. der Admin */
      $db->prepare('DELETE FROM emails WHERE uid = ?')->execute([$uid]);
      $db->prepare('DELETE FROM login_tokens WHERE uid = ?')->execute([$uid]);
      out(['ok' => true, 'email' => false]);
    }
    $email = cleanEmail($raw);
    if ($email === null) fail('Bitte gib eine gültige E-Mail-Adresse ein.');
    $hmac = emailHmac($email);
    rateLimit($db, $hmac);
    $db->prepare('DELETE FROM login_tokens WHERE uid = ?')->execute([$uid]);
    $db->prepare('INSERT INTO emails (uid, hmac, enc, created_at) VALUES (?, ?, ?, ?) ON CONFLICT(uid) DO UPDATE SET hmac = excluded.hmac, enc = excluded.enc, created_at = excluded.created_at')->execute([$uid, $hmac, emailEnc($email), now()]);
    /* der Plan, in dem sich die Person gerade einträgt, steht schon in der Mail, auch wenn ihr Eintrag noch unterwegs ist */
    $plans = plansOf($db, $uid);
    $pid = $in['planId'] ?? null;
    if (validId($pid) && !in_array($pid, array_column($plans, 'id'), true)) {
      $st = $db->prepare('SELECT data, created_by FROM plans WHERE id = ?'); $st->execute([$pid]);
      if ($row = $st->fetch()) $plans[] = ['id' => $pid, 'name' => cleanText(json_decode($row['data'], true)['name'] ?? '', 80), 'own' => $row['created_by'] === $uid];
      /* Plan wird gerade erst angelegt (Adresse kommt vorher) */
      elseif (cleanText($in['planName'] ?? '', 80) !== '') $plans[] = ['id' => $pid, 'name' => cleanText($in['planName'], 80), 'own' => true];
    }
    $alias = cleanText($in['alias'] ?? '', 40) ?: aliasOf($db, $uid);
    if ($alias !== '' && aliasOf($db, $uid) === '') $db->prepare('UPDATE users SET alias = ? WHERE uid = ?')->execute([$alias, $uid]);
    $link = loginLink($db, $uid);
    respondThen(['ok' => true, 'email' => $email]);
    $blocks = [hello($alias), ['p' => tr('du hast diese Adresse bei VacaySync hinterlegt. Falls du deine Browserdaten löschst oder das Gerät wechselst, holst du dir damit deinen Zugang zurück.')]];
    if ($plans) array_push($blocks, ['head' => tr('Deine Pläne')], ['list' => planList($plans)]);
    array_push($blocks, ['p' => tr('Auf einem anderen Gerät weitermachen? Dieser Link meldet dich dort an:')], ['btn' => [$link, tr('Auf diesem Gerät anmelden')]]);
    sendMail($email, tr('Dein Zugang zu VacaySync'), array_merge($blocks, loginNotes()), tr('du diese Adresse bei VacaySync hinterlegt hast'));
    exit;
  }
  case 'saveEntry': {
    /* Admin ändert den Eintrag einer anderen Person (oder legt ihn nach „Rückgängig“ wieder an) */
    $pid = $in['planId'] ?? null; $who = $in['uid'] ?? null;
    if (!validId($pid) || !validUid($who) || !is_array($in['entry'] ?? null)) fail('Ungültige Daten');
    if (planExists($db, $pid) !== $uid) fail('Nur wer den Plan angelegt hat, kann Einträge anderer ändern', 403);
    $st = $db->prepare('SELECT 1 FROM users WHERE uid = ?'); $st->execute([$who]);
    if ($st->fetchColumn() === false) fail('Person nicht gefunden', 404);
    putVote($db, $who, $pid, cleanEntry($in['entry']));
    $db->prepare('DELETE FROM gone WHERE key = ?')->execute(['u:' . $who . ':' . $pid]);
    out(['ok' => true]);
  }
  case 'deleteEntry': {
    $pid = $in['planId'] ?? null; $who = $in['uid'] ?? null;
    if (!validId($pid) || !validUid($who)) fail('Ungültige Daten');
    if (planExists($db, $pid) !== $uid) fail('Nur wer den Plan angelegt hat, kann Personen entfernen', 403);
    $db->beginTransaction();
    $db->prepare('DELETE FROM votes WHERE uid = ? AND plan_id = ?')->execute([$who, $pid]);
    $db->prepare('DELETE FROM links WHERE plan_id = ? AND target = ?')->execute([$pid, 'u:' . $who]);
    if ($who !== $uid) markGone($db, 'u:' . $who . ':' . $pid, $pid, 'removed');
    dropOrphanEmail($db, $who);
    $db->commit();
    out(['ok' => true]);
  }
  case 'deleteAccount': {
    /* Person löscht sich selbst: Einträge, eingetragene Personen, selbst angelegte Pläne (mit allen Einträgen), Adresse, Geräte */
    $db->beginTransaction();
    $st = $db->prepare('SELECT id FROM plans WHERE created_by = ?'); $st->execute([$uid]);
    $own = $st->fetchAll(PDO::FETCH_COLUMN);
    $affected = [];
    foreach ($own as $pid) {
      $st = $db->prepare('SELECT uid FROM votes WHERE plan_id = ? UNION SELECT added_by FROM guests WHERE plan_id = ? AND added_by IS NOT NULL'); $st->execute([$pid, $pid]);
      $affected = array_merge($affected, $st->fetchAll(PDO::FETCH_COLUMN));
      foreach (['DELETE FROM votes WHERE plan_id = ?', 'DELETE FROM guests WHERE plan_id = ?', 'DELETE FROM links WHERE plan_id = ?', 'DELETE FROM gone WHERE plan_id = ?', 'DELETE FROM guest_emails WHERE plan_id = ?', 'DELETE FROM plans WHERE id = ?'] as $sql) $db->prepare($sql)->execute([$pid]);
    }
    $st = $db->prepare('SELECT id, plan_id FROM guests WHERE added_by = ?'); $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
      $db->prepare('DELETE FROM links WHERE plan_id = ? AND target = ?')->execute([$g['plan_id'], 'g:' . $g['id']]);
      $db->prepare('DELETE FROM guest_emails WHERE guest_id = ?')->execute([$g['id']]);
    }
    $db->prepare('DELETE FROM guests WHERE added_by = ?')->execute([$uid]);
    $db->prepare("DELETE FROM links WHERE target = ?")->execute(['u:' . $uid]);
    foreach (['votes', 'emails', 'devices', 'login_tokens'] as $t) $db->prepare("DELETE FROM $t WHERE uid = ?")->execute([$uid]);
    $db->prepare('DELETE FROM gone WHERE key >= ? AND key < ?')->execute(goneRange($uid));
    $db->prepare('DELETE FROM users WHERE uid = ?')->execute([$uid]);
    foreach (array_unique($affected) as $who) if ($who !== $uid) dropOrphanEmail($db, $who);
    $db->commit();
    out(['ok' => true]);
  }
  case 'personLink': {
    /* Admin holt den persönlichen Link einer Person; das Token entsteht beim ersten Mal und bleibt dann gleich */
    $pid = $in['planId'] ?? null; $target = (string)($in['target'] ?? '');
    if (!validId($pid) || !preg_match('/^(u:[a-z0-9]{16,40}|g:[a-z0-9]{4,40})$/', $target)) fail('Ungültige Daten');
    if (planExists($db, $pid) !== $uid) fail('Nur wer den Plan angelegt hat, kann persönliche Links verschicken', 403);
    $id = substr($target, 2);
    if ($target[0] === 'u') { if (voteOf($db, $id, $pid) === null) fail('Person nicht gefunden', 404); }
    else { $st = $db->prepare('SELECT plan_id FROM guests WHERE id = ?'); $st->execute([$id]); if ($st->fetchColumn() !== $pid) fail('Person nicht gefunden', 404); }
    out(['ok' => true, 'token' => personToken($db, $pid, $target)]);
  }
  case 'useLink': {
    /* Persönlichen Link einlösen: Der Eintrag (Gast oder Person) gehört in diesem Plan ab jetzt diesem Browser */
    $pid = $in['planId'] ?? null; $token = (string)($in['token'] ?? '');
    if (!validId($pid) || !preg_match('/^[a-f0-9]{48}$/', $token)) fail('Ungültiger Link', 404);
    $st = $db->prepare('SELECT target FROM links WHERE token = ? AND plan_id = ?'); $st->execute([$token, $pid]);
    $target = $st->fetchColumn();
    if ($target === false) fail('Dieser persönliche Link ist nicht mehr gültig', 404);
    $kind = $target[0]; $id = substr($target, 2);
    $guest = null;
    if ($kind === 'g') {
      $st = $db->prepare('SELECT data FROM guests WHERE id = ? AND plan_id = ?'); $st->execute([$id, $pid]);
      $raw = $st->fetchColumn(); if ($raw === false) fail('Dieser persönliche Link ist nicht mehr gültig', 404);
      $guest = json_decode($raw, true) ?: [];
      $name = cleanText($guest['name'] ?? '', 40) ?: 'Jemand';
    } else {
      if ($id === $uid) out(['ok' => true, 'same' => true, 'name' => aliasOf($db, $uid)]);
      $entry = voteOf($db, $id, $pid); if ($entry === null) fail('Dieser persönliche Link ist nicht mehr gültig', 404);
      $name = aliasOf($db, $id) ?: 'Jemand';
    }
    /* Der Admin kann ohnehin alles ändern; sein Browser übernimmt nichts */
    if (planExists($db, $pid) === $uid) out(['ok' => true, 'admin' => true, 'target' => ($kind === 'g' ? 'g~' : '') . $id, 'name' => $name]);
    if (voteOf($db, $uid, $pid) !== null && empty($in['replace'])) out(['ok' => false, 'conflict' => true, 'name' => $name]);
    $db->beginTransaction();
    $db->prepare('DELETE FROM links WHERE plan_id = ? AND target = ?')->execute([$pid, 'u:' . $uid]);
    if ($kind === 'g') {
      $e = cleanEntry($guest); $e['updatedAt'] = now();
      putVote($db, $uid, $pid, $e);
      $db->prepare('DELETE FROM guests WHERE id = ?')->execute([$id]);
      markGone($db, 'g:' . $id, $pid);
      /* Adresse aus der Einladung wird die eigene, falls die Person noch keine hinterlegt hat */
      $st = $db->prepare('SELECT hmac, enc FROM guest_emails WHERE guest_id = ?'); $st->execute([$id]);
      if ($ge = $st->fetch(PDO::FETCH_ASSOC)) $db->prepare('INSERT INTO emails (uid, hmac, enc, created_at) VALUES (?, ?, ?, ?) ON CONFLICT(uid) DO NOTHING')->execute([$uid, $ge['hmac'], $ge['enc'], now()]);
      $db->prepare('DELETE FROM guest_emails WHERE guest_id = ?')->execute([$id]);
    } else {
      $db->prepare('DELETE FROM votes WHERE uid = ? AND plan_id = ?')->execute([$uid, $pid]);
      $db->prepare('UPDATE votes SET uid = ?, updated_at = ? WHERE uid = ? AND plan_id = ?')->execute([$uid, now(), $id, $pid]);
      markGone($db, 'u:' . $id . ':' . $pid, $pid);
      dropOrphanEmail($db, $id);
    }
    $db->prepare('DELETE FROM gone WHERE key = ?')->execute(['u:' . $uid . ':' . $pid]);
    $db->prepare('UPDATE links SET target = ? WHERE token = ?')->execute(['u:' . $uid, $token]);
    if (aliasOf($db, $uid) === '') $db->prepare('UPDATE users SET alias = ? WHERE uid = ?')->execute([$name, $uid]);
    $db->commit();
    out(['ok' => true, 'name' => $name]);
  }
  case 'saveGuest': {
    $id = $in['id'] ?? null; $g = $in['doc'] ?? null;
    if (!validId($id) || !is_array($g) || !validId($g['planId'] ?? null)) fail('Ungültige Daten');
    $gOwner = planExists($db, $g['planId']);
    if ($gOwner === null) fail('Plan nicht gefunden', 404);
    $st = $db->prepare('SELECT plan_id, added_by FROM guests WHERE id = ?'); $st->execute([$id]);
    $was = $st->fetch(PDO::FETCH_ASSOC);
    if ($was !== false && $was['plan_id'] !== $g['planId']) fail('Ungültige Daten');
    if ($was === false && isGone($db, 'g:' . $id)) fail('Diese Person bearbeitet ihren Eintrag inzwischen selbst', 409);
    if ($was === false && headcount($db, $g['planId']) >= maxPeople($db, $g['planId'])) fail(FULL_MSG, 409);
    /* Der Admin trägt jeden ein und ändert alles; jede andere Person mit hinterlegter Adresse trägt weitere Personen ein
       (z. B. ihre Familie) und ändert nur diese */
    $adder = $was !== false ? (string)$was['added_by'] : $uid;
    if ($gOwner !== $uid) {
      if ($adder !== $uid) fail('Diese Person hat jemand anderes eingetragen', 403);
      if ($was === false) {
        $st = $db->prepare('SELECT 1 FROM emails WHERE uid = ?'); $st->execute([$uid]);
        if ($st->fetchColumn() === false) fail('Bitte hinterleg zuerst deine E-Mail-Adresse.', 422);
        $st = $db->prepare('SELECT COUNT(*) FROM guests WHERE plan_id = ? AND added_by = ?'); $st->execute([$g['planId'], $uid]);
        if ((int)$st->fetchColumn() >= 20) fail('Höchstens 20 weitere Personen pro Liste', 429);
      }
    }
    /* nur die Felder speichern, die die Oberfläche liest */
    $g = cleanEntry($g) + ['planId' => $g['planId'], 'name' => cleanText($g['name'] ?? '', 40), 'addedBy' => $adder];
    $db->prepare('INSERT INTO guests (id, plan_id, data, updated_at, added_by) VALUES (?, ?, ?, ?, ?) ON CONFLICT(id) DO UPDATE SET data = excluded.data, updated_at = excluded.updated_at')
       ->execute([$id, $g['planId'], enc($g), now(), $adder]);
    out(['ok' => true]);
  }
  case 'deleteGuest': {
    $id = $in['id'] ?? null;
    if (!validId($id)) fail('Ungültige ID');
    $st = $db->prepare('SELECT plan_id, added_by FROM guests WHERE id = ?'); $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row === false) out(['ok' => true]);
    $gp = $row['plan_id'];
    if (planExists($db, $gp) !== $uid && $row['added_by'] !== $uid) fail('Nur wer den Plan angelegt oder die Person eingetragen hat, kann sie entfernen', 403);
    $db->prepare('DELETE FROM guests WHERE id = ?')->execute([$id]);
    $db->prepare('DELETE FROM links WHERE plan_id = ? AND target = ?')->execute([$gp, 'g:' . $id]);
    $db->prepare('DELETE FROM guest_emails WHERE guest_id = ?')->execute([$id]);
    if ((string)$row['added_by'] !== '') dropOrphanEmail($db, (string)$row['added_by']);
    out(['ok' => true]);
  }
  case 'inviteGuest': {
    /* Admin hinterlegt die Adresse einer eingetragenen Person (ersetzt eine frühere) und schickt ihr ihren persönlichen Link.
       Leere Adresse entfernt die Einladung. */
    $pid = $in['planId'] ?? null; $gid = $in['guestId'] ?? null;
    if (!validId($pid) || !validId($gid)) fail('Ungültige Daten');
    if (planExists($db, $pid) !== $uid) fail('Nur wer den Plan angelegt hat, kann Personen einladen', 403);
    $guest = guestIn($db, $gid, $pid);
    if ($guest === null) fail('Person nicht gefunden', 404);
    /* Ändert oder entfernt der Admin eine Adresse, gilt der Link aus der früheren Mail nicht mehr (z. B. nach einem Tippfehler):
       Der persönliche Link entsteht beim nächsten Mal neu. Eine Person mit Gast-Eintrag hat ihren Link noch nicht geöffnet. */
    $st = $db->prepare('SELECT hmac FROM guest_emails WHERE guest_id = ?'); $st->execute([$gid]); $was = $st->fetchColumn();
    $newLink = fn() => $db->prepare('DELETE FROM links WHERE plan_id = ? AND target = ?')->execute([$pid, 'g:' . $gid]);
    $raw = trim((string)($in['email'] ?? ''));
    if ($raw === '') {
      $db->prepare('DELETE FROM guest_emails WHERE guest_id = ?')->execute([$gid]);
      if ($was !== false) $newLink();
      out(['ok' => true, 'invited' => false]);
    }
    $email = cleanEmail($raw);
    if ($email === null) fail('Bitte gib eine gültige E-Mail-Adresse ein.');
    $hmac = emailHmac($email);
    rateLimit($db, $hmac);
    if ($was !== false && !hash_equals((string)$was, $hmac)) $newLink();
    $db->prepare('INSERT INTO guest_emails (guest_id, plan_id, hmac, enc, created_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT(guest_id) DO UPDATE SET hmac = excluded.hmac, enc = excluded.enc, created_at = excluded.created_at')->execute([$gid, $pid, $hmac, emailEnc($email), now()]);
    respondThen(['ok' => true, 'invited' => true]);
    mailGuestInvite($db, $email, $guest, $pid, $gid, $uid, false);
    exit;
  }
  case 'resendLink': {
    /* Admin schickt einer Person ihren Link per Knopfdruck neu – an die hinterlegte Adresse, die er selbst nicht sieht */
    $pid = $in['planId'] ?? null; $target = (string)($in['target'] ?? '');
    if (!validId($pid) || !preg_match('/^(u:[a-z0-9]{16,40}|g:[a-z0-9]{4,40})$/', $target)) fail('Ungültige Daten');
    if (planExists($db, $pid) !== $uid) fail('Nur wer den Plan angelegt hat, kann Links verschicken', 403);
    $id = substr($target, 2);
    if ($target[0] === 'g') {
      $guest = guestIn($db, $id, $pid); if ($guest === null) fail('Person nicht gefunden', 404);
      $st = $db->prepare('SELECT hmac, enc FROM guest_emails WHERE guest_id = ?'); $st->execute([$id]);
    } else {
      if (voteOf($db, $id, $pid) === null) fail('Person nicht gefunden', 404);
      $st = $db->prepare('SELECT hmac, enc FROM emails WHERE uid = ?'); $st->execute([$id]);
    }
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $email = $row ? emailDec($row['enc']) : null;
    if ($email === null) fail('Für diese Person ist keine Adresse hinterlegt, die VacaySync verschicken kann.', 409);
    rateLimit($db, $row['hmac']);
    respondThen(['ok' => true]);
    if ($target[0] === 'g') { mailGuestInvite($db, $email, $guest, $pid, $id, $uid, true); exit; }
    /* Mail in der Sprache der Person, die sie bekommt (falls bekannt), sonst in der des Admins */
    mailLang(langOf($db, $id));
    $link = loginLink($db, $id); $name = aliasOf($db, $id); $admin = aliasOf($db, $uid); $plan = planName($db, $pid);
    $v = ['admin' => $admin, 'plan' => $plan];
    $blocks = [hello($name), ['p' => $admin !== '' ? tr('{admin} schickt dir deinen Link zum Urlaubsplan „{plan}“ noch einmal. Damit bist du wieder angemeldet und bearbeitest deine Einträge in:', $v)
                                                   : tr('Die Person, die den Plan angelegt hat, schickt dir deinen Link zum Urlaubsplan „{plan}“ noch einmal. Damit bist du wieder angemeldet und bearbeitest deine Einträge in:', $v)],
               ['list' => planList(plansOf($db, $id))], ['btn' => [$link, tr('Jetzt anmelden')]]];
    sendMail($email, tr('Dein Link zum Urlaubsplan „{plan}“', $v), array_merge($blocks, loginNotes()),
      $admin !== '' ? tr('{admin} dir deinen Link zum Urlaubsplan „{plan}“ noch einmal geschickt hat', $v)
                    : tr('die Person, die den Plan angelegt hat, dir deinen Link zum Urlaubsplan „{plan}“ noch einmal geschickt hat', $v));
    exit;
  }
  case 'redeemCode': {
    /* Freischalt-Code einlösen: gilt einmal und gehört danach diesem Konto. Nur Prüfsummen liegen auf dem Server (unlock-codes.php). */
    $code = preg_replace('/[^A-Z0-9]/', '', strtoupper((string)($in['code'] ?? '')));
    if (str_starts_with($code, 'VS') && strlen($code) === 18) $code = substr($code, 2);
    if (rateHit($db, 'code:' . hash_hmac('sha256', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? ''), mailKey()), 10)) fail('Zu viele Versuche. Bitte versuch es in einer Stunde noch einmal.', 429);
    $hash = hash('sha256', $code);
    $known = strlen($code) === 16 ? (include __DIR__ . '/unlock-codes.php') : [];
    if (!is_array($known) || !in_array($hash, $known, true)) fail('Dieser Code ist ungültig.', 404);
    $st = $db->prepare('SELECT uid FROM unlocks WHERE code_hash = ?'); $st->execute([$hash]); $who = $st->fetchColumn();
    if ($who !== false && $who !== $uid) fail('Dieser Code wurde schon eingelöst.', 409);
    if ($who === false) $db->prepare('INSERT INTO unlocks (code_hash, uid, at) VALUES (?, ?, ?)')->execute([$hash, $uid, now()]);
    out(['ok' => true, 'unlocked' => true]);
  }
  case 'claimGuest': {
    /* „Das bin ich“: Passt die Adresse zu der, die der Admin für diesen Gast hinterlegt hat, geht der persönliche Link an sie.
       Antwort immer gleich, damit niemand Adressen durchprobieren kann. */
    $pid = $in['planId'] ?? null; $gid = $in['guestId'] ?? null;
    if (!validId($pid) || !validId($gid)) fail('Ungültige Daten');
    $email = cleanEmail($in['email'] ?? '');
    if ($email === null) fail('Bitte gib eine gültige E-Mail-Adresse ein.');
    $hmac = emailHmac($email);
    rateLimit($db, $hmac);
    $st = $db->prepare('SELECT hmac FROM guest_emails WHERE guest_id = ? AND plan_id = ?'); $st->execute([$gid, $pid]);
    $known = $st->fetchColumn();
    $guest = $known !== false && hash_equals($known, $hmac) ? guestIn($db, $gid, $pid) : null;
    respondThen(['ok' => true]);
    if ($guest === null) exit;
    $link = siteUrl() . '#link-' . $pid . '.' . personToken($db, $pid, 'g:' . $gid);
    $name = cleanText($guest['name'] ?? '', 40); $plan = planName($db, $pid); $v = ['plan' => $plan];
    $blocks = array_merge([hello($name), ['p' => tr('du hast im Urlaubsplan „{plan}“ bei deinem Namen „Das bin ich“ gewählt. Hier ist dein persönlicher Link:', $v)], ['btn' => [$link, tr('Zum Urlaubsplan')]]], guestNotes());
    sendMail($email, tr('Dein Link zum Urlaubsplan „{plan}“', $v), $blocks, tr('im Urlaubsplan „{plan}“ jemand mit dieser Adresse „Das bin ich“ gewählt hat', $v));
    exit;
  }
  default: fail('Unbekannte Aktion', 404);
}
