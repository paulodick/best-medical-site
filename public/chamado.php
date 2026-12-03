<?php
/**
 * Best Medical: recebe o formulario de chamado (POST JSON) e envia por e-mail.
 * Envio: SMTP autenticado da Locaweb (ver enviar_smtp). Resposta 2xx = sucesso (o site mostra "Recebemos seu chamado").
 * Qualquer erro devolve 4xx/5xx e o site abre o WhatsApp com os dados.
 * Cada chamado tambem e gravado em ../tmp/chamados/ (fora do public_html) como copia de seguranca.
 */

const DESTINO   = 'site@bestmedical.com.br'; // grupo: chamados@ + contato-site@ + paulo@
const LIMITE_TENTATIVAS = 6;    // por IP
const JANELA_SEGUNDOS   = 600;  // 10 minutos

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function resp($code, $ok, $extra = array()) {
    http_response_code($code);
    echo json_encode(array_merge(array('ok' => $ok), $extra));
    exit;
}

function limpa($v, $max = 600) {
    if (!is_string($v)) { return ''; }
    $v = str_replace(array("\r", "\0"), '', $v);
    $v = trim($v);
    if (function_exists('mb_substr')) { return mb_substr($v, 0, $max, 'UTF-8'); }
    return substr($v, 0, $max);
}

function linha($v, $max = 160) {
    return trim(preg_replace('/\s+/', ' ', limpa($v, $max)));
}

/**
 * Envio por SMTP autenticado (a Locaweb desativa mail() e bloqueia a porta 25).
 * Credenciais ficam FORA do public_html, em /home/<conta>/smtp-site.php:
 *   <?php return array('usuario' => 'contato-site@bestmedical.com.br', 'senha' => '...');
 */
function smtp_ler($fp) {
    $o = ''; $n = 0;
    while ($n++ < 30 && ($l = fgets($fp, 600)) !== false) {
        $o .= $l;
        if (isset($l[3]) && $l[3] === ' ') { break; }
    }
    return $o;
}

function smtp_cmd($fp, $cmd, $esperado) {
    if ($cmd !== null) { fwrite($fp, $cmd . "\r\n"); }
    $r = smtp_ler($fp);
    return (strpos($r, (string)$esperado) === 0);
}

function enviar_smtp($para, $assuntoEnc, $corpo, $replyTo) {
    $cfgArq = dirname(dirname(__FILE__)) . '/smtp-site.php';
    if (!is_file($cfgArq)) { return false; }
    $cfg = include $cfgArq;
    if (!is_array($cfg) || empty($cfg['usuario']) || empty($cfg['senha'])) { return false; }
    $host  = isset($cfg['host']) ? $cfg['host'] : 'smtp.bestmedical.com.br';
    $porta = isset($cfg['porta']) ? (int)$cfg['porta'] : 587;
    $user  = $cfg['usuario'];

    // Conexao so com o SMTP da propria Locaweb; o certificado vem do proxy deles (nome diferente do dominio),
    // por isso a verificacao de nome fica desligada aqui.
    $ctx = stream_context_create(array('ssl' => array('verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true)));
    $fp = @stream_socket_client('tcp://' . $host . ':' . $porta, $en, $es, 4, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) { return false; }
    stream_set_timeout($fp, 4);
    $ok = false;
    do {
        if (strpos(smtp_ler($fp), '220') !== 0) { break; }
        if (!smtp_cmd($fp, 'EHLO bestmedical.com.br', 250)) { break; }
        if (!smtp_cmd($fp, 'STARTTLS', 220)) { break; }
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { break; }
        if (!smtp_cmd($fp, 'EHLO bestmedical.com.br', 250)) { break; }
        if (!smtp_cmd($fp, 'AUTH LOGIN', 334)) { break; }
        if (!smtp_cmd($fp, base64_encode($user), 334)) { break; }
        if (!smtp_cmd($fp, base64_encode($cfg['senha']), 235)) { break; }
        if (!smtp_cmd($fp, 'MAIL FROM:<' . $user . '>', 250)) { break; }
        if (!smtp_cmd($fp, 'RCPT TO:<' . $para . '>', 250)) { break; }
        if (!smtp_cmd($fp, 'DATA', 354)) { break; }
        $h  = 'Date: ' . date('r') . "\r\n";
        $h .= 'From: Site Best Medical <' . $user . ">\r\n";
        $h .= 'To: <' . $para . ">\r\n";
        if ($replyTo !== '') { $h .= 'Reply-To: <' . $replyTo . ">\r\n"; }
        $h .= 'Subject: ' . $assuntoEnc . "\r\n";
        $h .= 'Message-ID: <' . md5(uniqid('', true)) . '@bestmedical.com.br>' . "\r\n";
        $h .= "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n";
        $msg = $h . "\r\n" . chunk_split(base64_encode($corpo), 76, "\r\n");
        fwrite($fp, $msg . "\r\n.\r\n");
        $ok = (strpos(smtp_ler($fp), '250') === 0);
        @fwrite($fp, "QUIT\r\n");
    } while (false);
    @fclose($fp);
    return $ok;
}

if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    resp(405, false, array('erro' => 'metodo'));
}

// So aceita envio vindo do proprio site
$host = isset($_SERVER['HTTP_HOST']) ? preg_replace('/^www\./', '', strtolower($_SERVER['HTTP_HOST'])) : '';
if (!empty($_SERVER['HTTP_ORIGIN'])) {
    $oh = parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST);
    $oh = $oh ? preg_replace('/^www\./', '', strtolower($oh)) : '';
    if ($oh !== $host) { resp(403, false, array('erro' => 'origem')); }
}

$raw = file_get_contents('php://input', false, null, 0, 40000);
if ($raw === false || $raw === '' || strlen($raw) >= 40000) { resp(400, false, array('erro' => 'corpo')); }
$d = json_decode($raw, true);
if (!is_array($d)) { resp(400, false, array('erro' => 'json')); }

// Honeypot
if (!empty($d['website'])) { resp(200, true); }

// Validacao
$nome  = linha(isset($d['nome']) ? $d['nome'] : '', 120);
$tel   = linha(isset($d['telefone']) ? $d['telefone'] : '', 30);
$mod   = linha(isset($d['modalidade']) ? $d['modalidade'] : '', 60);
$email = linha(isset($d['email']) ? $d['email'] : '', 160);
if (strlen($nome) < 2) { resp(422, false, array('erro' => 'nome')); }
if (!preg_match('/^\d{10,11}$/', preg_replace('/\D/', '', $tel))) { resp(422, false, array('erro' => 'telefone')); }
if ($mod === '') { resp(422, false, array('erro' => 'modalidade')); }
if (empty($d['consentimento'])) { resp(422, false, array('erro' => 'consentimento')); }
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $email = ''; }

// Diretorio de apoio fora do public_html
$base = dirname(dirname(__FILE__)) . '/tmp';
if (!is_dir($base) || !is_writable($base)) { $base = sys_get_temp_dir(); }
$dirLog = $base . '/chamados';
if (!is_dir($dirLog)) { @mkdir($dirLog, 0700, true); }

// Limite por IP
$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0';
$arqRate = $dirLog . '/rate-' . md5($ip) . '.json';
$agora = time();
$marcas = array();
if (is_file($arqRate)) {
    $j = json_decode(@file_get_contents($arqRate), true);
    if (is_array($j)) { $marcas = $j; }
}
$marcas = array_values(array_filter($marcas, function ($t) use ($agora) { return ($agora - (int)$t) < JANELA_SEGUNDOS; }));
if (count($marcas) >= LIMITE_TENTATIVAS) { resp(429, false, array('erro' => 'limite')); }
$marcas[] = $agora;
@file_put_contents($arqRate, json_encode($marcas), LOCK_EX);

$ref  = linha(isset($d['ref']) ? $d['ref'] : '', 30);
if (!preg_match('/^BM-\d{6}-[A-Z0-9]{4}$/', $ref)) { $ref = 'BM-' . date('ymd') . '-' . strtoupper(substr(md5(uniqid('', true)), 0, 4)); }

$modo  = (isset($d['modo']) && $d['modo'] === 'emergencia') ? 'EMERGENCIA' : 'Comercial';
$tipo  = linha(isset($d['tipo']) ? $d['tipo'] : '', 60);
$inst  = linha(isset($d['instituicao']) ? $d['instituicao'] : '', 120);
$cid   = linha(isset($d['cidade']) ? $d['cidade'] : '', 80);
$equip = linha(isset($d['equipamento']) ? $d['equipamento'] : '', 160);
$sint  = limpa(isset($d['sintoma']) ? $d['sintoma'] : '', 600);
$pag   = linha(isset($d['pagina']) ? $d['pagina'] : '', 200);
$url   = linha(isset($d['url']) ? $d['url'] : '', 400);
$ferr  = linha(isset($d['ferramenta']) ? $d['ferramenta'] : '', 40);
$quando = linha(isset($d['enviadoEm']) ? $d['enviadoEm'] : '', 40);

$attr = array();
if (isset($d['atribuicao']) && is_array($d['atribuicao'])) {
    foreach ($d['atribuicao'] as $k => $v) {
        if (is_string($v) && $v !== '' && preg_match('/^[a-z_]{2,30}$/i', (string)$k)) { $attr[$k] = linha($v, 200); }
    }
}
$dadosFerr = '';
if (isset($d['dadosFerramenta']) && $d['dadosFerramenta'] !== null) {
    $dadosFerr = limpa(json_encode($d['dadosFerramenta'], JSON_UNESCAPED_UNICODE), 1500);
}

$corpo  = "Novo chamado pelo site (" . $modo . ")\n";
$corpo .= "Codigo: $ref\n\n";
$corpo .= "Nome: $nome\nTelefone: $tel\n";
if ($email !== '') { $corpo .= "E-mail: $email\n"; }
$corpo .= "Modalidade: $mod\n";
if ($tipo !== '')  { $corpo .= "Solicitacao: $tipo\n"; }
if ($inst !== '')  { $corpo .= "Instituicao: $inst\n"; }
if ($cid !== '')   { $corpo .= "Cidade/UF: $cid\n"; }
if ($equip !== '') { $corpo .= "Equipamento: $equip\n"; }
if ($sint !== '')  { $corpo .= "\nDetalhes:\n$sint\n"; }
$corpo .= "\n--- Origem ---\n";
if ($pag !== '')   { $corpo .= "Pagina: $pag\n"; }
if ($url !== '')   { $corpo .= "URL: $url\n"; }
if ($ferr !== '')  { $corpo .= "Ferramenta: $ferr\n"; }
foreach ($attr as $k => $v) { $corpo .= "$k: $v\n"; }
if ($dadosFerr !== '' && $dadosFerr !== 'null') { $corpo .= "Dados da ferramenta: $dadosFerr\n"; }
if ($quando !== '') { $corpo .= "Enviado em: $quando\n"; }
$corpo .= "IP: $ip\n";

// Copia de seguranca (antes do e-mail, para nao perder o chamado)
$registro = json_encode(array(
    'ref' => $ref, 'recebidoEm' => date('c'), 'ip' => $ip, 'texto' => $corpo,
), JSON_UNESCAPED_UNICODE);
@file_put_contents($dirLog . '/chamados-' . date('Y-m') . '.jsonl', $registro . "\n", FILE_APPEND | LOCK_EX);

$assunto = ($modo === 'EMERGENCIA' ? '[EMERGENCIA] ' : '') . 'Chamado ' . $ref . ' - ' . $nome . ' (' . $mod . ')';
$assuntoEnc = '=?UTF-8?B?' . base64_encode($assunto) . '?=';

$enviado = enviar_smtp(DESTINO, $assuntoEnc, $corpo, $email);
if (!$enviado) { resp(502, false, array('erro' => 'email', 'ref' => $ref)); }

resp(200, true, array('ref' => $ref));
