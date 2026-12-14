<?php
/**
 * AGENTE DE LA HIJA · latido (fase 1 de la Central de hijas, 3-nov-2026).
 *
 * Cada 10 minutos le dice a la central «estoy viva» y qué versión tiene de CRM, Chat, Robot y del propio agente.
 * NO manda nada del negocio (ni ventas, ni clientes, ni chats, ni llaves): solo versiones y salud del servidor.
 *
 * Instalación (sin sudo, como el usuario dueño de las carpetas):
 *   mkdir -p ~/haro-agente/hijas && cp latido.php actualizar.php ~/haro-agente/
 *   ~/haro-agente/hijas/<nombre>.json  →  {"central":"https://crm.tecnovaplus.online/central","llave":"hc_…",
 *                                          "crm":"/var/www/x-crm","chat":"/var/www/bandeja-x","robot":"/var/www/tecnobot-x"}
 *   crontab:  *\/10 * * * * php ~/haro-agente/latido.php >/dev/null 2>&1
 * Un servidor con varias hijas = un .json por hija; un solo cron.
 * Una hija puesta con el instalador de una línea (fase 6) lo tiene en /opt/haro-agente, con /etc/cron.d/haro-agente (root).
 * Prueba a mano:  php ~/haro-agente/latido.php -v
 *
 * Fase 7 (5-nov-2026): la central puede pedir actualizar VARIAS piezas (agente, crm, robot, chat). Primero el agente se
 * actualiza a sí mismo (una vez por servidor) y después cada pieza con actualizar.php (ya el nuevo); cada resultado se
 * avisa a la central. Nunca se actualiza sola: solo lo que pidió Joe, el cliente o la casilla «actualizar sola».
 */
const AGENTE_VER = '1.5.0';   // 1.5.0: en cada latido corre «php spark moto:tarea» en el CRM (alta automática en el servicio central de motorizados y reintentos de su cola), como el dueño de su carpeta writable · 1.4.2: la copia del código ya no lleva .git ni el entorno de Python de SHALOM (490 MB → ~100 MB) · 1.4.1: poda los respaldos viejos, no empieza sin espacio en disco y revierte sin perder permisos · 1.4.0: deja en el robot la clave de IA (embeddings) que le da la central, en datos/.rodobot/embeddings.json · 1.3.5: el respaldo de Chat y Robot salta las copias viejas (*.bak*, *.respaldo*); una de root ilegible frenaba la actualización · 1.3.4: al actualizar el CRM reinicia su API de SHALOM si cambió su código (--pieza shalom la reinicia sola) · 1.3.3: sin root basta el permiso de reiniciar ese servicio · 1.3.0: también Chat, Robot y el propio agente (fase 7) · 1.3.1: carpetas de trabajo vuelven a su dueño tras un sudo · 1.3.2: el servicio es el que corre servidor.js/server.js (no causa-fichas)
// Lo que sabe hacer este agente: la central solo le pide eso (los agentes viejos solo saben el CRM).
const AGENTE_SABE = ['piezas', 'agente', 'chat', 'robot', 'claves', 'moto'];

$verbose = in_array('-v', $argv ?? [], true);
$base = __DIR__;
$archivos = glob($base . '/hijas/*.json') ?: [];
if (! $archivos) {
    fwrite(STDERR, "No hay hijas configuradas en {$base}/hijas/*.json\n");
    exit(1);
}

function ver_json(string $f, string $clave): string
{
    if (! is_file($f)) {
        return '';
    }
    $j = json_decode((string) @file_get_contents($f), true);
    return is_array($j) && isset($j[$clave]) ? trim((string) $j[$clave]) : '';
}

function ver_crm(string $dir): string
{
    if ($dir === '' || ! is_dir($dir)) {
        return '';
    }
    // La versión instalada: el tag exacto si es un git (MIOX), si no la del deploy/version.json de esa copia.
    $head = @file_get_contents($dir . '/.git/HEAD');
    if ($head !== false && preg_match('/^[0-9a-f]{40}$/', trim($head))) {
        $sha = trim($head);
        foreach ((array) @scandir($dir . '/.git/refs/tags') as $t) {
            if (preg_match('/^v?\d+\.\d+\.\d+$/', (string) $t) && trim((string) @file_get_contents($dir . '/.git/refs/tags/' . $t)) === $sha) {
                return ltrim((string) $t, 'v');
            }
        }
    }
    return ver_json($dir . '/deploy/version.json', 'stable');
}

/** La versión del agente que está en disco (después de actualizarse a sí mismo ya es la nueva, aunque este proceso sea el viejo). */
function agenteVer(): string
{
    global $base;
    return preg_match("/const AGENTE_VER = '([\d.]+)'/", (string) @file_get_contents($base . '/latido.php'), $m) ? $m[1] : AGENTE_VER;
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

/**
 * Chat/Robot APAGADOS (servicio detenido, o sin servicio): la central no los actualiza, porque reiniciarlos los prendería.
 * Una carpeta que se maneja con git (la madre) no cuenta: esa nunca la actualiza el agente.
 */
function apagados(array $c): array
{
    $out = [];
    foreach (['chat' => 'servidor.js', 'robot' => 'server.js'] as $p => $main) {
        $dir = rtrim((string) ($c[$p] ?? ''), '/');
        if ($dir === '' || ! is_file("$dir/$main") || is_dir("$dir/.git")) {
            continue;
        }
        $svc = trim((string) ($c[$p . '_servicio'] ?? ''));
        if ($svc !== '') {
            $svc .= substr($svc, -8) === '.service' ? '' : '.service';
            $o = [];
            exec('systemctl is-active ' . escapeshellarg($svc) . ' 2>/dev/null', $o);
            $andando = trim((string) ($o[0] ?? '')) === 'active';
        } else {
            [, $andando] = unidadDe($dir, $main);
        }
        if (! $andando) {
            $out[] = $p;
        }
    }
    return $out;
}

/** Un latido de una hija: [código HTTP, respuesta, lo enviado]. Deja estado-<nombre>.json con la última respuesta. */
function latir(string $nombre, array $c): array
{
    global $base;
    $disco = @disk_free_space('/');
    $cuerpo = [
        'agente'   => agenteVer(),
        'crm'      => ver_crm((string) ($c['crm'] ?? '')),
        'chat'     => ver_json(rtrim((string) ($c['chat'] ?? ''), '/') . '/package.json', 'version'),
        'robot'    => ver_json(rtrim((string) ($c['robot'] ?? ''), '/') . '/package.json', 'version'),
        'servidor' => (string) gethostname(),
        'php'      => PHP_VERSION,
        'disco_libre_gb' => $disco !== false ? round($disco / 1073741824, 1) : null,
        'extra'    => ['carga' => function_exists('sys_getloadavg') ? (sys_getloadavg()[0] ?? null) : null, 'sabe' => AGENTE_SABE,
                       'root' => function_exists('posix_geteuid') && posix_geteuid() === 0, 'apagados' => apagados($c)],
    ];
    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\nAuthorization: Bearer {$c['llave']}\r\nUser-Agent: haro-agente/" . AGENTE_VER . "\r\n",
        'content'       => json_encode($cuerpo),
        'timeout'       => 15,
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents(rtrim((string) $c['central'], '/') . '/api/latido', false, $ctx);
    $codigo = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $codigo = (int) $m[1];
        }
    }
    $r = json_decode((string) $resp, true);
    $estado = ['hora' => date('c'), 'codigo' => $codigo, 'enviado' => $cuerpo, 'respuesta' => is_array($r) ? $r : null];
    @file_put_contents($base . '/estado-' . $nombre . '.json', json_encode($estado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return [$codigo, is_array($r) ? $r : [], $cuerpo, (string) $resp];
}

/**
 * Claves de IA (14-nov-2026): la central le entrega a ESTA hija su clave de embeddings (la propia o la compartida). Se deja en
 * <robot>/datos/.rodobot/embeddings.json y el robot la relee solo (sin reiniciar). Si la central ya no tiene clave, se quita el archivo
 * (solo si lo puso un agente: lleva «origen»). Una central vieja no manda «claves»: no se toca nada. Nunca falla el latido por esto.
 */
function aplicarClaves(string $nombre, array $c, array $r, bool $verbose): void
{
    if (! isset($r['claves']) || ! is_array($r['claves'])) {
        return;
    }
    $robot = rtrim((string) ($c['robot'] ?? ''), '/');
    if ($robot === '' || ! is_dir($robot . '/datos')) {
        return;
    }
    $dir = $robot . '/datos/.rodobot';
    $arch = $dir . '/embeddings.json';
    $e = $r['claves']['embeddings'] ?? null;
    if (is_array($e) && ! empty($e['clave']) && ! empty($e['proveedor'])) {
        $json = json_encode(['proveedor' => (string) $e['proveedor'], 'modelo' => (string) ($e['modelo'] ?? ''), 'clave' => (string) $e['clave'],
            'origen' => (string) ($e['origen'] ?? 'central')], JSON_UNESCAPED_SLASHES) . "\n";
        if (is_file($arch) && @file_get_contents($arch) === $json) {
            return;   // ya está igual
        }
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true)) {
            fwrite(STDERR, "[$nombre] claves: no pude crear $dir\n");
            return;
        }
        $tmp = $arch . '.tmp';
        if (@file_put_contents($tmp, $json) === false) {
            fwrite(STDERR, "[$nombre] claves: no pude escribir en $dir (permisos)\n");
            return;
        }
        @chmod($tmp, 0640);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {   // como root: el archivo queda del mismo dueño que la carpeta
            @chown($tmp, (int) @fileowner($dir));
            @chgrp($tmp, (int) @filegroup($dir));
        }
        if (! @rename($tmp, $arch)) {
            @unlink($tmp);
            fwrite(STDERR, "[$nombre] claves: no pude dejar $arch\n");
            return;
        }
        if ($verbose) {
            echo "[$nombre] clave de IA ({$e['proveedor']}, " . ($e['origen'] ?? 'central') . ") dejada en el robot\n";
        }
    } elseif (is_file($arch)) {
        $j = json_decode((string) @file_get_contents($arch), true);
        if (is_array($j) && ! empty($j['origen']) && @unlink($arch) && $verbose) {
            echo "[$nombre] la central ya no tiene clave de IA: se quitó la del robot\n";
        }
    }
}

/**
 * Motorizados (14-dic-2026, Rodo: «necesito que sea uniforme para migrarlo a todas las tiendas»). En cada latido, en el CRM de esta
 * hija: «php spark moto:tarea». La primera vez la tienda se da de alta sola en el servicio central de motorizados con la llave que
 * ya tiene con la central (central.token de su .env) y queda encendida y con avisos, como TECNOVA y MIOX; después solo reintenta lo
 * que no salió de su cola (los mensajes ya salen en el acto). Corre como el dueño de la carpeta writable del CRM (el mismo usuario
 * del sitio), para no dejar archivos de root. CRM sin el comando (anterior a la 2.42.12): no hace nada. Nunca falla el latido.
 */
function tareaMoto(string $nombre, array $c, bool $verbose): void
{
    $crm = rtrim((string) ($c['crm'] ?? ''), '/');
    if ($crm === '' || ! is_file("$crm/spark") || ! is_file("$crm/app/Commands/MotoTarea.php") || ! function_exists('posix_getpwuid')) {
        return;
    }
    $dueno = (string) (@posix_getpwuid((int) @fileowner("$crm/writable"))['name'] ?? '');
    $yo = (string) (@posix_getpwuid(posix_geteuid())['name'] ?? '');
    if ($dueno === '' || ! preg_match('/^[a-z_][a-z0-9_-]*$/', $dueno)) {
        return;
    }
    $php = escapeshellarg(PHP_BINARY ?: 'php');
    if ($dueno === $yo) {
        $como = $php;
    } elseif (posix_geteuid() === 0) {
        $como = 'runuser -u ' . escapeshellarg($dueno) . ' -- ' . $php;
    } else {
        $como = 'sudo -n -u ' . escapeshellarg($dueno) . ' ' . $php;
    }
    exec('cd ' . escapeshellarg($crm) . ' && timeout 120 ' . $como . ' spark moto:tarea 2>&1', $o, $rc);
    $linea = '';
    foreach ($o as $l) {
        if (strpos($l, 'moto:tarea') !== false) {
            $linea = trim(preg_replace('/\e\[[0-9;]*m/', '', $l));
        }
    }
    if ($rc !== 0 || $linea === '') {
        fwrite(STDERR, "[$nombre] moto:tarea no corrió (código $rc" . ($dueno !== $yo && posix_geteuid() !== 0 ? ", sin permiso para correr como $dueno" : '') . ")\n");
    } elseif ($verbose) {
        echo "[$nombre] $linea\n";
    }
}

/** Corre actualizar.php para una pieza y le avisa a la central cómo terminó. Devuelve true si salió bien. */
function actualizarPieza(string $nombre, array $c, string $pieza, string $desde, bool $verbose): bool
{
    global $base;
    $esRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
    // El CRM de una hija con «dueno» (archivos de otro usuario) necesita sudo; Chat y Robot lo piden solos para reiniciar.
    $sudo = $pieza === 'crm' && ! empty($c['dueno']) && ! $esRoot ? 'sudo -n ' : '';
    $log = $base . '/actualizar-' . $nombre . ($pieza === 'crm' ? '' : '-' . $pieza) . '.log';
    exec($sudo . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($base . '/actualizar.php') . ' ' . escapeshellarg($nombre)
        . ($pieza === 'crm' ? '' : ' --pieza ' . escapeshellarg($pieza)) . ' > ' . escapeshellarg($log) . ' 2>&1', $o, $rc);
    $lineas = array_values(array_filter(array_map('trim', (array) @file($log))));
    $clave = array_values(array_filter($lineas, fn ($l) => preg_match('/LISTO|ERROR|Revertido|al día|ENSAYO/u', $l)));
    $ultima = (string) ($clave ? end($clave) : end($lineas));
    $hasta = preg_match('/→ (\d+\.\d+\.\d+)/u', $ultima, $m) ? $m[1] : '';
    if ($verbose) {
        echo "[$nombre] $pieza: $ultima\n";
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 15, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nAuthorization: Bearer {$c['llave']}\r\n",
        'content' => json_encode(['ok' => $rc === 0, 'pieza' => $pieza, 'desde' => $desde, 'hasta' => $hasta, 'mensaje' => preg_replace('/^\[[^\]]*\]\s*/', '', $ultima)]),
    ]]);
    @file_get_contents(rtrim((string) $c['central'], '/') . '/api/actualizacion', false, $ctx);
    return $rc === 0;
}

$errores = 0;
$pendientes = [];
foreach ($archivos as $f) {
    $nombre = basename($f, '.json');
    $c = json_decode((string) file_get_contents($f), true);
    if (! is_array($c) || empty($c['central']) || empty($c['llave'])) {
        fwrite(STDERR, "[$nombre] config incompleta (central, llave)\n");
        $errores++;
        continue;
    }
    [$codigo, $r, $cuerpo, $resp] = latir($nombre, $c);
    if ($codigo !== 200 || empty($r['ok'])) {
        $errores++;
        fwrite(STDERR, "[$nombre] fallo HTTP $codigo: " . substr($resp, 0, 200) . "\n");
        tareaMoto($nombre, $c, $verbose);   // la cola de motorizados no depende de la central
        continue;
    }
    if ($verbose) {
        echo "[$nombre] OK · {$r['color']} · {$r['mensaje']}  (Agente " . AGENTE_VER . " · CRM {$cuerpo['crm']} · Chat {$cuerpo['chat']} · Robot {$cuerpo['robot']})\n";
    }
    aplicarClaves($nombre, $c, $r, $verbose);
    tareaMoto($nombre, $c, $verbose);
    // Actualizar A PEDIDO (Joe desde la central, el cliente desde su CRM o la casilla «actualizar sola»).
    // Central nueva: «piezas_actualizar» = [agente, crm, robot, chat]. Central vieja: «actualizar» = solo el CRM.
    $piezas = isset($r['piezas_actualizar']) && is_array($r['piezas_actualizar']) ? array_values(array_intersect(['agente', 'crm', 'robot', 'chat'], $r['piezas_actualizar']))
        : (! empty($r['actualizar']) ? ['crm'] : []);
    if ($piezas) {
        $pendientes[] = ['nombre' => $nombre, 'c' => $c, 'piezas' => $piezas, 'cuerpo' => $cuerpo];
    }
}

// El agente primero y UNA vez por servidor (sus archivos son los mismos para todas las hijas de aquí); después cada pieza
// con el actualizar.php que quedó (ya el nuevo).
$agenteHecho = null;
foreach ($pendientes as $p) {
    foreach ($p['piezas'] as $pieza) {
        if ($pieza === 'agente') {
            if ($agenteHecho === null) {
                $agenteHecho = actualizarPieza($p['nombre'], $p['c'], 'agente', AGENTE_VER, $verbose);
            } else {
                // Ya se hizo con otra hija de este servidor: solo se avisa el resultado.
                $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 15, 'ignore_errors' => true,
                    'header' => "Content-Type: application/json\r\nAuthorization: Bearer {$p['c']['llave']}\r\n",
                    'content' => json_encode(['ok' => $agenteHecho, 'pieza' => 'agente', 'desde' => AGENTE_VER, 'hasta' => '', 'mensaje' => 'Hecho junto con otra hija de este servidor.'])]]);
                @file_get_contents(rtrim((string) $p['c']['central'], '/') . '/api/actualizacion', false, $ctx);
            }
            continue;
        }
        actualizarPieza($p['nombre'], $p['c'], $pieza, (string) ($p['cuerpo'][$pieza] ?? ''), $verbose);
    }
    // Latido otra vez: la central ve enseguida las versiones nuevas.
    latir($p['nombre'], $p['c']);
}
exit($errores ? 1 : 0);
