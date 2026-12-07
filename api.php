<?php
// Relais : API de l'appli web (session + CSRF).
declare(strict_types=1);
session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 14, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
session_name('relais');
session_start();
require __DIR__ . '/lib.php';

$a = $_GET['a'] ?? '';
$nUsers = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();

switch ($a) {
  case 'me':
    $u = me($db);
    if ($u) { try { syncSheet($db); } catch (Throwable $e) {} }
    out($u ? state($db, $u) : ['setup' => $nUsers === 0], $u ? 200 : 401);

  case 'setup':
    csrf(); if ($nUsers > 0) out(['error' => 'Déjà configuré'], 403);
    $b = body(); $name = trim((string)($b['name'] ?? '')); $email = strtolower(trim((string)($b['email'] ?? ''))); $pw = (string)($b['password'] ?? '');
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pw) < 10) out(['error' => 'Nom, e-mail valide et mot de passe de 10 caractères minimum'], 400);
    $db->prepare('INSERT INTO users(name,email,role,pass,created) VALUES(?,?,?,?,?)')->execute([$name, $email, 'ad', password_hash($pw, PASSWORD_DEFAULT), time()]);
    session_regenerate_id(true); $_SESSION['uid'] = (int)$db->lastInsertId();
    out(state($db, me($db)));

  case 'login':
    csrf(); $b = body(); $email = strtolower(trim((string)($b['email'] ?? '')));
    $st = $db->prepare('SELECT * FROM users WHERE email=?'); $st->execute([$email]); $u = $st->fetch();
    if (!$u || !password_verify((string)($b['password'] ?? ''), $u['pass'])) { usleep(400000); out(['error' => 'E-mail ou mot de passe incorrect'], 401); }
    session_regenerate_id(true); $_SESSION['uid'] = (int)$u['id'];
    out(state($db, me($db)));

  case 'logout':
    csrf(); $_SESSION = []; session_destroy(); out(['ok' => true]);

  case 'state':
    $u = need($db); try { syncSheet($db); } catch (Throwable $e) {} out(state($db, $u));

  case 'sheet_sync':
    csrf(); $u = need($db, ['ad']); $r = syncSheet($db, true); out(['imported' => $r['imported'], 'msg' => $r['msg']] + state($db, $u));

  case 'save_leads':
    csrf(); $u = need($db); $s = settings($db); $in = body()['leads'] ?? [];
    $get = $db->prepare('SELECT data FROM leads WHERE id=?'); $put = $db->prepare('UPDATE leads SET data=?, cons=?, updated=? WHERE id=?');
    $allowed = ['tc' => ['st', 't', 'last', 'rdv', 'cons', 'cb', 'notes', 'h', 'q', 'cal', 'calev'], 'pa' => ['fb', 'est', 'dos', 'mt', 'st', 'h'], 'ad' => null][$u['role']];
    $db->beginTransaction();
    foreach ($in as $n) {
      if (!is_array($n) || empty($n['id'])) continue;
      $get->execute([(int)$n['id']]); $raw = $get->fetchColumn(); if ($raw === false) continue;
      $old = json_decode($raw, true); $new = $old;
      if ($u['role'] === 'pa' && (($old['cons'] ?? null) !== $u['name'] || empty($old['rdv']))) continue;
      foreach ($n as $k => $v) {
        if ($k === 'id' || $k === 'by') continue;
        if ($allowed !== null && !in_array($k, $allowed, true)) continue;
        $new[$k] = $v;
      }
      $new['h'] = mergeHist($old['h'] ?? [], is_array($n['h'] ?? null) ? $n['h'] : ($old['h'] ?? []), $u['name']);
      if ($u['role'] === 'tc' && in_array($new['st'] ?? '', ['RDV vu', 'Signé'], true) && ($old['st'] ?? '') !== $new['st']) $new['st'] = $old['st'];
      if ($u['role'] === 'pa' && !in_array($new['st'] ?? '', ['RDV vu', 'Signé', 'Annulé', 'RDV fixé'], true)) $new['st'] = $old['st'];
      if (($new['st'] ?? '') === 'RDV fixé' && (($old['st'] ?? '') !== 'RDV fixé' || ($old['rdv'] ?? null) !== ($new['rdv'] ?? null))) {
        if ($u['role'] === 'tc') $new['by'] = $u['name'];
        if (empty($new['cal']) && sendConfirm($new, $s)) $new['h'][] = ['d' => (int)(microtime(true) * 1000), 't' => 'Mail de confirmation envoyé depuis contact@info-lpp.ch', 'u' => 'Relais'];
      }
      $put->execute([json_encode($new, JSON_UNESCAPED_UNICODE), $new['cons'] ?? null, time(), (int)$n['id']]);
    }
    $db->commit();
    out(state($db, $u));

  case 'save_settings':
    csrf(); $u = need($db, ['ad']); $b = body();
    $up = $db->prepare('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v');
    foreach (DEFAULTS as $k => $def) {
      if (!array_key_exists($k, $b)) continue;
      $v = $b[$k];
      if (in_array($k, ['resend_key', 'calendly_token'], true) && ($v === 'configurée' || $v === null || $v === '')) continue;
      if (in_array($k, ['sheet_last', 'sheet_msg', 'mcp_token', 'sheet_map', 'push_token'], true)) continue;
      $v = is_numeric($def) ? (float)$v : mb_substr(trim((string)$v), 0, 600);
      $up->execute([$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
    }
    out(state($db, $u));

  case 'mcp_token':
    csrf(); $u = need($db, ['ad']); $t = bin2hex(random_bytes(24)); setSetting($db, 'mcp_token', $t);
    out(['mcp_url' => 'https://' . ($_SERVER['HTTP_HOST'] ?? 'call.leadpartner.ch') . '/mcp.php?token=' . $t]);

  case 'sheet_push':
    $t = (string)($_GET['token'] ?? ''); $exp = (string)settings($db)['push_token'];
    if ($exp === '' || !hash_equals($exp, $t)) out(['error' => 'jeton invalide'], 401);
    $b = body(); $head = $b['headers'] ?? null; $rows = $b['rows'] ?? null;
    if (!is_array($head) || !is_array($rows)) out(['error' => 'headers et rows attendus'], 400);
    setSetting($db, 'sheet_last', time()); out(importRows($db, $head, $rows, 'Google Sheet'));

  case 'push_token':
    csrf(); $u = need($db, ['ad']); $t = (string)settings($db)['push_token'];
    $bb = body(); if (isset($bb['set']) && preg_match('/^[a-f0-9]{48}$/', (string)$bb['set'])) { $t = $bb['set']; setSetting($db, 'push_token', $t); } elseif ($t === '' || !empty($bb['new'])) { $t = bin2hex(random_bytes(24)); setSetting($db, 'push_token', $t); }
    out(['push_url' => 'https://' . ($_SERVER['HTTP_HOST'] ?? 'call.leadpartner.ch') . '/api.php?a=sheet_push&token=' . $t]);

  case 'calendly_event':
    csrf(); need($db); $uri = (string)(body()['uri'] ?? ''); $tok = (string)settings($db)['calendly_token'];
    if ($tok === '' || !preg_match('#^https://api\.calendly\.com/scheduled_events/[A-Za-z0-9-]+$#', $uri)) out(['start' => null]);
    $ch = curl_init($uri); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok]]);
    $r = json_decode((string)curl_exec($ch), true); curl_close($ch);
    $st = $r['resource']['start_time'] ?? null; out(['start' => $st ? strtotime($st) * 1000 : null]);

  case 'mcp_info':
    $u = need($db, ['ad']); $t = (string)settings($db)['mcp_token'];
    out(['mcp_url' => $t ? 'https://' . ($_SERVER['HTTP_HOST'] ?? 'call.leadpartner.ch') . '/mcp.php?token=' . $t : '']);

  case 'user_create':
    csrf(); $u = need($db, ['ad']); $b = body();
    $name = trim((string)($b['name'] ?? '')); $email = strtolower(trim((string)($b['email'] ?? ''))); $role = (string)($b['role'] ?? ''); $pw = (string)($b['password'] ?? '');
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, ROLES, true) || strlen($pw) < 8) out(['error' => 'Nom, e-mail, rôle et mot de passe de 8 caractères minimum'], 400);
    try { $db->prepare('INSERT INTO users(name,email,role,pass,created) VALUES(?,?,?,?,?)')->execute([$name, $email, $role, password_hash($pw, PASSWORD_DEFAULT), time()]); }
    catch (PDOException $e) { out(['error' => 'Cet e-mail existe déjà'], 400); }
    out(state($db, $u));

  case 'user_password':
    csrf(); $u = need($db, ['ad']); $b = body(); $pw = (string)($b['password'] ?? '');
    if (strlen($pw) < 8) out(['error' => 'Mot de passe de 8 caractères minimum'], 400);
    $db->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash($pw, PASSWORD_DEFAULT), (int)($b['id'] ?? 0)]);
    out(state($db, $u));

  case 'user_delete':
    csrf(); $u = need($db, ['ad']); $id = (int)(body()['id'] ?? 0);
    if ($id === (int)$u['id']) out(['error' => 'Impossible de supprimer votre propre compte'], 400);
    $db->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
    out(state($db, $u));

  case 'import':
    csrf(); $u = need($db, ['ad']); $rows = body()['rows'] ?? [];
    $ins = $db->prepare('INSERT INTO leads(data,cons,updated) VALUES(?,?,?)'); $db->beginTransaction(); $n = 0;
    foreach ($rows as $r) {
      if (!is_array($r)) continue;
      $nom = trim(mb_substr((string)($r['nom'] ?? ''), 0, 80)); $tel = trim(mb_substr((string)($r['tel'] ?? ''), 0, 30));
      if ($nom === '' || $tel === '') continue;
      $d = ['nom' => $nom, 'tel' => $tel, 'em' => mb_substr((string)($r['em'] ?? ''), 0, 120), 'ville' => mb_substr((string)($r['ville'] ?? ''), 0, 80),
        'age' => (int)($r['age'] ?? 0) ?: null, 'ans' => (int)($r['ans'] ?? 0) ?: null, 'src' => mb_substr((string)($r['src'] ?? 'Import'), 0, 60),
        'st' => 'À appeler', 't' => 0, 'last' => null, 'rdv' => null, 'cons' => null, 'cb' => null, 'notes' => '', 'h' => [], 'q' => []];
      $ins->execute([json_encode($d, JSON_UNESCAPED_UNICODE), null, time()]); $n++;
    }
    $db->commit();
    out(['imported' => $n] + state($db, $u));

  case 'lead_delete':
    csrf(); $u = need($db, ['ad']); $db->prepare('DELETE FROM leads WHERE id=?')->execute([(int)(body()['id'] ?? 0)]);
    out(state($db, $u));

  default:
    out(['error' => 'unknown'], 404);
}
