<?php
/* E-maily ze služby FaqrAi na Cloudflare (aktivační kód a odkaz k platbě po objednávce, upozornění pro vydavatele).
   Služba nemá SMTP; posílá sem požadavek podepsaný svým klíčem (Ed25519, doména FQ-POSTA1) a tady se odešle
   přes schránku podpora@faqrai.cz (údaje v podpora-smtp.php – vytvoří je nahrávání webu z GitHub secretů, v gitu nejsou).
   Ochrana: podpis klíčem služby (veřejný klíč = cloudKey ve web/config.js), čas ±5 minut, každý podpis jen jednou,
   nejvýš 300 e-mailů za den, pevný odesílatel, jeden příjemce. */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const OD = 'podpora@faqrai.cz';
const DENNI_LIMIT = 300;
const KLIC_SLUZBY = 'EEEiSc+jCpcOaEZhSiUK6BGfgpbMeuxdOPxC9oOch+c=';   // = cloudKey ve web/config.js a src/licence-public-key-cloud.txt
$klicSluzby = getenv('FAQRAI_TEST_KLIC_SLUZBY') ?: KLIC_SLUZBY;   // jen pro místní test (na hostingu proměnná není)

function odpoved(int $kod, array $data): void { http_response_code($kod); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function smtpNastaveni(): ?array {
  foreach ([__DIR__ . '/podpora-smtp.php', __DIR__ . '/../podpora-smtp.php'] as $f) if (is_file($f)) { $c = include $f; if (is_array($c) && !empty($c['heslo'])) return $c + ['server' => 'smtp.zoner.com', 'port' => 587, 'uzivatel' => OD]; }
  return null;
}
function hlavicka(string $s): string { return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }
function smtpOdesli(string $komu, string $predmet, string $telo, string $odpovedNa, ?string &$chyba = null): bool {
  $c = smtpNastaveni(); if (!$c) { $chyba = 'SMTP není nastavené'; return false; }
  $port = (int)($c['port'] ?? 587); $uziv = $c['uzivatel'] ?? OD;
  $sock = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $c['server'] . ':' . $port, $en, $es, 20, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ($c['tlsOverit'] ?? true) ? ['peer_name' => $c['server']] : ['verify_peer' => false, 'verify_peer_name' => false]]));
  if (!$sock) { $chyba = "spojení: $es"; return false; }
  stream_set_timeout($sock, 20);
  $cti = function () use ($sock): string { $r = ''; while (($l = fgets($sock, 1024)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
  $prikaz = function (string $p, array $ok) use ($sock, $cti): string { if ($p !== '') fwrite($sock, $p . "\r\n"); $r = $cti(); if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new RuntimeException(trim($r)); return $r; };
  try {
    $prikaz('', [220]); $host = 'faqrai.cz';
    $prikaz("EHLO $host", [250]);
    if ($port !== 465) { $prikaz('STARTTLS', [220]); if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('STARTTLS selhal'); $prikaz("EHLO $host", [250]); }
    $prikaz('AUTH LOGIN', [334]); $prikaz(base64_encode($uziv), [334]); $prikaz(base64_encode($c['heslo']), [235]);
    $prikaz('MAIL FROM:<' . OD . '>', [250]); $prikaz('RCPT TO:<' . $komu . '>', [250, 251]); $prikaz('DATA', [354]);
    $h = "From: FaqrAi <" . OD . ">\r\nTo: <$komu>\r\nSubject: " . hlavicka($predmet) . "\r\nDate: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . "@faqrai.cz>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n"
      . ($odpovedNa !== '' ? "Reply-To: <$odpovedNa>\r\n" : '') . "Auto-Submitted: auto-generated\r\n";
    $prikaz($h . "\r\n" . chunk_split(base64_encode(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $telo)))) . "\r\n.", [250]); $prikaz('QUIT', [221]);
    return true;
  } catch (Throwable $e) { $chyba = $e->getMessage(); return false; } finally { @fclose($sock); }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') odpoved(405, ['chyba' => 'Jen POST.']);
$telo = (string)file_get_contents('php://input', false, null, 0, 64000);
$cas = (int)($_SERVER['HTTP_X_FAQRAI_CAS'] ?? 0); $podpis = base64_decode((string)($_SERVER['HTTP_X_FAQRAI_PODPIS'] ?? ''), true);
if (!$cas || abs(time() - $cas) > 300 || !$podpis || strlen($podpis) !== 64) odpoved(401, ['chyba' => 'Chybí podpis nebo vypršel.']);
if (!function_exists('sodium_crypto_sign_verify_detached')) odpoved(500, ['chyba' => 'Na serveru chybí PHP sodium.']);
if (!sodium_crypto_sign_verify_detached($podpis, "FQ-POSTA1\n$cas\n" . hash('sha256', $telo), base64_decode($klicSluzby))) odpoved(401, ['chyba' => 'Neplatný podpis.']);
$dir = sys_get_temp_dir() . '/faqrai-sluzba-posta'; @mkdir($dir, 0700, true);
$den = $dir . '/' . date('Y-m-d') . '.json'; $st = is_file($den) ? (json_decode((string)file_get_contents($den), true) ?: []) : [];
$otisk = hash('sha256', $podpis);
if (in_array($otisk, $st['podpisy'] ?? [], true)) odpoved(409, ['chyba' => 'Požadavek už byl odeslán.']);
if (($st['n'] ?? 0) >= DENNI_LIMIT) odpoved(429, ['chyba' => 'Denní limit e-mailů vyčerpán.']);
$o = json_decode($telo, true); if (!is_array($o)) odpoved(400, ['chyba' => 'Neplatný požadavek.']);
$komu = trim((string)($o['komu'] ?? '')); $predmet = trim(str_replace(["\r", "\n"], ' ', (string)($o['predmet'] ?? ''))); $text = (string)($o['text'] ?? ''); $odp = trim((string)($o['odpovedNa'] ?? ''));
if (!filter_var($komu, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n<>,;]/', $komu)) odpoved(400, ['chyba' => 'Neplatný příjemce.']);
if ($odp !== '' && (!filter_var($odp, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n<>,;]/', $odp))) $odp = '';
if ($predmet === '' || mb_strlen($predmet) > 200 || $text === '' || mb_strlen($text) > 20000) odpoved(400, ['chyba' => 'Chybí předmět nebo text.']);
$st['n'] = ($st['n'] ?? 0) + 1; $st['podpisy'] = array_slice(array_merge($st['podpisy'] ?? [], [$otisk]), -1000); file_put_contents($den, json_encode($st), LOCK_EX);
if (!smtpOdesli($komu, $predmet, $text, $odp, $chyba)) odpoved(502, ['chyba' => 'Odeslání selhalo: ' . $chyba]);
odpoved(200, ['ok' => true]);
