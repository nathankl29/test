<?php
// Relais : coeur partagé (base, réglages, droits, synchro Sheet).
declare(strict_types=1);
date_default_timezone_set('Europe/Zurich');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$dataDir = getenv('RELAIS_DATA') ?: dirname(__DIR__, 2) . '/relais-data';
if (!is_dir($dataDir)) { @mkdir($dataDir, 0700, true); }
$db = new PDO('sqlite:' . $dataDir . '/relais.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA journal_mode=WAL');
$db->exec("CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT UNIQUE NOT NULL, role TEXT NOT NULL, pass TEXT NOT NULL, created INTEGER)");
$db->exec("CREATE TABLE IF NOT EXISTS leads(id INTEGER PRIMARY KEY, data TEXT NOT NULL, cons TEXT, updated INTEGER)");
$db->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT)");

const DEFAULTS = ['vu' => 20, 'sig' => 50, 'obj' => 800, 'oc' => 60, 'or' => 4, 'com' => 1.5, 'lp' => 40,
  'aircall_id' => '', 'aircall_pw' => '', 'resend_key' => '', 'mail_from' => 'Info LPP <contact@info-lpp.ch>', 'sheet_url' => '', 'sheet_last' => 0, 'sheet_msg' => '', 'mcp_token' => '', 'sheet_map' => '', 'push_token' => '', 'calendly' => '', 'calendly_token' => ''];
const ROLES = ['tc', 'pa', 'ad'];

function out($d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function body(): array { $b = json_decode(file_get_contents('php://input') ?: '[]', true); return is_array($b) ? $b : []; }
function settings(PDO $db): array {
  $s = DEFAULTS;
  foreach ($db->query('SELECT k,v FROM settings') as $r) { $s[$r['k']] = json_decode($r['v'], true); }
  return $s;
}
function me(PDO $db): ?array {
  if (empty($_SESSION['uid'])) return null;
  $st = $db->prepare('SELECT id,name,email,role FROM users WHERE id=?'); $st->execute([$_SESSION['uid']]);
  return $st->fetch() ?: null;
}
function need(PDO $db, array $roles = ROLES): array {
  $u = me($db); if (!$u) out(['error' => 'auth'], 401);
  if (!in_array($u['role'], $roles, true)) out(['error' => 'forbidden'], 403);
  return $u;
}
function csrf(): void {
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') out(['error' => 'method'], 405);
  if (($_SERVER['HTTP_X_RELAIS'] ?? '') !== '1') out(['error' => 'csrf'], 403);
}
function allLeads(PDO $db): array {
  $r = [];
  foreach ($db->query('SELECT id,data FROM leads ORDER BY id') as $row) { $d = json_decode($row['data'], true); $d['id'] = (int)$row['id']; $r[] = $d; }
  return $r;
}
function visible(array $u, array $leads): array {
  if ($u['role'] === 'ad') return $leads;
  if ($u['role'] === 'pa') return array_values(array_filter($leads, fn($l) => ($l['cons'] ?? null) === $u['name'] && !empty($l['rdv'])));
  return array_map(function ($l) { unset($l['est'], $l['mt']); return $l; }, $leads);
}
function visibleSettings(array $u, array $s): array {
  $keep = ['ad' => array_keys($s), 'tc' => ['vu', 'sig', 'obj', 'oc', 'or', 'aircall_id', 'aircall_pw', 'calendly'], 'pa' => ['com', 'lp']][$u['role']];
  $r = array_intersect_key($s, array_flip($keep));
  if (isset($r['resend_key'])) $r['resend_key'] = $r['resend_key'] ? 'configurée' : '';
  if (isset($r['calendly_token'])) $r['calendly_token'] = $r['calendly_token'] ? 'configurée' : '';
  unset($r['mcp_token'], $r['push_token']);
  return $r;
}
function gainOf(array $l, array $s): float { $st = $l['st'] ?? ''; return $st === 'RDV vu' ? (float)$s['vu'] : ($st === 'Signé' ? (float)$s['vu'] + (float)$s['sig'] : 0.0); }
function state(PDO $db, array $u): array {
  $s = settings($db); $leads = allLeads($db);
  $partners = array_column($db->query("SELECT name FROM users WHERE role='pa' ORDER BY name")->fetchAll(), 'name');
  $rank = [];
  foreach ($db->query("SELECT name FROM users WHERE role='tc'")->fetchAll() as $t) $rank[$t['name']] = ['name' => $t['name'], 'vus' => 0, 'gains' => 0];
  foreach ($leads as $l) { $b = $l['by'] ?? null; if ($b && isset($rank[$b])) { $g = gainOf($l, $s); $rank[$b]['gains'] += $g; if ($g > 0) $rank[$b]['vus']++; } }
  usort($rank, fn($a, $b) => $b['gains'] <=> $a['gains']);
  $r = ['me' => $u, 'settings' => visibleSettings($u, $s), 'leads' => visible($u, $leads), 'partners' => $partners, 'rank' => array_values($rank)];
  if ($u['role'] === 'ad') $r['users'] = $db->query('SELECT id,name,email,role,created FROM users ORDER BY role,name')->fetchAll();
  return $r;
}
function mergeHist(array $old, array $new, string $who): array {
  $add = array_slice($new, count($old));
  foreach ($add as &$h) { if (!is_array($h)) continue; $h['u'] = $who; $h['t'] = mb_substr((string)($h['t'] ?? ''), 0, 300); }
  return array_values(array_merge($old, array_filter($add, 'is_array')));
}
function sendConfirm(array $l, array $s): bool {
  if (empty($s['resend_key']) || empty($l['em']) || empty($l['rdv'])) return false;
  $tz = new DateTimeZone('Europe/Zurich'); $d = (new DateTime('@' . intdiv((int)$l['rdv'], 1000)))->setTimezone($tz);
  $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
  $mois = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
  $j = $jours[(int)$d->format('w')] . ' ' . $d->format('j') . ' ' . $mois[(int)$d->format('n') - 1]; $h = $d->format('H:i');
  $parts = explode(' ', (string)$l['nom']); $nom = $parts[0] ?? ''; $pre = implode(' ', array_slice($parts, 1));
  $e = fn($x) => htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8');
  $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#1d1d1f;line-height:1.5">'
    . '<p>Bonjour ' . $e("$pre $nom") . ',</p>'
    . '<p>Suite à notre échange téléphonique, votre rendez-vous avec ' . $e($l['cons'] ?? 'notre conseiller') . ', conseiller Info LPP, est confirmé le <b>' . $e($j) . ' à ' . $e($h) . '</b>. Il dure environ 20 minutes et il vous appellera au ' . $e($l['tel'] ?? '') . '.</p>'
    . '<p>Pensez à garder sous la main votre dernier certificat de prévoyance.</p><p>L\'équipe Info LPP<br>contact@info-lpp.ch</p></div>';
  $ch = curl_init('https://api.resend.com/emails');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $s['resend_key'], 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode(['from' => $s['mail_from'], 'to' => [$l['em']], 'subject' => "Confirmation de votre rendez-vous du $j à $h", 'html' => $html], JSON_UNESCAPED_UNICODE)]);
  curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return $code >= 200 && $code < 300;
}

function setSetting(PDO $db, string $k, $v): void { $db->prepare('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, json_encode($v, JSON_UNESCAPED_UNICODE)]); }
function normH(string $s): string { $s = mb_strtolower(trim($s)); $s = strtr($s, ['é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','à'=>'a','â'=>'a','î'=>'i','ï'=>'i','ô'=>'o','ù'=>'u','û'=>'u','ç'=>'c']); return preg_replace('/[^a-z0-9]/', '', $s); }
function phoneKey(string $t): string { $d = preg_replace('/\D/', '', $t); return substr($d, -9); }
function syncSheet(PDO $db, bool $force = false): array {
  $s = settings($db); $url = trim((string)$s['sheet_url']);
  if ($url === '') return ['imported' => 0, 'msg' => ''];
  if (!$force && time() - (int)$s['sheet_last'] < 120) return ['imported' => 0, 'msg' => (string)$s['sheet_msg']];
  setSetting($db, 'sheet_last', time());
  if (!preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $url, $m)) { setSetting($db, 'sheet_msg', 'Lien de Sheet invalide'); return ['imported' => 0, 'msg' => 'Lien de Sheet invalide']; }
  $gid = preg_match('/[#&?]gid=(\d+)/', $url, $g) ? $g[1] : '0';
  $ch = curl_init((getenv("RELAIS_SHEET_BASE") ?: "https://docs.google.com") . "/spreadsheets/d/{$m[1]}/export?format=csv&gid=$gid");
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 20]);
  $csv = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $ct = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE); curl_close($ch);
  if ($code !== 200 || stripos($ct, 'text/csv') === false || !is_string($csv)) {
    $msg = 'Sheet inaccessible : partage-le en « Tous les utilisateurs disposant du lien », rôle Lecteur.'; setSetting($db, 'sheet_msg', $msg); return ['imported' => 0, 'msg' => $msg];
  }
  $fh = fopen('php://temp', 'r+'); fwrite($fh, $csv); rewind($fh);
  $head = fgetcsv($fh, 0, ',', '"', ''); if (!$head) { setSetting($db, 'sheet_msg', 'Sheet vide'); return ['imported' => 0, 'msg' => 'Sheet vide']; }
  $rows = []; while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) $rows[] = $row; fclose($fh);
  return importRows($db, $head, $rows, 'Google Sheet');
}
function importRows(PDO $db, array $head, array $rows, string $via): array {
  $alias = ['full' => ['fullname', 'nomcomplet', 'nomprenom', 'prenomnom', 'name'], 'pre' => ['prenom', 'firstname'], 'nom' => ['nom', 'lastname', 'nomdefamille'],
    'tel' => ['telephone', 'tel', 'phonenumber', 'phone', 'numero', 'mobile', 'portable', 'natel'], 'em' => ['email', 'mail', 'adressemail', 'courriel'],
    'ville' => ['ville', 'city', 'localite', 'lieucandidat', 'lieu', 'commune', 'adresse', 'npa'], 'age' => ['age'], 'ans' => ['anneesensuisse', 'ansensuisse', 'dureetotalech', 'dureech', 'dureesuisse', 'dureetotale', 'anciennete', 'annees', 'nombredannees'], 'src' => ['source', 'campagne', 'campaignname', 'campaign', 'platform']];
  $map = [];
  foreach ($head as $i => $hd) { $n = normH((string)$hd); foreach ($alias as $f => $list) { if (isset($map[$f])) continue; if (in_array($n, $list, true)) { $map[$f] = $i; continue 2; } } }
  foreach ($head as $i => $hd) { $n = normH((string)$hd); if (in_array($i, $map, true)) continue; foreach ($alias as $f => $list) { if (isset($map[$f])) continue; foreach ($list as $a) if (strlen($a) > 3 && str_contains($n, $a)) { $map[$f] = $i; continue 3; } } }
  $labels = ['full' => 'Nom complet', 'pre' => 'Prénom', 'nom' => 'Nom', 'tel' => 'Téléphone', 'em' => 'E-mail', 'ville' => 'Ville', 'age' => 'Âge', 'ans' => 'Années en Suisse', 'src' => 'Source'];
  $mapView = []; $extraCols = [];
  foreach ($head as $i => $hd) { $f = array_search($i, $map, true); if ($f !== false) $mapView[] = [(string)$hd, $labels[$f]]; elseif (trim((string)$hd) !== '') { $mapView[] = [(string)$hd, 'Infos de la fiche']; $extraCols[$i] = trim((string)$hd); } }
  setSetting($db, 'sheet_map', json_encode($mapView, JSON_UNESCAPED_UNICODE));
  if (!isset($map['tel'])) { $msg = 'Colonne téléphone introuvable dans le Sheet'; setSetting($db, 'sheet_msg', $msg); return ['imported' => 0, 'msg' => $msg]; }
  $known = [];
  foreach ($db->query('SELECT data FROM leads') as $r) { $d = json_decode($r['data'], true); $k = phoneKey((string)($d['tel'] ?? '')); if ($k !== '') $known[$k] = 1; }
  $ins = $db->prepare('INSERT INTO leads(data,cons,updated) VALUES(?,?,?)'); $n = 0; $db->beginTransaction();
  foreach ($rows as $row) { if (!is_array($row)) continue;
    $get = fn($f) => isset($map[$f]) ? trim((string)($row[$map[$f]] ?? '')) : '';
    $tel = preg_replace('/^p:/i', '', $get('tel')); $k = phoneKey($tel); if ($k === '' || strlen($k) < 8 || isset($known[$k])) continue;
    $nom = trim($get('nom') . ' ' . $get('pre'));
    if ($nom === '' && $get('full') !== '') { $p = preg_split('/\s+/', $get('full')); $last = array_pop($p); $nom = trim($last . ' ' . implode(' ', $p)); }
    if ($nom === '') $nom = 'Sans nom';
    $d = ['nom' => mb_substr($nom, 0, 80), 'tel' => mb_substr($tel, 0, 30), 'em' => mb_substr($get('em'), 0, 120), 'ville' => mb_substr($get('ville'), 0, 80),
      'age' => (int)$get('age') ?: null, 'ans' => (int)$get('ans') ?: null, 'src' => mb_substr($get('src') ?: 'Google Sheet', 0, 60),
      'st' => 'À appeler', 't' => 0, 'last' => null, 'rdv' => null, 'cons' => null, 'cb' => null, 'notes' => '', 'h' => [['d' => (int)(microtime(true) * 1000), 't' => 'Lead importé depuis le Google Sheet', 'u' => 'Relais']], 'q' => []];
    $x = []; foreach ($extraCols as $ci => $lab) { $v = trim((string)($row[$ci] ?? '')); if ($v !== '') $x[mb_substr($lab, 0, 60)] = mb_substr($v, 0, 600); } if ($x) $d['x'] = $x;
    $ins->execute([json_encode($d, JSON_UNESCAPED_UNICODE), null, time()]); $known[$k] = 1; $n++;
  }
  $db->commit();
  $msg = 'Synchronisé le ' . (new DateTime('now', new DateTimeZone('Europe/Zurich')))->format('d.m.Y à H:i') . ' : ' . $n . ' nouveau' . ($n > 1 ? 'x' : '') . ' lead' . ($n > 1 ? 's' : '');
  setSetting($db, 'sheet_msg', $msg);
  return ['imported' => $n, 'msg' => $msg];
}

