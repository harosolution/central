<?php
/**
 * AGENTE DE LA HIJA · actualizar (fase 2, 3-nov-2026: el CRM · fase 7, 5-nov-2026: también Chat, Robot y el propio agente).
 *
 *   php actualizar.php <hija>                          → el CRM a la última versión publicada
 *   php actualizar.php <hija> --pieza chat|robot       → el Chat o el Robot (y la puerta de su conector de Claude, si tiene)
 *   php actualizar.php <hija> --pieza agente           → este mismo agente (latido.php, actualizar.php, poner-conector.sh)
 *   php actualizar.php <hija> --pieza shalom           → solo reinicia la API de SHALOM del CRM (si tiene) y prueba que responda
 *   … [--seco] (solo baja y comprueba la firma, no toca nada) · [--version X.Y.Z]
 *
 * Siempre: pedir a la central la última versión → bajar el paquete → comprobar sha256 + firma ed25519 (llave pública escrita
 * aquí: un paquete que no firmó la madre NO se instala) → respaldo → copiar encima → prueba de salud → si algo falla después
 * de copiar, vuelve solo a lo anterior.
 *   CRM: nunca .env, writable/, ni datos de la hija (fotos, landings, tienda.json…); migraciones aditivas. Si el paquete
 *        cambia el código de su API de SHALOM (shalom-integracion/), la reinicia (1.3.4); si no vuelve, revierte todo.
 *   Chat: nunca panel.env, usuarios.json, cuentas.json, respuestas.json, datos/, la sesión de WhatsApp ni mensajes.db.
 *   Robot: nunca .env ni datos/. Si el robot tiene su propio actualizador (rodobot-actualizar@…), se le pide a él.
 *   node_modules solo se cambia si cambió el package-lock.json.
 * Chat y Robot se reinician con systemctl: el agente corre como root (instalador de una línea) o con `sudo -n`.
 * Prueba del «vuelve solo»: HARO_ACTUALIZAR_FALLAR_EN=salud php actualizar.php <hija> --pieza chat
 */
const AGENTE_VER = '1.4.2';
const LLAVE_PUBLICA = 'b8f6c1675fe4fbe201e4d9b8dab96e97403409184336884484356e4853ea710a';
// Archivos que trae el paquete del CRM pero son de la hija (si ya existen, no se pisan).
const CONSERVAR = [
    'chatbot/config.json', 'chatbot/config.backup.json', 'chatbot/config.backup_promo.json', 'chatbot/lid_map.json',
    'chatbot/no_archivar.json', 'chatbot/anuncio_cliente.json', 'chatbot/anuncios_map.json', 'chatbot/ia.json',
    'chatbot/ia2.json', 'chatbot/ia2_atendidos.json', 'public/robots.txt', 'public/favicon.ico',
];
// Chat y Robot: lo de la hija, que el paquete NUNCA pisa (rutas de primer nivel dentro de su carpeta).
const PROPIO = [
    'chat'  => ['.env', 'panel.env', 'usuarios.json', 'cuentas.json', 'respuestas.json', 'datos', 'sesion', 'mensajes.db',
                'mensajes.db-wal', 'mensajes.db-shm', 'hijas.conf', '.git', '.versiones'],
    'robot' => ['.env', 'datos', 'hijas.conf', 'instalar', '.git', '.versiones'],
];
// Lo que el agente se reemplaza a sí mismo (nada más: sus hijas/*.json, respaldos y paquetes se quedan).
const ARCHIVOS_AGENTE = ['latido.php', 'actualizar.php', 'poner-conector.sh'];

$args = array_slice($argv, 1);
$hija = $args[0] ?? '';
$seco = in_array('--seco', $args, true);
$opt = static function (string $k) use ($args): string { $i = array_search($k, $args, true); return $i !== false ? (string) ($args[$i + 1] ?? '') : ''; };
$verPedida = $opt('--version');
$pieza = $opt('--pieza') ?: 'crm';
$base = __DIR__;
$FALLAR = (string) getenv('HARO_ACTUALIZAR_FALLAR_EN');

function say(string $m): void { echo '[' . date('H:i:s') . "] $m\n"; }
function fin(string $m, int $c = 1): void { say(($c ? 'ERROR: ' : '') . $m); exit($c); }
function sh(string $cmd, ?int &$rc = null): string { exec($cmd . ' 2>&1', $o, $rc); return implode("\n", $o); }
function esRoot(): bool { return function_exists('posix_geteuid') && posix_geteuid() === 0; }
function verPkg(string $dir): string { $j = json_decode((string) @file_get_contents("$dir/package.json"), true); return is_array($j) ? trim((string) ($j['version'] ?? '')) : ''; }
function envDe(string $f, string $k): string { return preg_match('/^\s*' . preg_quote($k, '/') . '\s*=\s*(.*)$/m', (string) @file_get_contents($f), $m) ? trim(trim($m[1]), "\"'") : ''; }
function http200(string $url, int $intentos, string $debeTener = ''): bool
{
    for ($n = 0; $n < $intentos; $n++) {
        $r = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]));
        $cod = 0;
        foreach ($http_response_header ?? [] as $h) { if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) { $cod = (int) $m[1]; } }
        if ($cod === 200 && $r !== false && ($debeTener === '' || strpos($r, $debeTener) !== false)) { return true; }
        sleep(1);
    }
    return false;
}

if (! preg_match('/^[a-z0-9_-]+$/', $hija) || ! is_file("$base/hijas/$hija.json")) {
    fin("Uso: php actualizar.php <hija> [--pieza crm|chat|robot|agente|shalom] [--seco] [--version X.Y.Z]  (hijas: " . implode(', ', array_map(fn ($f) => basename($f, '.json'), glob("$base/hijas/*.json") ?: [])) . ')');
}
if (! in_array($pieza, ['crm', 'chat', 'robot', 'agente', 'shalom'], true)) {
    fin("--pieza: crm, chat, robot, agente o shalom.");
}
if (! function_exists('sodium_crypto_sign_verify_detached')) {
    fin('Este PHP no tiene sodium: no puedo comprobar la firma, no instalo nada.');
}
$c = json_decode((string) file_get_contents("$base/hijas/$hija.json"), true);
$central = rtrim((string) $c['central'], '/');
$auth = "Authorization: Bearer {$c['llave']}\r\n";

// Un solo actualizador a la vez por hija (sea la pieza que sea)
$lock = fopen("$base/actualizar-$hija.lock", 'c');
if (! flock($lock, LOCK_EX | LOCK_NB)) {
    fin('Ya hay una actualización corriendo para esta hija.');
}
// Agente de usuario (~/haro-agente) al que se le corre el CRM con sudo (hija con «dueno»): lo que root crea aquí vuelve al
// dueño de la carpeta del agente; si no, después el agente (sin sudo) no podría usar paquetes/, respaldos/ ni tmp/.
if (esRoot() && @fileowner($base) !== 0) {
    register_shutdown_function(static function () use ($base): void {
        foreach (['paquetes', 'respaldos', 'tmp'] as $d) {
            if (is_dir("$base/$d")) {
                sh('chown -R --reference=' . escapeshellarg($base) . ' ' . escapeshellarg("$base/$d"));
            }
        }
        foreach (glob("$base/actualizar-*.lock") ?: [] as $f) {
            @chown($f, (int) fileowner($base));
            @chgrp($f, (int) filegroup($base));
        }
    });
}

/** La última versión publicada de una pieza, según la central. */
function ultimaDe(string $pieza): string
{
    global $central, $auth;
    $e = json_decode((string) @file_get_contents("$central/api/estado", false, stream_context_create(['http' => ['header' => $auth, 'timeout' => 20, 'ignore_errors' => true]])), true);
    return (string) ($e['piezas'][$pieza]['ultima'] ?? '');
}

/** Baja el paquete firmado de la central y lo comprueba (sha256 + firma de la madre). Devuelve la ruta. */
function bajar(string $pieza, string $ver): string
{
    global $central, $auth, $base;
    @mkdir("$base/paquetes", 0700, true);
    $paq = "$base/paquetes/$pieza-$ver.tgz";
    $in = @fopen("$central/api/paquete?pieza=$pieza&ver=$ver", 'r', false, stream_context_create(['http' => ['header' => $auth, 'timeout' => 600, 'ignore_errors' => true]]));
    if (! $in) {
        fin('No pude conectar con la central.');
    }
    $cab = [];
    foreach (stream_get_meta_data($in)['wrapper_data'] ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) { $cab['codigo'] = (int) $m[1]; }
        if (preg_match('/^x-sha256:\s*([0-9a-f]{64})/i', $h, $m)) { $cab['sha'] = strtolower($m[1]); }
        if (preg_match('/^x-firma:\s*([0-9a-f]{128})/i', $h, $m)) { $cab['firma'] = strtolower($m[1]); }
    }
    if (($cab['codigo'] ?? 0) !== 200) {
        fin('La central no entregó el paquete (HTTP ' . ($cab['codigo'] ?? '?') . '): ' . substr((string) stream_get_contents($in), 0, 200));
    }
    $out = fopen("$paq.parcial", 'w');
    stream_copy_to_stream($in, $out);
    fclose($out);
    fclose($in);
    rename("$paq.parcial", $paq);
    $sha = hash_file('sha256', $paq);
    if (empty($cab['sha']) || ! hash_equals($cab['sha'], $sha)) {
        @unlink($paq);
        fin('El paquete llegó dañado (sha256 no coincide).');
    }
    if (empty($cab['firma']) || ! sodium_crypto_sign_verify_detached(sodium_hex2bin($cab['firma']), $sha, sodium_hex2bin(LLAVE_PUBLICA))) {
        @unlink($paq);
        fin('FIRMA INVÁLIDA: este paquete no lo firmó la madre. No se instala.');
    }
    say(sprintf('Paquete OK: %.1f MB, sha256 y firma de la madre comprobados.', filesize($paq) / 1048576));
    return $paq;
}

/**
 * 1.4.1 (4-dic-2026, VITAWEB): cada actualización del CRM dejaba una copia del código de ~0,5 GB y nunca se borraba ninguna.
 * En un mes fueron 74 copias (34 GB): el disco se llenó, la actualización falló a mitad y el CRM quedó con 403.
 * Quedan las 3 copias de código más nuevas de la hija, las 3 de cada otra pieza y los 15 respaldos de base más nuevos.
 */
function podarRespaldos(string $hija): void
{
    global $base;
    $h = preg_quote($hija, '#');
    $grupos = [
        ['#^' . $h . '-\d{8}_\d{6}-codigo\.tgz$#', 3],
        ['#^' . $h . '-\d{8}_\d{6}-base\.sql\.gz$#', 15],
        ['#^' . $h . '-chat-\d{8}_\d{6}\.tgz$#', 3],
        ['#^' . $h . '-robot-\d{8}_\d{6}\.tgz$#', 3],
        ['#^' . $h . '-conector-\d{8}_\d{6}\.tgz$#', 3],
    ];
    $todos = glob("$base/respaldos/$hija-*") ?: [];
    $libres = 0;
    foreach ($grupos as [$re, $quedan]) {
        $suyos = array_values(array_filter($todos, static fn ($f) => is_file($f) && preg_match($re, basename($f))));
        usort($suyos, static fn ($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($suyos, $quedan) as $v) {
            $t = (int) @filesize($v);
            if (@unlink($v)) { $libres += $t; }
        }
    }
    if ($libres > 50 * 1048576) {
        say(sprintf('Respaldos viejos borrados: %.1f GB liberados (quedan los más nuevos).', $libres / 1073741824));
    }
}

/** No se empieza una actualización sin sitio para el respaldo y la copia: llenar el disco a mitad deja la tienda caída. */
function exigirEspacio(string $carpeta, float $gb): void
{
    $libre = @disk_free_space($carpeta);
    if ($libre !== false && $libre < $gb * 1073741824) {
        fin(sprintf('No hay espacio en disco: quedan %.1f GB libres en %s y hacen falta %.1f GB. No se tocó nada.', $libre / 1073741824, $carpeta, $gb));
    }
}

/** Quedan los 2 paquetes más nuevos de cada pieza. */
function podar(string $pieza): void
{
    global $base;
    $viejos = glob("$base/paquetes/$pieza-*.tgz") ?: [];
    usort($viejos, fn ($a, $b) => filemtime($b) <=> filemtime($a));
    foreach (array_slice($viejos, 2) as $v) { @unlink($v); }
}

/**
 * La unidad de systemd que corre el programa PRINCIPAL de una carpeta (servidor.js del Chat, server.js del Robot): no
 * cuentan otras que usan la misma carpeta (p. ej. causa-fichas-*, una tarea programada que casi siempre está detenida)
 * ni unidades viejas. Si hay varias, la que está andando. [unidad, ¿andando?] · ['', false] si no hay ninguna.
 */
function unidadDe(string $dir, string $main): array
{
    $hallo = [];
    foreach (glob('/etc/systemd/system/*.service') ?: [] as $f) {
        if (strpos(basename($f), '@') !== false) {
            continue;
        }
        $t = (string) @file_get_contents($f);
        // ExecStart=<node> [opciones] /var/www/x/server.js  ·  o «server.js» relativo con WorkingDirectory=/var/www/x
        if (preg_match('#^ExecStart=.*\s' . preg_quote("$dir/$main", '#') . '(\s|$)#m', $t)
            || (preg_match('#^ExecStart=.*\s' . preg_quote($main, '#') . '(\s|$)#m', $t) && preg_match('#^WorkingDirectory=' . preg_quote($dir, '#') . '/?\s*$#m', $t))) {
            $u = basename($f);
            $o = [];
            exec('systemctl is-active ' . escapeshellarg($u) . ' 2>/dev/null', $o);
            if (trim((string) ($o[0] ?? '')) === 'active') {
                return [$u, true];
            }
            $hallo[] = $u;
        }
    }
    return [$hallo[0] ?? '', false];
}

/** El node que usa ese servicio (el instalador puede haber puesto uno propio en /opt/haro-node). */
function nodeDe(string $svc): string
{
    $t = (string) @file_get_contents("/etc/systemd/system/$svc");
    return preg_match('#^ExecStart=(\S*node)\s#m', $t, $m) && is_file($m[1]) ? $m[1] : 'node';
}

// ── API de SHALOM del CRM (fase 7d, agente 1.3.4) ───────────────────────────────────────────────────────────────────────
// El código viaja con el CRM (shalom-integracion/) pero corre en su propio servicio (haro-<hija>-shalom, o shalom-api-* en la
// madre): sin reinicio seguiría con el código viejo hasta el próximo arranque del servidor, que lo estrenaría sin probarlo.

/** Huella del código de la API (app/*.py) y de sus librerías (requirements.txt). */
function huellaShalom(string $crm): array
{
    $fs = glob("$crm/shalom-integracion/app/*.py") ?: [];
    sort($fs);
    $h = '';
    foreach ($fs as $f) {
        $h .= basename($f) . ':' . sha1_file($f) . ';';
    }
    $req = "$crm/shalom-integracion/requirements.txt";
    return ['codigo' => $h === '' ? '' : sha1($h), 'req' => is_file($req) ? (string) sha1_file($req) : ''];
}

/** El servicio que corre la API de SHALOM de ese CRM: [unidad, andando] ('' si no tiene). */
function servicioShalom(string $crm): array
{
    return is_dir("$crm/shalom-integracion") ? unidadDe("$crm/shalom-integracion", 'app.main:app') : ['', false];
}

/**
 * Reinicia la API de SHALOM y prueba su /health. Con $libs, antes le pone las librerías de requirements.txt en SU Python.
 * Devuelve [estado, texto]:  ok · pendiente (no se reinició: sigue con lo de antes, no se rompió nada) · fallo (se
 * reinició y no responde: quien llama decide si vuelve atrás). $fallar = prueba del «vuelve solo».
 */
function reiniciarShalom(string $svc, string $dir, bool $libs, bool $fallar): array
{
    $t = (string) @file_get_contents("/etc/systemd/system/$svc");
    $py = preg_match('#^ExecStart=(\S*python[0-9.]*)\s#m', $t, $m) ? $m[1] : '';
    $puerto = preg_match('#--port[ =](\d+)#', $t, $m) ? (int) $m[1] : 0;
    $sudo = esRoot() ? '' : 'sudo -n ';
    if ($sudo !== '') {
        sh('sudo -n -l systemctl restart ' . escapeshellarg($svc), $rcs);
        if ($rcs !== 0) {
            $usr = function_exists('posix_getpwuid') ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'administrator') : 'administrator';
            return ['pendiente', "sin permiso para reiniciarla ($svc): sigue con el código anterior. Una sola vez, con root: "
                . "echo '$usr ALL=(root) NOPASSWD: /usr/bin/systemctl restart $svc' | sudo tee /etc/sudoers.d/haro-agente-" . basename($svc, '.service')];
        }
    }
    if ($libs) {
        $venv = $py !== '' ? dirname($py, 2) : '';
        if ($py === '' || ! is_file($py) || (! esRoot() && ! is_writable("$venv/lib"))) {
            return ['pendiente', "cambiaron sus librerías y no puedo instalarlas aquí: sigue con el código anterior. Con root: "
                . "$py -m pip install -r $dir/requirements.txt && systemctl restart $svc"];
        }
        $o = sh(escapeshellarg($py) . ' -m pip install -q --no-cache-dir --disable-pip-version-check -r ' . escapeshellarg("$dir/requirements.txt"), $rcp);
        if ($rcp !== 0) {
            return ['pendiente', 'no se pudieron instalar sus librerías nuevas (' . mb_substr(trim($o), -160) . '): sigue con el código anterior'];
        }
    }
    sh($sudo . 'systemctl restart ' . escapeshellarg($svc), $rcr);
    if ($rcr !== 0) {
        return ['fallo', "no se pudo reiniciar $svc"];
    }
    if ($puerto <= 0) {
        return ['ok', "reiniciada ($svc; su servicio no dice el puerto, no la pude probar)"];
    }
    if ($fallar || ! http200("http://127.0.0.1:$puerto/health", 40, '"ok"')) {
        return ['fallo', "$svc no responde en 127.0.0.1:$puerto/health" . ($fallar ? ' (falla de prueba)' : '')];
    }
    return ['ok', "reiniciada y respondiendo ($svc)"];
}

// ================================================================== API DE SHALOM: solo reiniciarla y probarla
if ($pieza === 'shalom') {
    $crm = rtrim((string) ($c['crm'] ?? ''), '/');
    [$svc, $andando] = $crm !== '' ? servicioShalom($crm) : ['', false];
    if ($svc === '') {
        fin('Esta hija no tiene API de SHALOM. Para ponerla, con root:  bash poner-shalom.sh ' . $hija);
    }
    if (! $andando) {
        fin("Su API de SHALOM ($svc) está apagada: desde aquí no la prendo.");
    }
    if ($seco) {
        fin("ENSAYO: su API de SHALOM es $svc y está andando. No se tocó nada.", 0);
    }
    [$est, $msg] = reiniciarShalom($svc, "$crm/shalom-integracion", false, $FALLAR === 'shalom');
    $est === 'ok' ? fin("LISTO: API de SHALOM $msg.", 0) : fin("API de SHALOM: $msg.");
}

// ================================================================== EL AGENTE (se reemplaza a sí mismo)
if ($pieza === 'agente') {
    $tiene = preg_match("/const AGENTE_VER = '([\\d.]+)'/", (string) @file_get_contents("$base/latido.php"), $m) ? $m[1] : '';
    $ver = $verPedida ?: ultimaDe('agente');
    if (! preg_match('/^\d+\.\d+\.\d+$/', $ver)) {
        fin('La central no dijo qué versión del agente instalar.');
    }
    say("Agente instalado $tiene · a instalar $ver");
    if (! $verPedida && $tiene !== '' && version_compare($tiene, $ver, '>=')) {
        fin('Ya está al día.', 0);
    }
    $paq = bajar('agente', $ver);
    $stage = "$base/tmp/agente-$ver";
    sh('rm -rf ' . escapeshellarg($stage));
    @mkdir($stage, 0700, true);
    sh('tar xzf ' . escapeshellarg($paq) . ' -C ' . escapeshellarg($stage), $rc);
    foreach (['latido.php', 'actualizar.php'] as $f) {
        if ($rc !== 0 || ! is_file("$stage/$f")) {
            fin("Al paquete del agente le falta $f.");
        }
        sh(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg("$stage/$f"), $rcl);
        if ($rcl !== 0) {
            fin("$f del paquete no compila: no se toca nada.");
        }
    }
    if (! preg_match("/const AGENTE_VER = '" . preg_quote($ver, '/') . "'/", (string) file_get_contents("$stage/latido.php"))) {
        fin("El latido.php del paquete no es la versión $ver.");
    }
    if ($seco) {
        sh('rm -rf ' . escapeshellarg($stage));
        fin("ENSAYO: agente $ver comprobado. No se tocó nada.", 0);
    }
    $resp = "$base/respaldos/agente-" . date('Ymd_His');
    @mkdir($resp, 0700, true);
    foreach (ARCHIVOS_AGENTE as $f) {
        if (is_file("$base/$f")) { copy("$base/$f", "$resp/$f"); }
    }
    // Cada archivo se escribe aparte y se cambia de golpe (rename): nunca queda uno a medias.
    foreach (ARCHIVOS_AGENTE as $f) {
        if (! is_file("$stage/$f")) { continue; }
        $modo = is_file("$base/$f") ? (fileperms("$base/$f") & 0777) : 0700;
        copy("$stage/$f", "$base/.$f.nuevo");
        chmod("$base/.$f.nuevo", $modo);
        rename("$base/.$f.nuevo", "$base/$f");
    }
    sh('rm -rf ' . escapeshellarg($stage));
    podar('agente');
    say("LISTO: Agente $tiene → $ver (respaldo del anterior en " . basename($resp) . ').');
    exit(0);
}

// ================================================================== CHAT Y ROBOT
if ($pieza === 'chat' || $pieza === 'robot') {
    $Nombre = $pieza === 'chat' ? 'Chat' : 'Robot';
    $dir = rtrim((string) ($c[$pieza] ?? ''), '/');
    $main = $pieza === 'chat' ? 'servidor.js' : 'server.js';
    if ($dir === '' || ! is_file("$dir/$main") || ! is_file("$dir/package.json")) {
        fin("Esta hija no tiene $Nombre (o su carpeta no es válida: «{$dir}»).");
    }
    if (is_dir("$dir/.git")) {
        fin("$dir se maneja con git (es una madre o una copia de trabajo): no la toco desde aquí.");
    }
    $tiene = verPkg($dir);
    $ver = $verPedida ?: ultimaDe($pieza);
    if (! preg_match('/^\d+\.\d+\.\d+$/', $ver)) {
        fin('La central no dijo qué versión instalar.');
    }
    say("Hija $hija · $Nombre instalado $tiene · a instalar $ver");
    if (! $verPedida && $tiene !== '' && version_compare($tiene, $ver, '>=')) {
        fin('Ya está al día.', 0);
    }

    // Apagado a propósito (p. ej. una hija nueva que todavía no lo usa): no se toca, porque reiniciarlo lo prendería.
    $svc = trim((string) ($c[$pieza . '_servicio'] ?? '')) ?: unidadDe($dir, $main)[0];
    if ($svc !== '' && substr($svc, -8) !== '.service') {
        $svc .= '.service';   // el instalador lo guarda sin «.service» (haro-<hija>-chat)
    }
    if ($svc !== '' && trim(sh('systemctl is-active ' . escapeshellarg($svc))) !== 'active') {
        fin("El $Nombre está apagado ($svc): no lo actualizo, porque reiniciarlo lo prendería. Se hará cuando lo prendan.");
    }
    if ($svc === '' && ! (is_dir("$dir/datos/.rodobot") && trim(sh('systemctl is-active ' . escapeshellarg('rodobot-actualizar@' . basename($dir) . '.path'))) === 'active')) {
        fin("El $Nombre no tiene un servicio que lo corra (no está prendido): no lo actualizo. No se tocó nada.");
    }

    // Robot con su propio actualizador (RODOBOT 1.8+: rodobot-actualizar@<carpeta>.path): se le pide a él, que valida,
    // respalda, reinicia, vuelve atrás solo y actualiza también la puerta de su conector (RODOBOT_PUERTAS).
    $unidad = basename($dir);
    if ($pieza === 'robot' && trim(sh('systemctl is-active ' . escapeshellarg("rodobot-actualizar@$unidad.path"))) === 'active' && is_dir("$dir/datos/.rodobot")) {
        if ($seco) {
            fin("ENSAYO: este robot tiene su propio actualizador; se le pediría la $ver.", 0);
        }
        $ts = gmdate('Y-m-d\TH:i:s') . '.000Z';   // mismo formato que su «inicio» (con milisegundos) para comparar
        $ped = "$dir/datos/.rodobot/pedido.json";
        file_put_contents("$ped.tmp", json_encode(['accion' => 'aplicar', 'version' => $ver, 'forzar' => false, 'quien' => 'central (agente)', 'ts' => $ts]));
        rename("$ped.tmp", $ped);
        say("Se lo pedí a su actualizador (rodobot-actualizar@$unidad); espero a que termine…");
        $fin = time() + 600; $e = [];
        while (time() < $fin) {
            sleep(5);
            $e = json_decode((string) @file_get_contents("$dir/datos/.rodobot/estado.json"), true) ?: [];
            if (($e['inicio'] ?? '') < $ts || in_array($e['estado'] ?? '', ['validando', 'aplicando', 'reiniciando'], true)) {
                continue;
            }
            $pasos = is_array($e['pasos'] ?? null) ? $e['pasos'] : [];
            $ult = $pasos ? (array) end($pasos) : [];
            if (($e['estado'] ?? '') === 'ok' && ($e['version_nueva'] ?? '') === $ver) {
                fin("LISTO: Robot $tiene → $ver (con su actualizador; salud OK).", 0);
            }
            fin("Su actualizador terminó en «" . ($e['estado'] ?? '?') . "»: " . ($e['motivo'] ?? ($ult['texto'] ?? '')) . ' (el robot quedó en ' . verPkg($dir) . ').');
        }
        fin('Su actualizador no terminó en 10 minutos (va en «' . ($e['estado'] ?? '?') . '»). Mira datos/.rodobot/estado.json.');
    }

    // Instalar el paquete aquí mismo.
    $sudo = esRoot() ? '' : 'sudo -n ';
    if (! esRoot() && ! is_writable($dir)) {
        fin("No puedo escribir en $dir. No se tocó nada.");
    }
    if ($svc === '' || ! preg_match('/^[A-Za-z0-9@_.-]+\.service$/', $svc) || ! is_file("/etc/systemd/system/$svc")) {
        fin("No encuentro el servicio de systemd que corre $dir. No se tocó nada.");
    }
    // Sin root alcanza con el permiso JUSTO de reiniciar ese servicio (una línea en /etc/sudoers.d, de una vez); no hace
    // falta sudo completo: los archivos ya son del usuario del agente.
    if ($sudo !== '') {
        $usr = function_exists('posix_getpwuid') ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'administrator') : 'administrator';
        sh('sudo -n -l systemctl restart ' . escapeshellarg($svc), $rcs);
        if ($rcs !== 0) {
            fin("Sin permiso para reiniciar el $Nombre ($svc). Una sola vez, alguien con root en este servidor: "
                . "echo '$usr ALL=(root) NOPASSWD: /usr/bin/systemctl restart $svc' | sudo tee /etc/sudoers.d/haro-agente-" . basename($svc, '.service')
                . " && sudo chmod 440 /etc/sudoers.d/haro-agente-" . basename($svc, '.service') . '  · No se tocó nada.');
        }
    }
    if ($pieza === 'chat') {
        $puerto = envDe("$dir/panel.env", 'PORT');
        $salud = "http://127.0.0.1:$puerto/login";
    } else {
        $puerto = envDe("$dir/.env", 'PUERTO');
        $salud = "http://127.0.0.1:$puerto/tecnobot/api/equipo";
    }
    if (! ctype_digit($puerto)) {
        fin("No sé en qué puerto escucha el $Nombre. No se tocó nada.");
    }
    $node = nodeDe($svc);

    $paq = bajar($pieza, $ver);
    $stage = "$base/tmp/$pieza-$ver";
    sh('rm -rf ' . escapeshellarg($stage));
    @mkdir($stage, 0700, true);
    sh('tar xzf ' . escapeshellarg($paq) . ' -C ' . escapeshellarg($stage), $rc);
    if ($rc !== 0 || ! is_file("$stage/$main") || ! is_file("$stage/package.json")) {
        fin('El paquete no se pudo descomprimir bien.');
    }
    foreach (PROPIO[$pieza] as $p) {
        sh('rm -rf ' . escapeshellarg("$stage/$p"));
    }
    // node_modules: si el lock es el mismo, se queda el instalado (ya probado en este servidor).
    $nmNuevo = ! (is_file("$dir/package-lock.json") && is_file("$stage/package-lock.json") && hash_file('sha256', "$dir/package-lock.json") === hash_file('sha256', "$stage/package-lock.json") && is_dir("$dir/node_modules"));
    if (! $nmNuevo) {
        sh('rm -rf ' . escapeshellarg("$stage/node_modules"));
    } elseif (! is_dir("$stage/node_modules")) {
        fin('El paquete cambia las dependencias pero no las trae. No se tocó nada.');
    }
    if ($seco) {
        sh('rm -rf ' . escapeshellarg($stage));
        fin("ENSAYO: $Nombre $ver comprobado y aplicable (servicio $svc, salud $salud" . ($nmNuevo ? ', cambia node_modules' : '') . '). No se tocó nada.', 0);
    }

    // Respaldo del código (sin datos, sesión ni node_modules)
    @mkdir("$base/respaldos", 0700, true);
    $ts = date('Ymd_His');
    podarRespaldos($hija);
    exigirEspacio($base, 1.0);
    $resp = "$base/respaldos/$hija-$pieza-$ts.tgz";
    $ex = '';
    foreach (array_merge(PROPIO[$pieza], ['node_modules', 'vendor-causa/node_modules']) as $p) { $ex .= ' --exclude=' . escapeshellarg("./$p"); }
    // 1.3.5 (5-nov-2026, VITAWEB): las copias viejas (*.bak*, *.respaldo*) no hacen falta para volver atrás, y una de root que
    // el agente no puede leer hacía fallar el respaldo («No se pudo respaldar el código») y frenaba toda la actualización.
    $ex .= ' --exclude=' . escapeshellarg('*.bak*') . ' --exclude=' . escapeshellarg('*.respaldo*');
    sh('tar czf ' . escapeshellarg($resp) . ' -C ' . escapeshellarg($dir) . $ex . ' .', $rc);
    if ($rc > 1) {
        fin('No se pudo respaldar el código. No se tocó nada.');
    }
    say('Respaldo: ' . basename($resp));
    // Solo root crea archivos de otro dueño; sin root lo copiado ya es del usuario del agente (que puede escribir ahí).
    $duenoDe = static function (string $d): void {
        if (esRoot()) { sh('chown -R --reference=' . escapeshellarg($d) . ' ' . escapeshellarg($d)); }
    };
    $volver = function (string $motivo) use ($dir, $resp, $nmNuevo, $ts, $svc, $sudo, $salud, $duenoDe, $Nombre): void {
        say("Algo falló ($motivo): vuelvo al $Nombre anterior…");
        if ($nmNuevo && is_dir("$dir/node_modules.viejo-$ts")) {
            sh('rm -rf ' . escapeshellarg("$dir/node_modules") . ' && mv ' . escapeshellarg("$dir/node_modules.viejo-$ts") . ' ' . escapeshellarg("$dir/node_modules"));
        }
        sh('tar xzf ' . escapeshellarg($resp) . ' -C ' . escapeshellarg($dir), $rc);
        $duenoDe($dir);
        sh($sudo . 'systemctl restart ' . escapeshellarg($svc));
        $arriba = http200($salud, 40);
        fin($rc === 0 ? "Revertido: el $Nombre quedó como estaba" . ($arriba ? '' : ' (OJO: no responde, revisar ' . $svc . ')') . " ($motivo)." : "¡NO SE PUDO REVERTIR! Restaurar a mano desde $resp");
    };
    if ($nmNuevo && is_dir("$dir/node_modules") && ! rename("$dir/node_modules", "$dir/node_modules.viejo-$ts")) {
        fin('No pude apartar node_modules/. No se tocó nada.');
    }
    // cp -R (NO -a): lo que existe conserva dueño y permisos; lo nuevo se le da al dueño de la carpeta.
    sh('cp -R ' . escapeshellarg("$stage/.") . ' ' . escapeshellarg("$dir/"), $rc);
    if ($rc !== 0) {
        $volver('copia de archivos');
    }
    $duenoDe($dir);
    say('Archivos copiados.');
    $carga = $pieza === 'robot' ? "require('./lib/motor'); require('./lib/vivo')" : '';
    sh(escapeshellarg($node) . ' --check ' . escapeshellarg("$dir/$main"), $rc);
    if ($rc === 0 && $carga !== '') {
        sh('cd ' . escapeshellarg($dir) . ' && timeout 60 ' . escapeshellarg($node) . ' -e ' . escapeshellarg($carga), $rc);
    }
    if ($rc !== 0 || $FALLAR === 'carga') {
        $volver('el código nuevo no carga');
    }
    sh($sudo . 'systemctl restart ' . escapeshellarg($svc), $rc);
    if ($rc !== 0 || ! http200($salud, 40) || $FALLAR === 'salud') {
        $volver("salud: $salud no respondió después de reiniciar $svc");
    }
    sh('rm -rf ' . escapeshellarg("$dir/node_modules.viejo-$ts") . ' ' . escapeshellarg($stage));
    podar($pieza);
    $extra = '';

    // La puerta del conector de Claude de este robot (poner-conector.sh): misma versión del código.
    if ($pieza === 'robot') {
        $pd = rtrim((string) ($c['conector'] ?? "/var/www/$hija-conector/tecnobot"), '/');
        $ps = trim((string) ($c['conector_servicio'] ?? "haro-$hija-conector"));
        $ps .= substr($ps, -8) === '.service' ? '' : '.service';
        if (is_file("$pd/server.js") && is_file("/etc/systemd/system/$ps") && envDe("$pd/.env", 'CONECTOR_ACTIVO') === '1') {
            $pp = envDe("$pd/.env", 'PUERTO');
            $presp = "$base/respaldos/$hija-conector-$ts.tgz";
            sh('tar czf ' . escapeshellarg($presp) . ' -C ' . escapeshellarg($pd) . ' --exclude=./datos --exclude=./.env --exclude=./node_modules .');
            sh('tar -C ' . escapeshellarg($dir) . ' --exclude=./datos --exclude=./.env --exclude=./.versiones -cf - . | tar -C ' . escapeshellarg($pd) . ' -xf - --no-same-owner', $rc);
            $duenoDe(dirname($pd));
            sh($sudo . 'systemctl restart ' . escapeshellarg($ps));
            if ($rc === 0 && http200("http://127.0.0.1:$pp/.well-known/oauth-protected-resource/tecnobot/mcp", 30, '"resource"')) {
                $extra = ' · conector de Claude también en ' . $ver;
            } else {
                sh('tar xzf ' . escapeshellarg($presp) . ' -C ' . escapeshellarg($pd));
                $duenoDe(dirname($pd));
                sh($sudo . 'systemctl restart ' . escapeshellarg($ps));
                $extra = ' · OJO: el conector de Claude no arrancó con la nueva y quedó en la anterior';
            }
        }
    }
    say("LISTO: $Nombre $tiene → $ver (salud OK en $salud$extra).");
    exit(0);
}

// ================================================================== CRM (fase 2, sin cambios)
$crm = rtrim((string) ($c['crm'] ?? ''), '/');
if ($crm === '' || ! is_file("$crm/spark") || ! is_file("$crm/.env")) {
    fin("La carpeta del CRM no es válida: $crm");
}
// «dueno» (ej. "www-data:www-data"): para un CRM cuyos archivos NO son del usuario del agente. Se corre con sudo y,
// al terminar (o al revertir), todo vuelve a ese dueño. Sin «dueno» no se cambia ningún dueño.
$dueno = trim((string) ($c['dueno'] ?? ''));
if ($dueno !== '' && ! preg_match('/^[a-z_][a-z0-9_-]*:[a-z_][a-z0-9_-]*$/', $dueno)) {
    fin("«dueno» inválido: $dueno");
}
if ($dueno !== '' && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    fin("Esta hija es de $dueno: corre el actualizador con sudo.");
}
$devolverDueno = function () use ($dueno, $crm): void {
    if ($dueno !== '') {
        sh('chown -R ' . escapeshellarg($dueno) . ' ' . escapeshellarg($crm));
    }
};

// 1) ¿Qué versión?
$tiene = trim((string) (json_decode((string) @file_get_contents("$crm/deploy/version.json"), true)['stable'] ?? ''));
$ver = $verPedida ?: ultimaDe('crm');
if (! preg_match('/^\d+\.\d+\.\d+$/', $ver)) {
    fin('La central no dijo qué versión instalar.');
}
say("Hija $hija · CRM instalado $tiene · a instalar $ver");
if (! $verPedida && $tiene !== '' && version_compare($tiene, $ver, '>=')) {
    fin('Ya está al día.', 0);
}

// 2) Bajar y comprobar
$paq = bajar('crm', $ver);

// 3) Preparar (descomprimir aparte)
$stage = "$base/tmp/crm-$ver";
sh('rm -rf ' . escapeshellarg($stage));
@mkdir($stage, 0700, true);
sh('tar xzf ' . escapeshellarg($paq) . ' -C ' . escapeshellarg($stage), $rc);
if ($rc !== 0 || ! is_file("$stage/spark") || ! is_file("$stage/vendor/autoload.php")) {
    fin('El paquete no se pudo descomprimir bien.');
}
foreach (CONSERVAR as $p) {
    if (is_file("$crm/$p")) {
        @unlink("$stage/$p");
    }
}
// Carpetas de DATOS de la hija: si ya existen, el paquete no entra en ellas (fotos subidas, imágenes de productos…).
foreach (['uploaded_images', 'public/uploads', 'public/img/productos', 'public/data'] as $p) {
    if (is_dir("$crm/$p")) {
        sh('rm -rf ' . escapeshellarg("$stage/$p"));
    }
}
@unlink("$stage/.env");
sh('rm -rf ' . escapeshellarg("$stage/writable"));
// Antes de tocar nada: ¿puedo escribir todo lo que el paquete va a pisar?
$noPuedo = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($stage) + 1);
    $dst = "$crm/$rel";
    if ((file_exists($dst) && ! is_writable($dst)) || (! file_exists($dst) && is_dir(dirname($dst)) && ! is_writable(dirname($dst)))) {
        $noPuedo[] = $rel;
    }
}
if ($noPuedo) {
    fin(count($noPuedo) . ' archivo(s) del CRM no se pueden escribir sin permisos (ej. ' . implode(', ', array_slice($noPuedo, 0, 5)) . '). No se tocó nada.');
}
// Su API de SHALOM (si tiene): la huella de su código ANTES de copiar dice después si hay que reiniciarla.
[$shSvc, $shAndando] = servicioShalom($crm);
$shAntes = huellaShalom($crm);
if ($seco) {
    sh('rm -rf ' . escapeshellarg($stage));
    fin("ENSAYO: paquete $ver comprobado y aplicable" . ($shSvc !== '' ? " (su API de SHALOM, $shSvc, " . ($shAndando ? 'se reinicia si el paquete cambia su código' : 'está apagada: no se toca') . ')' : '') . '. No se tocó nada.', 0);
}

// 4) Respaldos (base + código). 1.4.1: primero se borran los viejos y se comprueba que haya sitio.
podarRespaldos($hija);
exigirEspacio($base, 2.0);
exigirEspacio($crm, 2.0);
@mkdir("$base/respaldos", 0700, true);
$ts = date('Ymd_His');
$env = (string) file_get_contents("$crm/.env");
$ev = function (string $k) use ($env): string {
    return preg_match('/^\s*' . preg_quote($k, '/') . '\s*=\s*(.*)$/m', $env, $m) ? trim(trim($m[1]), "\"'") : '';
};
$dbHost = $ev('database.default.hostname') ?: 'localhost';
$dbName = $ev('database.default.database');
$dbUser = $ev('database.default.username');
putenv('MYSQL_PWD=' . $ev('database.default.password'));
$dump = "$base/respaldos/$hija-$ts-base.sql.gz";
sh('bash -c ' . escapeshellarg('set -o pipefail; mysqldump --single-transaction --routines --no-tablespaces -h ' . escapeshellarg($dbHost) . ' -u ' . escapeshellarg($dbUser) . ' ' . escapeshellarg($dbName) . ' | gzip > ' . escapeshellarg($dump)), $rc);
if ($rc !== 0 || filesize($dump) < 1000) {
    fin('No se pudo respaldar la base. No se tocó nada.');
}
// 1.4.2: la copia ya no lleva .git (el historial, 370 MB) ni el entorno de Python de SHALOM (190 MB): la actualización no los toca,
// así que no hacen falta para volver atrás. La copia baja de ~490 MB a ~100 MB.
$codigo = "$base/respaldos/$hija-$ts-codigo.tgz";
sh('tar czf ' . escapeshellarg($codigo) . ' -C ' . escapeshellarg($crm) . ' --exclude=./.git --exclude=./shalom-integracion/.venv --exclude=./writable --exclude=./public/uploads --exclude=./public/img --exclude=./uploaded_images --exclude=./public/data --exclude="*.bak*" .', $rc);
if ($rc > 1) {   // 1 = «archivo cambió mientras se leía»: aceptable
    fin('No se pudo respaldar el código. No se tocó nada.');
}
say('Respaldos: ' . basename($dump) . ' y ' . basename($codigo));

// 5) Aplicar
$volver = function (string $motivo, ?callable $despues = null) use ($codigo, $crm, $devolverDueno): void {
    say("Algo falló ($motivo): devuelvo el código anterior…");
    sh('rm -rf ' . escapeshellarg("$crm/vendor"));
    // 1.4.1: --overwrite escribe DENTRO de cada archivo que ya existe (no lo borra y lo crea de nuevo), así conserva su grupo.
    // Sin eso, en una hija sin sudo los archivos volvían con el grupo del usuario y Apache respondía 403 (VITAWEB, 4-dic-2026).
    sh('tar xzf ' . escapeshellarg($codigo) . ' --overwrite -C ' . escapeshellarg($crm), $rc);
    if (! esRoot()) {
        sh('chmod -R o+rX ' . escapeshellarg("$crm/vendor"));   // vendor sí se crea de nuevo: son librerías públicas
    }
    $devolverDueno();
    if ($despues !== null) {
        $despues();
    }
    fin($rc === 0 ? "Revertido. El CRM quedó como estaba ($motivo)." : "¡NO SE PUDO REVERTIR! Restaurar a mano desde $codigo");
};
// vendor se reemplaza entero (no quedan librerías viejas mezcladas)
if (is_dir("$crm/vendor") && ! rename("$crm/vendor", "$crm/vendor.viejo-$ts")) {
    fin('No pude apartar vendor/. No se tocó nada.');
}
// cp -R (NO -a): lo que ya existe conserva dueño, grupo y permisos (la carpeta del CRM es del grupo www-data);
// lo nuevo nace con los permisos normales. Con -a la carpeta raíz heredaría el 700 del temporal y Apache no entraría.
sh('cp -R ' . escapeshellarg("$stage/.") . ' ' . escapeshellarg("$crm/"), $rc);
if ($rc !== 0) {
    sh('rm -rf ' . escapeshellarg("$crm/vendor") . ' && mv ' . escapeshellarg("$crm/vendor.viejo-$ts") . ' ' . escapeshellarg("$crm/vendor"));
    $volver('copia de archivos');
}
$devolverDueno();
say('Archivos copiados' . ($dueno !== '' ? " (dueño: $dueno)" : '') . '.');

// 6) Migraciones (aditivas, idempotentes)
$salida = sh('HARO_APP_DIR=' . escapeshellarg($crm) . ' bash ' . escapeshellarg("$crm/deploy/aplicar-migraciones.sh"), $rc);
echo $salida, "\n";
if ($rc !== 0) {
    sh('rm -rf ' . escapeshellarg("$crm/vendor") . ' && mv ' . escapeshellarg("$crm/vendor.viejo-$ts") . ' ' . escapeshellarg("$crm/vendor"));
    $volver('migraciones');
}

// 7) Salud: el login del CRM debe responder sin error
sleep(3);   // opcache revisa los archivos cada pocos segundos
$url = rtrim($ev('app.baseURL') ?: ('https://' . ($c['dominio'] ?? 'localhost') . '/'), '/') . '/admin/dashboard';
$ok = false;
for ($n = 0; $n < 3 && ! $ok; $n++) {
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true, 'follow_location' => 1]]));
    $cod = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) { $cod = (int) $m[1]; }
    }
    $ok = $cod === 200 && $r !== false && stripos($r, 'Whoops') === false && stripos($r, 'ErrorException') === false;
    if (! $ok) { sleep(4); }
}
if (! $ok) {
    sh('rm -rf ' . escapeshellarg("$crm/vendor") . ' && mv ' . escapeshellarg("$crm/vendor.viejo-$ts") . ' ' . escapeshellarg("$crm/vendor"));
    $volver("salud: $url respondió $cod");
}

// 8) Su API de SHALOM (1.3.4): si el paquete cambió su código, se reinicia para que lo use (si cambiaron sus librerías, se
//    las pone primero). Si no vuelve a responder, se revierte TODO el CRM y la API arranca otra vez con el código de antes.
//    Apagada a propósito o sin API: no se toca. Sin permiso para reiniciarla: el CRM queda y se avisa (no rompe nada).
$shNota = '';
$shDespues = huellaShalom($crm);
if ($shSvc !== '' && $shAndando && ($shDespues !== $shAntes || $FALLAR === 'shalom')) {
    say("El paquete cambia el código de su API de SHALOM: reinicio {$shSvc}…");
    [$shEst, $shMsg] = reiniciarShalom($shSvc, "$crm/shalom-integracion", $shDespues['req'] !== $shAntes['req'], $FALLAR === 'shalom');
    if ($shEst === 'fallo') {
        sh('rm -rf ' . escapeshellarg("$crm/vendor") . ' && mv ' . escapeshellarg("$crm/vendor.viejo-$ts") . ' ' . escapeshellarg("$crm/vendor"));
        $volver("API de SHALOM: $shMsg", static function () use ($shSvc): void {
            // Con el código de antes: se reinicia y se ESPERA a que responda (arranca en ~1 s), para no decir «quedó bien» a ciegas.
            sh((esRoot() ? '' : 'sudo -n ') . 'systemctl restart ' . escapeshellarg($shSvc), $rcv);
            $p = preg_match('#--port[ =](\d+)#', (string) @file_get_contents("/etc/systemd/system/$shSvc"), $m) ? (int) $m[1] : 0;
            $vive = $rcv === 0 && ($p <= 0 || http200("http://127.0.0.1:$p/health", 40, '"ok"'));
            say($vive ? "API de SHALOM otra vez con el código anterior y respondiendo ($shSvc)."
                : "OJO: $shSvc no volvió a responder con el código anterior; revisar con: journalctl -u $shSvc -n 50");
        });
    }
    $shNota = $shEst === 'ok' ? " · API de SHALOM $shMsg" : " · OJO, API de SHALOM: $shMsg";
}
sh('rm -rf ' . escapeshellarg("$crm/vendor.viejo-$ts") . ' ' . escapeshellarg($stage));
podar('crm');
say("LISTO: CRM $tiene → $ver (salud OK en $url)$shNota.");
passthru('php ' . escapeshellarg("$base/latido.php"));
exit(0);
