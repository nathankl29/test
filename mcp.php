<?php
// Relais : serveur MCP (HTTP, JSON-RPC 2.0) pour piloter l'appli depuis Claude.
declare(strict_types=1);
require __DIR__ . '/lib.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Mcp-Session-Id, Mcp-Protocol-Version');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') { http_response_code(204); exit; }

$token = (string)($_GET['token'] ?? '');
if ($token === '' && preg_match('/Bearer\s+(\S+)/', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $mm)) $token = $mm[1];
$expected = (string)settings($db)['mcp_token'];
if ($expected === '' || !hash_equals($expected, $token)) { http_response_code(401); echo json_encode(['error' => 'Jeton MCP invalide']); exit; }
if ($method === 'GET') { http_response_code(405); header('Allow: POST'); exit; }

function rpc($id, $result): array { return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]; }
function rpcErr($id, int $code, string $msg): array { return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]]; }
function txt($data): array { return ['content' => [['type' => 'text', 'text' => is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]]]; }
function leadById(PDO $db, int $id): ?array { $s = $db->prepare('SELECT data FROM leads WHERE id=?'); $s->execute([$id]); $r = $s->fetchColumn(); if ($r === false) return null; $d = json_decode($r, true); $d['id'] = $id; return $d; }
function saveLead(PDO $db, array $l): void { $id = (int)$l['id']; unset($l['id']); $db->prepare('UPDATE leads SET data=?, cons=?, updated=? WHERE id=?')->execute([json_encode($l, JSON_UNESCAPED_UNICODE), $l['cons'] ?? null, time(), $id]); }
function brief(array $l): array {
  $r = ['id' => $l['id'], 'nom' => $l['nom'] ?? '', 'tel' => $l['tel'] ?? '', 'email' => $l['em'] ?? '', 'ville' => $l['ville'] ?? '', 'statut' => $l['st'] ?? '', 'tentatives' => $l['t'] ?? 0, 'partenaire' => $l['cons'] ?? null, 'fixe_par' => $l['by'] ?? null];
  if (!empty($l['rdv'])) $r['rdv'] = date('Y-m-d H:i', intdiv((int)$l['rdv'], 1000));
  foreach (['fb' => 'retour', 'dos' => 'dossier', 'est' => 'avoir_estime', 'mt' => 'montant_transfere'] as $k => $n) if (isset($l[$k]) && $l[$k] !== null) $r[$n] = $l[$k];
  return $r;
}
const STATUTS = ['À appeler', 'Rappel', 'Injoignable', 'Pas intéressé', 'RDV fixé', 'RDV vu', 'Signé', 'Annulé'];
const DOSSIERS = ['En cours', 'Signé', 'Transféré', 'Perdu'];

$TOOLS = [
  ['name' => 'stats_relais', 'description' => "Vue d'ensemble de Relais : leads par statut, RDV fixés, vus, signés, retours partenaires en retard, montants LPP transférés, commission totale, part LeadPartner et coût du call center.", 'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
  ['name' => 'lister_leads', 'description' => 'Liste les leads, filtrables par statut, partenaire ou texte (nom, téléphone, e-mail, ville).', 'inputSchema' => ['type' => 'object', 'properties' => [
    'statut' => ['type' => 'string', 'enum' => STATUTS], 'partenaire' => ['type' => 'string'], 'recherche' => ['type' => 'string'], 'limite' => ['type' => 'integer', 'default' => 50]]]],
  ['name' => 'voir_lead', 'description' => "Fiche complète d'un lead avec son historique et ses notes.", 'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']]],
  ['name' => 'modifier_lead', 'description' => "Modifie un lead : coordonnées, statut, partenaire, date de RDV (AAAA-MM-JJ HH:MM, heure de Genève), note, retour partenaire (vu / pasvu), dossier, avoir estimé, montant transféré. Chaque changement est inscrit dans l'historique.", 'inputSchema' => ['type' => 'object', 'properties' => [
    'id' => ['type' => 'integer'], 'nom' => ['type' => 'string', 'description' => 'Nom puis prénom'], 'tel' => ['type' => 'string'], 'email' => ['type' => 'string'], 'ville' => ['type' => 'string'],
    'statut' => ['type' => 'string', 'enum' => STATUTS], 'partenaire' => ['type' => 'string'], 'rdv' => ['type' => 'string'], 'note' => ['type' => 'string', 'description' => 'Ajoutée aux notes existantes'],
    'retour' => ['type' => 'string', 'enum' => ['vu', 'pasvu']], 'dossier' => ['type' => 'string', 'enum' => DOSSIERS], 'avoir_estime' => ['type' => 'number'], 'montant_transfere' => ['type' => 'number']], 'required' => ['id']]],
  ['name' => 'ajouter_leads', 'description' => 'Ajoute des leads à appeler (doublons de téléphone ignorés).', 'inputSchema' => ['type' => 'object', 'properties' => ['leads' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
    'nom' => ['type' => 'string'], 'prenom' => ['type' => 'string'], 'tel' => ['type' => 'string'], 'email' => ['type' => 'string'], 'ville' => ['type' => 'string'], 'age' => ['type' => 'integer'], 'annees_suisse' => ['type' => 'integer'], 'source' => ['type' => 'string']], 'required' => ['nom', 'tel']]]], 'required' => ['leads']]],
  ['name' => 'supprimer_lead', 'description' => 'Supprime définitivement un lead.', 'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']]],
  ['name' => 'lister_comptes', 'description' => "Liste les comptes de l'équipe (téléconseillers, partenaires, admins).", 'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
  ['name' => 'creer_compte', 'description' => 'Crée un compte. Rôles : tc (téléconseiller), pa (partenaire conseiller), ad (admin). Mot de passe provisoire de 8 caractères minimum.', 'inputSchema' => ['type' => 'object', 'properties' => [
    'nom' => ['type' => 'string'], 'email' => ['type' => 'string'], 'role' => ['type' => 'string', 'enum' => ['tc', 'pa', 'ad']], 'mot_de_passe' => ['type' => 'string']], 'required' => ['nom', 'email', 'role', 'mot_de_passe']]],
  ['name' => 'supprimer_compte', 'description' => "Supprime le compte d'un membre de l'équipe.", 'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']]],
  ['name' => 'lire_parametres', 'description' => 'Paramètres : commission LPP (%), part LeadPartner (%), paye call center par RDV vu et bonus signature (€), objectifs, accès Aircall, Sheet lié, expéditeur des mails.', 'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
  ['name' => 'modifier_parametres', 'description' => 'Modifie un ou plusieurs paramètres.', 'inputSchema' => ['type' => 'object', 'properties' => [
    'com' => ['type' => 'number', 'description' => 'Commission LPP en %'], 'lp' => ['type' => 'number', 'description' => 'Part LeadPartner en %'], 'vu' => ['type' => 'number'], 'sig' => ['type' => 'number'], 'obj' => ['type' => 'number'], 'oc' => ['type' => 'number'], 'or' => ['type' => 'number'],
    'aircall_id' => ['type' => 'string'], 'aircall_pw' => ['type' => 'string'], 'resend_key' => ['type' => 'string'], 'mail_from' => ['type' => 'string'], 'sheet_url' => ['type' => 'string']]]],
  ['name' => 'synchroniser_sheet', 'description' => 'Importe tout de suite les nouveaux leads du Google Sheet lié.', 'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
];

function callTool(PDO $db, string $name, array $a) {
  $s = settings($db);
  switch ($name) {
    case 'stats_relais':
      $L = allLeads($db); $by = []; foreach ($L as $l) { $st = $l['st'] ?? '?'; $by[$st] = ($by[$st] ?? 0) + 1; }
      $now = microtime(true) * 1000; $tr = 0; $com = 0; $proj = 0; $cc = 0; $late = 0;
      foreach ($L as $l) {
        $cc += gainOf($l, $s);
        if (($l['st'] ?? '') === 'RDV fixé' && !empty($l['rdv']) && $l['rdv'] < $now) $late++;
        if (($l['dos'] ?? '') === 'Transféré') { $tr += (float)($l['mt'] ?? 0); $com += (float)($l['mt'] ?? 0) * $s['com'] / 100; }
        elseif (in_array($l['dos'] ?? '', ['En cours', 'Signé'], true)) $proj += (float)($l['mt'] ?? $l['est'] ?? 0) * $s['com'] / 100;
      }
      return ['leads_total' => count($L), 'par_statut' => $by, 'retours_partenaires_en_retard' => $late, 'montant_lpp_transfere_chf' => $tr, 'commission_totale_chf' => round($com, 2),
        'part_leadpartner_chf' => round($com * $s['lp'] / 100, 2), 'projection_part_leadpartner_chf' => round($proj * $s['lp'] / 100, 2), 'cout_call_center_eur' => $cc];
    case 'lister_leads':
      $q = mb_strtolower((string)($a['recherche'] ?? '')); $lim = max(1, min(500, (int)($a['limite'] ?? 50))); $out = [];
      foreach (array_reverse(allLeads($db)) as $l) {
        if (!empty($a['statut']) && ($l['st'] ?? '') !== $a['statut']) continue;
        if (!empty($a['partenaire']) && mb_strtolower((string)($l['cons'] ?? '')) !== mb_strtolower($a['partenaire'])) continue;
        if ($q !== '' && !str_contains(mb_strtolower(($l['nom'] ?? '') . ' ' . ($l['tel'] ?? '') . ' ' . ($l['em'] ?? '') . ' ' . ($l['ville'] ?? '')), $q)) continue;
        $out[] = brief($l); if (count($out) >= $lim) break;
      }
      return ['nombre' => count($out), 'leads' => $out];
    case 'voir_lead':
      $l = leadById($db, (int)($a['id'] ?? 0)); if (!$l) throw new RuntimeException('Lead introuvable');
      $r = brief($l); $r['infos_sheet'] = $l['x'] ?? new stdClass(); $r['notes'] = $l['notes'] ?? ''; $r['qualification'] = $l['q'] ?? [];
      $r['historique'] = array_map(fn($h) => date('Y-m-d H:i', intdiv((int)($h['d'] ?? 0), 1000)) . ' ' . ($h['t'] ?? '') . (isset($h['u']) ? ' (' . $h['u'] . ')' : ''), $l['h'] ?? []);
      return $r;
    case 'modifier_lead':
      $l = leadById($db, (int)($a['id'] ?? 0)); if (!$l) throw new RuntimeException('Lead introuvable');
      $ch = []; $map = ['nom' => 'nom', 'tel' => 'tel', 'email' => 'em', 'ville' => 'ville', 'statut' => 'st', 'partenaire' => 'cons', 'retour' => 'fb', 'dossier' => 'dos', 'avoir_estime' => 'est', 'montant_transfere' => 'mt'];
      foreach ($map as $in => $k) if (array_key_exists($in, $a)) { $l[$k] = $a[$in]; $ch[] = $in . ' : ' . (is_scalar($a[$in]) ? $a[$in] : json_encode($a[$in])); }
      if (!empty($a['rdv'])) { $d = DateTime::createFromFormat('Y-m-d H:i', (string)$a['rdv'], new DateTimeZone('Europe/Zurich')); if (!$d) throw new RuntimeException('Date de RDV au format AAAA-MM-JJ HH:MM'); $l['rdv'] = $d->getTimestamp() * 1000; $ch[] = 'rdv : ' . $a['rdv']; }
      if (!empty($a['note'])) { $l['notes'] = trim(($l['notes'] ?? '') . "\n" . $a['note']); $ch[] = 'note ajoutée'; }
      if (isset($a['retour'])) { if ($a['retour'] === 'vu') { $l['st'] = 'RDV vu'; $l['dos'] = $l['dos'] ?? 'En cours'; } else $l['st'] = 'Annulé'; }
      if (isset($a['dossier'])) $l['st'] = in_array($a['dossier'], ['Signé', 'Transféré'], true) ? 'Signé' : 'RDV vu';
      if (isset($a['montant_transfere']) && (float)$a['montant_transfere'] > 0) { $l['dos'] = 'Transféré'; $l['st'] = 'Signé'; }
      $l['h'][] = ['d' => (int)(microtime(true) * 1000), 't' => 'Modifié via Claude : ' . implode(', ', $ch), 'u' => 'Admin (MCP)'];
      saveLead($db, $l); return brief($l);
    case 'ajouter_leads':
      $known = []; foreach (allLeads($db) as $l) $known[phoneKey((string)($l['tel'] ?? ''))] = 1;
      $ins = $db->prepare('INSERT INTO leads(data,cons,updated) VALUES(?,?,?)'); $n = 0; $skip = 0;
      foreach ((array)($a['leads'] ?? []) as $r) {
        $tel = trim((string)($r['tel'] ?? '')); $k = phoneKey($tel); if ($k === '' || isset($known[$k])) { $skip++; continue; }
        $d = ['nom' => trim(($r['nom'] ?? '') . ' ' . ($r['prenom'] ?? '')), 'tel' => $tel, 'em' => (string)($r['email'] ?? ''), 'ville' => (string)($r['ville'] ?? ''), 'age' => isset($r['age']) ? (int)$r['age'] : null,
          'ans' => isset($r['annees_suisse']) ? (int)$r['annees_suisse'] : null, 'src' => (string)($r['source'] ?? 'Claude'), 'st' => 'À appeler', 't' => 0, 'last' => null, 'rdv' => null, 'cons' => null, 'cb' => null, 'notes' => '',
          'h' => [['d' => (int)(microtime(true) * 1000), 't' => 'Lead ajouté via Claude', 'u' => 'Admin (MCP)']], 'q' => []];
        $ins->execute([json_encode($d, JSON_UNESCAPED_UNICODE), null, time()]); $known[$k] = 1; $n++;
      }
      return ['ajoutes' => $n, 'doublons_ignores' => $skip];
    case 'supprimer_lead':
      $db->prepare('DELETE FROM leads WHERE id=?')->execute([(int)($a['id'] ?? 0)]); return 'Lead supprimé';
    case 'lister_comptes':
      return $db->query('SELECT id,name AS nom,email,role FROM users ORDER BY role,name')->fetchAll();
    case 'creer_compte':
      $email = strtolower(trim((string)($a['email'] ?? ''))); $role = (string)($a['role'] ?? ''); $pw = (string)($a['mot_de_passe'] ?? '');
      if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, ROLES, true) || strlen($pw) < 8 || trim((string)($a['nom'] ?? '')) === '') throw new RuntimeException('Nom, e-mail, rôle et mot de passe de 8 caractères minimum');
      $db->prepare('INSERT INTO users(name,email,role,pass,created) VALUES(?,?,?,?,?)')->execute([trim($a['nom']), $email, $role, password_hash($pw, PASSWORD_DEFAULT), time()]);
      return 'Compte créé : ' . trim($a['nom']) . ' (' . $role . ')';
    case 'supprimer_compte':
      $db->prepare('DELETE FROM users WHERE id=?')->execute([(int)($a['id'] ?? 0)]); return 'Compte supprimé';
    case 'lire_parametres':
      $r = $s; unset($r['mcp_token'], $r['sheet_last'], $r['push_token']); $r['resend_key'] = $r['resend_key'] ? 'configurée' : 'absente'; return $r;
    case 'modifier_parametres':
      $done = [];
      foreach (DEFAULTS as $k => $def) {
        if (!array_key_exists($k, $a) || in_array($k, ['mcp_token', 'sheet_last', 'sheet_msg', 'sheet_map', 'push_token'], true)) continue;
        setSetting($db, $k, is_numeric($def) ? (float)$a[$k] : mb_substr(trim((string)$a[$k]), 0, 600)); $done[] = $k;
      }
      return 'Paramètres modifiés : ' . ($done ? implode(', ', $done) : 'aucun');
    case 'synchroniser_sheet':
      return syncSheet($db, true);
  }
  throw new RuntimeException('Outil inconnu');
}

$in = json_decode(file_get_contents('php://input') ?: 'null', true);
$batch = is_array($in) && array_is_list($in); $msgs = $batch ? $in : [$in]; $res = [];
foreach ($msgs as $m) {
  if (!is_array($m) || !isset($m['method'])) { $res[] = rpcErr(null, -32600, 'Requête invalide'); continue; }
  $id = $m['id'] ?? null; $p = $m['params'] ?? [];
  if (!array_key_exists('id', $m)) continue; // notification
  try {
    switch ($m['method']) {
      case 'initialize':
        $res[] = rpc($id, ['protocolVersion' => (string)($p['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => ['listChanged' => false]],
          'serverInfo' => ['name' => 'relais', 'title' => 'Relais (call center LeadPartner)', 'version' => '1.0.0'],
          'instructions' => "Relais pilote le call center LeadPartner (call.leadpartner.ch) : leads à appeler, RDV fixés pour les partenaires conseillers, retours RDV vu ou pas vu, dossiers LPP et commissions (1,5 % du montant transféré par défaut, 40 % pour LeadPartner). Utilise lister_leads ou stats_relais avant de modifier."]);
        break;
      case 'ping': $res[] = rpc($id, new stdClass()); break;
      case 'tools/list': $res[] = rpc($id, ['tools' => $TOOLS]); break;
      case 'tools/call':
        try { $res[] = rpc($id, txt(callTool($db, (string)($p['name'] ?? ''), (array)($p['arguments'] ?? [])))); }
        catch (Throwable $e) { $res[] = rpc($id, ['content' => [['type' => 'text', 'text' => 'Erreur : ' . $e->getMessage()]], 'isError' => true]); }
        break;
      case 'resources/list': $res[] = rpc($id, ['resources' => []]); break;
      case 'prompts/list': $res[] = rpc($id, ['prompts' => []]); break;
      default: $res[] = rpcErr($id, -32601, 'Méthode inconnue');
    }
  } catch (Throwable $e) { $res[] = rpcErr($id, -32603, $e->getMessage()); }
}
if (!$res) { http_response_code(202); exit; }
echo json_encode($batch ? $res : $res[0], JSON_UNESCAPED_UNICODE);
