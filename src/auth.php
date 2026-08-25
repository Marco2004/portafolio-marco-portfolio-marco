<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

const TRUSTED_DEVICE_COOKIE = 'mpv_remember';
const SECURITY_LOG_PATH = ROOT_PATH . '/src/logs/security.log';

/**
 * Bitácora de eventos de autenticación (intentos fallidos, bloqueos,
 * solicitudes de reset, OTP, altas de cuenta) para poder reconstruir qué pasó
 * ante un reporte de "no puedo entrar" o un intento de acceso sospechoso.
 * Vive fuera del webroot servible: src/.htaccess ya bloquea todo src/ por
 * HTTP. Nunca se registran contraseñas, códigos ni tokens, solo metadatos.
 */
function log_security_event(string $event, array $context = []): void {
    $dir = dirname(SECURITY_LOG_PATH);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    $line = sprintf(
        '[%s] ip=%s event=%s %s%s',
        date('Y-m-d H:i:s'),
        $ip,
        $event,
        http_build_query($context, '', ' '),
        PHP_EOL
    );
    error_log($line, 3, SECURITY_LOG_PATH);
    maybe_send_security_alert($event, $context, $ip);
}

/**
 * Eventos que además de quedar en la bitácora disparan una alerta por correo
 * al administrador (ver maybe_send_security_alert()). Dos familias:
 *
 * - Insistencia: un freno por IP excedido (rate_limited, cualquier bucket) o
 *   la cuenta bloqueada por contraseñas fallidas seguidas (account_locked).
 * - Sondeo dirigido: admin_gate_denied, login_failed, mcp_token_denied y
 *   otp_failed alertan desde el PRIMER intento, porque ninguno puede ocurrir
 *   por accidente — probar una clave en "?key=", escribir una contraseña en
 *   el login (que en producción vive detrás de la reja), mandar un Bearer a
 *   la API, o fallar un OTP (pantalla a la que solo se llega con la
 *   contraseña correcta) son actos de alguien que sabe qué está tocando. El
 *   ruido de fondo real de internet (escáneres probando rutas a ciegas)
 *   nunca genera estos eventos: la reja les responde 404 sin log.
 *
 * El doble candado de maybe_send_security_alert() (1 por evento+IP por hora,
 * más el tope global por hora) es lo que hace viable alertar desde el primer
 * intento sin que un ataque convierta la bandeja del admin en el objetivo.
 * mail_send_failed jamás debe entrar aquí: alertar fallos de correo mandando
 * correos es un bucle.
 */
const SECURITY_ALERT_EVENTS = [
    'rate_limited',
    'account_locked',
    'admin_gate_denied',
    'login_failed',
    'mcp_token_denied',
    'otp_failed',
];

function maybe_send_security_alert(string $event, array $context, string $ip): void {
    // Guarda de reentrada: si el propio envío genera eventos de bitácora
    // (ej. mail_send_failed dentro de send_email()), no se vuelve a entrar
    // aquí. La lista de arriba ya excluye esos eventos, pero la guarda hace
    // estructural el invariante en vez de depender de mantener la lista.
    static $sending = false;
    if ($sending || !in_array($event, SECURITY_ALERT_EVENTS, true)) {
        return;
    }
    $sending = true;
    try {
        $pdo = get_pdo();

        // Candado anti-diluvio: máximo UNA alerta por evento(+bucket)+IP por
        // hora. Cuando un bot excede un freno, cada petición siguiente
        // genera otro evento idéntico — sin este candado, el atacante
        // controlaría la bandeja del admin y de paso quemaría la cuota
        // diaria de Brevo, dejando sin correos al OTP del login real. Usa la
        // misma tabla rate_limit_hits pero con consultas propias en vez de
        // rate_limit_hit(): esa función registra en bitácora cada exceso, y
        // que este candado "se exceda" es su operación normal (todo lo
        // silenciado durante la hora), no un evento de seguridad que anotar.
        // Reloj de PHP explícito en ambas consultas — regla "reloj único".
        $alertBucket = cap('alert_' . $event . (isset($context['bucket']) ? '_' . $context['bucket'] : ''), 60);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM rate_limit_hits WHERE bucket = :b AND ip = :ip AND created_at > :cutoff');
        $stmt->execute(['b' => $alertBucket, 'ip' => $ip, 'cutoff' => date('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $stmt->fetchColumn() > 0) {
            return;
        }

        // Segundo candado, global: máximo 10 alertas por hora entre TODOS los
        // eventos e IPs juntos. El candado por IP no basta solo: una botnet
        // con cientos de IPs distintas pasaría el dedupe individual y aun
        // así convertiría las alertas en un diluvio. Diez correos en una
        // hora dicen "estás bajo ataque coordinado" igual de bien que
        // quinientos; el resto queda completo en la bitácora, que no tiene
        // tope. La fila usa ip='*' porque este contador no pertenece a
        // ninguna IP en particular. Se verifica ANTES de escribir el dedupe
        // por IP: si el tope global silencia esta alerta, ese evento+IP no
        // debe quedar marcado como "ya avisado" sin haberse avisado nunca.
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM rate_limit_hits WHERE bucket = :b AND ip = :ip AND created_at > :cutoff');
        $stmt->execute(['b' => 'alert_global', 'ip' => '*', 'cutoff' => date('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $stmt->fetchColumn() >= 10) {
            return;
        }

        $ins = $pdo->prepare('INSERT INTO rate_limit_hits (bucket, ip, created_at) VALUES (:b, :ip, :now)');
        $ins->execute(['b' => $alertBucket, 'ip' => $ip, 'now' => date('Y-m-d H:i:s')]);
        $ins->execute(['b' => 'alert_global', 'ip' => '*', 'now' => date('Y-m-d H:i:s')]);

        // Proyecto de un solo administrador: la alerta va al correo de esa
        // única cuenta. Sin cuenta creada todavía (setup.php pendiente) no
        // hay a quién avisar y se omite en silencio.
        $to = (string) ($pdo->query('SELECT email FROM admin_users ORDER BY id ASC LIMIT 1')->fetchColumn() ?: '');
        if ($to === '') {
            return;
        }

        // require_once aquí y no arriba del archivo: Mailer.php incluye
        // auth.php (para log_security_event()), así que incluirlo al cargar
        // crearía la dependencia circular que su cabecera promete evitar.
        // En tiempo de ejecución ya no hay ciclo: su require de auth.php
        // retorna de inmediato porque este archivo ya está cargado.
        require_once __DIR__ . '/Mailer.php';
        email_security_alert($to, [
            'event' => $event,
            'context' => $context,
            'ip' => $ip,
            'userAgent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
        ]);
    } catch (Throwable $e) {
        // Una alerta jamás debe tumbar la petición que la originó (ni la del
        // admin ni la del atacante, que debe recibir su 429/404 normal). El
        // detalle va al log de PHP, no a la bitácora — evita reentrar aquí.
        error_log('security alert failed: ' . $e->getMessage());
    } finally {
        $sending = false;
    }
}

function start_session_if_needed(): void {
    if (session_status() === PHP_SESSION_NONE) {
        $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $secure,
        ]);
        session_start();
    }
}

function ensure_session(): void {
    start_session_if_needed();
    enforce_session_idle_timeout();
}

function enforce_session_idle_timeout(): void {
    if (empty($_SESSION['admin_id'])) {
        return;
    }
    $last = $_SESSION['last_activity'] ?? time();
    if (time() - $last > SESSION_IDLE_TIMEOUT_MINUTES * 60) {
        do_logout();
        return;
    }
    $_SESSION['last_activity'] = time();
}

function is_logged_in(): bool {
    ensure_session();
    return !empty($_SESSION['admin_id']);
}

const ADMIN_GATE_COOKIE = 'mpv_admin_gate';

/**
 * Oculta /admin detrás de ADMIN_ACCESS_KEY (.env) para que nadie sin esa
 * clave sepa siquiera que el panel existe: responde 404 liso (no un 403, que
 * confirmaría la ruta) en vez de mostrar login.php a cualquier bot/escáner
 * que lo pruebe a ciegas — una capa extra sobre el login real (contraseña +
 * 2FA), no un reemplazo. Se visita una vez como
 * "login.php?key=LA_CLAVE" y desde ahí una cookie de un año recuerda el
 * navegador; no hay que repetir la clave en cada visita. No se usa en
 * reset-password.php/verify-email.php: esas páginas ya llegan con su propio
 * token de un solo uso mandado por correo, que cumple el mismo papel.
 */
/**
 * Ruta del cookie de la reja: se calcula a partir del propio request en vez
 * de un "/admin/" fijo — un "/admin/" fijo da por sentado que el proyecto
 * vive en la raíz del dominio. En XAMPP local (o cualquier hosting que sirva
 * el proyecto desde una subcarpeta, ej. "/portafolio-marco/admin/...") ese
 * valor fijo nunca coincide con la ruta real, así que el navegador jamás
 * reenvía el cookie — quedaba enmascarado mientras $_SESSION['admin_gate_ok']
 * siguiera viva, pero en cuanto la sesión se destruye (logout real, por
 * ejemplo) la reja vuelve a pedir la clave por URL cada vez, sin que el
 * cookie de un año sirva de nada. Mismo criterio que ya usan
 * forgot-password.php/setup.php/verify-email.php para construir enlaces
 * absolutos (dirname() sobre la URL actual, sin el query string).
 */
function admin_gate_cookie_path(): string {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    return rtrim(dirname($path), '/') . '/';
}

function require_admin_gate(): void {
    if (ADMIN_ACCESS_KEY === '') {
        return;
    }
    ensure_session();

    $key = $_GET['key'] ?? null;
    if ($key !== null) {
        // Mismo límite por IP que ya protege login_attempt (20/15min, ver
        // admin/login.php) — ADMIN_ACCESS_KEY es una cadena que el operador
        // escribe a mano en .env, sin garantía de longitud/entropía como un
        // hash o token generado; sin este freno, cada intento fallido es una
        // respuesta 404 casi instantánea (sin bcrypt ni consulta a BD de por
        // medio) que un bot podría probar a la velocidad de la red.
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        if (rate_limit_hit(get_pdo(), 'admin_gate', $ip, 20, 15 * 60)) {
            http_response_code(404);
            exit;
        }
        if (!hash_equals(ADMIN_ACCESS_KEY, $key)) {
            log_security_event('admin_gate_denied');
            http_response_code(404);
            exit;
        }
        $_SESSION['admin_gate_ok'] = true;
        setcookie(ADMIN_GATE_COOKIE, hash('sha256', ADMIN_ACCESS_KEY), [
            'expires' => time() + 60 * 60 * 24 * 365,
            'path' => admin_gate_cookie_path(),
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        // Redirige a la misma página sin "?key=..." apenas se guarda la
        // cookie — ya cumplió su propósito (quedó en el log del servidor de
        // todos modos, eso no se puede evitar) pero no hace falta que además
        // se quede en la URL visible del navegador ni que viaje en el header
        // Referer de los recursos que carga esa misma página (fuentes,
        // imágenes de terceros, etc.). Se conserva cualquier otro parámetro
        // ("?verified=1", etc.) — solo se quita "key".
        $remaining = $_GET;
        unset($remaining['key']);
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        header('Location: ' . $path . ($remaining ? ('?' . http_build_query($remaining)) : ''));
        exit;
    }

    if (!empty($_SESSION['admin_gate_ok'])) {
        return;
    }
    $cookie = $_COOKIE[ADMIN_GATE_COOKIE] ?? '';
    if ($cookie !== '' && hash_equals(hash('sha256', ADMIN_ACCESS_KEY), $cookie)) {
        $_SESSION['admin_gate_ok'] = true;
        return;
    }

    http_response_code(404);
    exit;
}

function require_login_page(string $loginUrl): void {
    if (!is_logged_in()) {
        header('Location: ' . $loginUrl);
        exit;
    }
}

function require_login_api(): void {
    if (!is_logged_in()) {
        json_response(['error' => 'No autenticado'], 401);
    }
}

function require_csrf(): void {
    ensure_session();
    $header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $header)) {
        json_response(['error' => 'Token de seguridad inválido, recarga la página.'], 403);
    }
}

/**
 * Autenticación para los endpoints de api/ que, además del dashboard (sesión
 * + CSRF), aceptan al cliente automatizado del portafolio (el servidor MCP)
 * vía "Authorization: Bearer <MCP_API_TOKEN>". El header decide el camino:
 * si viene un Bearer se valida SOLO el token — el CSRF no aplica ahí porque
 * no hay cookies ni sesión de por medio que un sitio de terceros pueda
 * disparar desde un navegador; si no viene, se exige la sesión del dashboard
 * con su CSRF, exactamente igual que antes de existir esta función. Con
 * MCP_API_TOKEN vacío en .env todo Bearer se rechaza: la puerta ni existe
 * hasta que el operador la configura, igual que ADMIN_ACCESS_KEY.
 *
 * Los Bearer fallidos llevan su propio bucket de rate limit ("mcp_token",
 * mismo perfil que admin_gate) y quedan en la bitácora de seguridad — no
 * porque el token sea adivinable (40 hex de random_bytes(), fuerza bruta
 * irreal), sino para que un bot tanteando la API no obtenga rechazos
 * instantáneos e ilimitados sin dejar rastro. Solo cuentan los fallos: el
 * uso legítimo del conector nunca toca este bucket (su freno de volumen es
 * el bucket ya existente del endpoint, ej. api_save).
 */
function require_login_api_or_token(): void {
    // Con PHP vía CGI/FastCGI (lo normal en hosting compartido, ej.
    // GoogieHost) Apache descarta el header Authorization antes de invocar
    // PHP, salvo que api/.htaccess lo preserve explícitamente (ver el bloque
    // SetEnvIf ahí — sin él, este bug solo aparecería en producción, nunca
    // en XAMPP local, donde mod_php sí lo entrega directo). Según cómo se
    // preserve, algunos setups lo entregan con el prefijo REDIRECT_; se leen
    // ambos.
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (str_starts_with($auth, 'Bearer ')) {
        if (MCP_API_TOKEN !== '' && hash_equals(MCP_API_TOKEN, substr($auth, 7))) {
            return;
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        if (rate_limit_hit(get_pdo(), 'mcp_token', $ip, 20, 15 * 60)) {
            json_response(['error' => 'Demasiados intentos seguidos. Espera unos minutos.'], 429);
        }
        log_security_event('mcp_token_denied');
        json_response(['error' => 'Token inválido'], 401);
    }
    require_login_api();
    require_csrf();
}

/**
 * CSRF para los formularios clásicos de auth (login, setup, forgot/reset
 * password, verify) — distinto de require_csrf()/$_SESSION['csrf'] de arriba,
 * que es para las llamadas fetch() del dashboard vía header. Estos forms
 * hacen POST normal con recarga completa, así que el token viaja como campo
 * oculto en vez de header.
 */
function csrf_field_token(): string {
    ensure_session();
    if (empty($_SESSION['form_csrf'])) {
        $_SESSION['form_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['form_csrf'];
}

function verify_csrf_field(?string $token): bool {
    ensure_session();
    return !empty($_SESSION['form_csrf']) && !empty($token) && hash_equals($_SESSION['form_csrf'], $token);
}

/**
 * Política de contraseña del servidor — espejo de los "hard fail" del
 * medidor visual en admin/assets/js/password-strength.js (mismo criterio,
 * para que el botón deshabilitado en el cliente y el rechazo del servidor
 * coincidan siempre). Sigue NIST 800-63B: longitud mínima + lista negra de
 * contraseñas filtradas pesan más que exigir mayúscula/símbolo a la fuerza.
 * $context son valores (usuario, correo) contra los que no debe coincidir.
 */
function validate_password_strength(string $password, array $context = []): array {
    if (strlen($password) < 8) {
        return ['ok' => false, 'error' => 'La contraseña debe tener al menos 8 caracteres.'];
    }
    $lower = mb_strtolower($password);
    foreach ($context as $value) {
        $value = mb_strtolower(trim((string) $value));
        if ($value !== '' && strlen($value) >= 3 && str_contains($lower, $value)) {
            return ['ok' => false, 'error' => 'La contraseña no puede contener tu usuario o correo.'];
        }
    }
    if (in_array($lower, COMMON_PASSWORDS, true)) {
        return ['ok' => false, 'error' => 'Esa contraseña es demasiado común — elige una distinta.'];
    }
    if (preg_match('/^(.)\1+$/', $password)) {
        return ['ok' => false, 'error' => 'Evita caracteres repetidos como "aaaaaaaa".'];
    }
    $sequences = 'abcdefghijklmnopqrstuvwxyz0123456789';
    if (str_contains($sequences, $lower) || str_contains(strrev($sequences), $lower)) {
        return ['ok' => false, 'error' => 'Evita secuencias obvias como "12345678" o "abcdefgh".'];
    }
    return ['ok' => true, 'error' => null];
}

/**
 * Mismo subconjunto de contraseñas filtradas/reutilizadas que
 * password-strength.js del lado del cliente (ver ese archivo para la nota
 * completa) — se mantiene aquí en minúsculas para comparar directo.
 */
const COMMON_PASSWORDS = [
    '123456', 'password', '123456789', '12345678', '12345', '1234567',
    '1234567890', 'qwerty', 'abc123', '111111', '123123', 'letmein',
    'welcome', 'monkey', 'login', 'admin', 'iloveyou', '1q2w3e4r', '000000',
    'qwerty123', 'dragon', 'master', 'hello', 'freedom', 'whatever',
    'qazwsx', 'trustno1', '654321', 'superman', '1qaz2wsx', 'sunshine',
    'princess', 'football', 'shadow', 'michael', 'jennifer', 'jordan',
    'hunter', 'buster', 'harley', 'ranger', 'daniel', 'starwars', '112233',
    'george', 'computer', 'michelle', 'jessica', 'pepper', '1111', 'zxcvbn',
    '555555', '11111111', '131313', '123321', 'asdf', 'asdfgh',
    'qwertyuiop', 'passw0rd', 'p@ssw0rd', 'p@ssword', 'changeme', 'root',
    'toor', 'administrator', 'guest', 'test', 'test123', 'temp', 'temp123',
    'default', 'letmein123', 'baseball', 'soccer', 'batman', 'spiderman',
    'ninja', 'mustang', 'access', 'flower', 'hottie', 'loveme', 'biteme',
    'jesus', 'trustme', 'cheese', 'banana', 'purple', 'orange', 'yellow',
    'chicken', 'asdfasdf', '1234', '12345678910', 'welcome1', 'abcd1234',
    '1a2b3c4d', 'contraseña', 'contrasena', 'password1', 'password123',
];

/**
 * Registra un intento en $bucket para la IP actual y devuelve true si ya se
 * pasó de $maxHits dentro de los últimos $windowSeconds. A diferencia de un
 * cooldown guardado en $_SESSION (se evade limpiando cookies o abriendo una
 * ventana de incógnito), esto vive en la base de datos por IP.
 */
function rate_limit_hit(PDO $pdo, string $bucket, string $ip, int $maxHits, int $windowSeconds): bool {
    // created_at se manda explícito con el reloj de PHP (nunca el DEFAULT
    // current_timestamp() de la columna, que usaría el reloj de MySQL) —
    // mismo criterio que el resto del proyecto (auth_tokens.expires_at,
    // admin_users.locked_until) para que esta comparación y la de abajo
    // corran siempre contra el mismo reloj. Se detectó en vivo que sin esto
    // el límite nunca se activaba en este servidor: PHP y MySQL corren en
    // zonas horarias distintas (PHP 8h adelante), así que created_at (reloj
    // de MySQL) siempre quedaba fuera de la ventana calculada con el reloj
    // de PHP — el conteo de abajo nunca pasaba de 0 sin importar cuántas
    // filas hubiera.
    $now = date('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO rate_limit_hits (bucket, ip, created_at) VALUES (:b, :ip, :now)')
        ->execute(['b' => $bucket, 'ip' => $ip, 'now' => $now]);

    $cutoff = date('Y-m-d H:i:s', time() - $windowSeconds);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM rate_limit_hits WHERE bucket = :b AND ip = :ip AND created_at > :cutoff');
    $stmt->execute(['b' => $bucket, 'ip' => $ip, 'cutoff' => $cutoff]);
    $count = (int) $stmt->fetchColumn();

    // Limpieza oportunista de filas viejas (1 de cada ~20 llamadas) para que
    // la tabla no crezca sin límite — no hace falta un cron aparte para esto.
    if (random_int(1, 20) === 1) {
        $pdo->prepare('DELETE FROM rate_limit_hits WHERE created_at < :old')
            ->execute(['old' => date('Y-m-d H:i:s', time() - 86400)]);
    }

    if ($count > $maxHits) {
        // Todo freno excedido queda en la bitácora (y de ahí puede salir la
        // alerta por correo, ver maybe_send_security_alert()). Se registra
        // aquí, en el único lugar por el que pasa cada bucket presente y
        // futuro, en vez de repetir la línea en cada endpoint — antes solo
        // admin_gate y mcp_token lo anotaban, cada uno en su llamador; los
        // frenos de login/reset/OTP/API se excedían sin dejar rastro.
        log_security_event('rate_limited', ['bucket' => $bucket, 'hits' => $count]);
        return true;
    }
    return false;
}

function admin_exists(PDO $pdo): bool {
    $stmt = $pdo->query('SELECT COUNT(*) FROM admin_users');
    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Chequeos previos al INSERT de create_admin(), para mostrar un error
 * específico en setup.php en vez de dejar que la restricción UNIQUE de la
 * BD truene como una PDOException sin capturar (username ya la tenía;
 * email la ganó junto con esta función — ver database/schema.sql).
 */
function username_taken(PDO $pdo, string $username): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM admin_users WHERE username = :u');
    $stmt->execute(['u' => $username]);
    return (int) $stmt->fetchColumn() > 0;
}

function email_taken(PDO $pdo, string $email): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM admin_users WHERE email = :e');
    $stmt->execute(['e' => $email]);
    return (int) $stmt->fetchColumn() > 0;
}

function create_admin(PDO $pdo, string $username, string $email, string $password): int {
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare('INSERT INTO admin_users (username, email, password_hash) VALUES (:u, :e, :p)');
    $stmt->execute(['u' => $username, 'e' => $email, 'p' => $hash]);
    log_security_event('admin_account_created', ['username' => $username]);
    return (int) $pdo->lastInsertId();
}

/**
 * Paso 1 del login: valida usuario-o-correo + contraseña. NO abre sesión
 * todavía — eso pasa hasta que se confirme el código enviado por correo (ver
 * create_login_otp()/verify_login_otp()) o exista un dispositivo confiable.
 * Aplica bloqueo temporal tras varios intentos fallidos seguidos.
 *
 * Devuelve el motivo exacto del fallo (no_such_account/locked/bad_password)
 * en vez de solo null. Esto es una decisión consciente: para un sistema de
 * un solo administrador (no multiusuario), Marco pidió explícitamente
 * mensajes específicos ("no existe ese usuario", "contraseña incorrecta",
 * "cuenta bloqueada") en vez de uno genérico. La contraparte es que ya no
 * se previene la enumeración de cuentas (alguien podría probar usuarios/
 * correos y notar cuál existe) — se acepta ese riesgo porque solo hay una
 * cuenta real y el login sigue protegido por bloqueo temporal + OTP por
 * correo en el segundo paso.
 */
function verify_credentials(PDO $pdo, string $identifier, string $password): array {
    // Dos parámetros nombrados distintos aunque el valor sea el mismo: PDO
    // corre con EMULATE_PREPARES=false, y reusar el mismo nombre en dos
    // placeholders ("WHERE username = :i OR email = :i") revienta con
    // "Invalid parameter number" (bug real que ya se dio en este proyecto).
    $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE username = :u OR email = :e LIMIT 1');
    $stmt->execute(['u' => $identifier, 'e' => $identifier]);
    $row = $stmt->fetch();
    if (!$row) {
        log_security_event('login_failed', ['identifier' => $identifier, 'reason' => 'no_such_account']);
        return ['admin' => null, 'reason' => 'not_found'];
    }
    if (is_locked_out($row)) {
        log_security_event('login_blocked', ['username' => $row['username'], 'reason' => 'locked_out']);
        return ['admin' => null, 'reason' => 'locked', 'locked_until' => $row['locked_until']];
    }
    if (!password_verify($password, $row['password_hash'])) {
        register_failed_attempt($pdo, (int) $row['id'], (int) $row['failed_attempts']);
        log_security_event('login_failed', ['username' => $row['username'], 'reason' => 'bad_password']);
        return ['admin' => null, 'reason' => 'bad_password'];
    }
    $pdo->prepare('UPDATE admin_users SET failed_attempts = 0, locked_until = NULL WHERE id = :id')
        ->execute(['id' => $row['id']]);
    return ['admin' => $row, 'reason' => null];
}

function is_locked_out(array $admin): bool {
    return !empty($admin['locked_until']) && strtotime($admin['locked_until']) > time();
}

function register_failed_attempt(PDO $pdo, int $adminId, int $currentAttempts): void {
    $attempts = $currentAttempts + 1;
    $lockedUntil = null;
    if ($attempts >= LOGIN_MAX_FAILED_ATTEMPTS) {
        $lockedUntil = date('Y-m-d H:i:s', time() + LOGIN_LOCKOUT_MINUTES * 60);
        $attempts = 0;
        log_security_event('account_locked', ['admin_id' => $adminId, 'minutes' => LOGIN_LOCKOUT_MINUTES]);
    }
    $stmt = $pdo->prepare('UPDATE admin_users SET failed_attempts = :a, locked_until = :l WHERE id = :id');
    $stmt->execute(['a' => $attempts, 'l' => $lockedUntil, 'id' => $adminId]);
}

/**
 * Paso 2 del login: código de 6 dígitos enviado por correo. Cualquier
 * código sin usar anterior para esa cuenta se invalida al generar uno nuevo.
 */
function create_login_otp(PDO $pdo, int $adminId): string {
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $hash = password_hash($code, PASSWORD_DEFAULT);
    $expires = date('Y-m-d H:i:s', time() + LOGIN_OTP_TTL_MINUTES * 60);

    $pdo->prepare("DELETE FROM auth_tokens WHERE admin_id = :id AND purpose = 'login_otp' AND consumed_at IS NULL")
        ->execute(['id' => $adminId]);
    $pdo->prepare("INSERT INTO auth_tokens (admin_id, purpose, token_hash, expires_at) VALUES (:id, 'login_otp', :hash, :exp)")
        ->execute(['id' => $adminId, 'hash' => $hash, 'exp' => $expires]);

    // Limpieza oportunista de tokens viejos de cualquier propósito (login_otp,
    // password_reset, email_verify) ya vencidos o consumidos — mismo patrón
    // que rate_limit_hit() para no necesitar un cron aparte. Se dispara aquí
    // porque create_login_otp() corre en cada intento de login, así que la
    // tabla no crece sin límite con el uso normal del panel.
    if (random_int(1, 20) === 1) {
        // Placeholder repetido (:old1/:old2 en vez de reusar :old): con
        // PDO::ATTR_EMULATE_PREPARES=false el driver nativo de MySQL no
        // permite el mismo named placeholder dos veces en una sola consulta.
        $cutoff = date('Y-m-d H:i:s', time() - 7 * 86400);
        $pdo->prepare('DELETE FROM auth_tokens WHERE expires_at < :old1 OR (consumed_at IS NOT NULL AND consumed_at < :old2)')
            ->execute(['old1' => $cutoff, 'old2' => $cutoff]);
    }

    return $code;
}

function verify_login_otp(PDO $pdo, int $adminId, string $code): bool {
    $stmt = $pdo->prepare("SELECT * FROM auth_tokens WHERE admin_id = :id AND purpose = 'login_otp' AND consumed_at IS NULL ORDER BY id DESC LIMIT 1");
    $stmt->execute(['id' => $adminId]);
    $row = $stmt->fetch();
    if (!$row || strtotime($row['expires_at']) < time() || (int) $row['attempts'] >= LOGIN_OTP_MAX_ATTEMPTS) {
        return false;
    }
    if (!password_verify($code, $row['token_hash'])) {
        $pdo->prepare('UPDATE auth_tokens SET attempts = attempts + 1 WHERE id = :id')->execute(['id' => $row['id']]);
        log_security_event('otp_failed', ['admin_id' => $adminId]);
        return false;
    }
    $pdo->prepare('UPDATE auth_tokens SET consumed_at = :now WHERE id = :id')
        ->execute(['now' => date('Y-m-d H:i:s'), 'id' => $row['id']]);
    return true;
}

/**
 * Completa el login (después de OTP correcto, o de un dispositivo confiable
 * válido): regenera el ID de sesión y guarda el usuario en sesión.
 */
function complete_login(array $admin): void {
    ensure_session();
    session_regenerate_id(true);
    $_SESSION['admin_id'] = (int) $admin['id'];
    $_SESSION['admin_username'] = $admin['username'];
    $_SESSION['last_activity'] = time();
    unset($_SESSION['pending_admin_id']);
}

/* ---------- Recordar este dispositivo (30 días) ---------- */

function issue_trusted_device(PDO $pdo, int $adminId): void {
    $selector = bin2hex(random_bytes(9));
    $validator = bin2hex(random_bytes(33));
    $hash = password_hash($validator, PASSWORD_DEFAULT);
    $expires = date('Y-m-d H:i:s', time() + TRUSTED_DEVICE_DAYS * 86400);

    $pdo->prepare('INSERT INTO trusted_devices (admin_id, selector, validator_hash, expires_at) VALUES (:id, :sel, :hash, :exp)')
        ->execute(['id' => $adminId, 'sel' => $selector, 'hash' => $hash, 'exp' => $expires]);

    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie(TRUSTED_DEVICE_COOKIE, $selector . ':' . $validator, [
        'expires' => time() + TRUSTED_DEVICE_DAYS * 86400,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $secure,
    ]);
}

/**
 * Si la cookie de dispositivo confiable es válida, devuelve la fila del
 * admin correspondiente; si no, null (incluye "no hay cookie").
 */
function check_trusted_device(PDO $pdo): ?array {
    if (empty($_COOKIE[TRUSTED_DEVICE_COOKIE])) {
        return null;
    }
    [$selector, $validator] = array_pad(explode(':', $_COOKIE[TRUSTED_DEVICE_COOKIE], 2), 2, '');
    if ($selector === '' || $validator === '') {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM trusted_devices WHERE selector = :sel LIMIT 1');
    $stmt->execute(['sel' => $selector]);
    $device = $stmt->fetch();
    if (!$device || strtotime($device['expires_at']) < time() || !password_verify($validator, $device['validator_hash'])) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $device['admin_id']]);
    return $stmt->fetch() ?: null;
}

function clear_trusted_device_cookie(?PDO $pdo = null): void {
    if (!empty($_COOKIE[TRUSTED_DEVICE_COOKIE])) {
        // También borra la fila en trusted_devices, no solo la cookie del
        // navegador — si no, el selector:validator seguía siendo un
        // credential válido por 30 días si alguien lo recuperaba después
        // (historial del navegador, perfil restaurado, etc.), contradiciendo
        // que "cerrar sesión" revoque el dispositivo confiable.
        if ($pdo !== null) {
            [$selector] = array_pad(explode(':', $_COOKIE[TRUSTED_DEVICE_COOKIE], 2), 2, '');
            if ($selector !== '') {
                $pdo->prepare('DELETE FROM trusted_devices WHERE selector = :sel')->execute(['sel' => $selector]);
            }
        }
        // Mismas opciones (httponly/samesite/secure) que set_trusted_device_cookie():
        // algunos navegadores no borran una cookie si los atributos no coinciden.
        $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        setcookie(TRUSTED_DEVICE_COOKIE, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $secure,
        ]);
    }
}

/* ---------- Recuperar contraseña ---------- */

function create_password_reset_token(PDO $pdo, int $adminId): string {
    $token = bin2hex(random_bytes(32));
    $hash = password_hash($token, PASSWORD_DEFAULT);
    $expires = date('Y-m-d H:i:s', time() + PASSWORD_RESET_TTL_MINUTES * 60);

    $pdo->prepare("DELETE FROM auth_tokens WHERE admin_id = :id AND purpose = 'password_reset' AND consumed_at IS NULL")
        ->execute(['id' => $adminId]);
    $pdo->prepare("INSERT INTO auth_tokens (admin_id, purpose, token_hash, expires_at) VALUES (:id, 'password_reset', :hash, :exp)")
        ->execute(['id' => $adminId, 'hash' => $hash, 'exp' => $expires]);

    log_security_event('password_reset_requested', ['admin_id' => $adminId]);
    return $token;
}

/**
 * Busca entre los tokens de recuperación vigentes cuál corresponde al valor
 * recibido por URL (hay que probarlos todos porque están hasheados, no se
 * puede buscar por igualdad directa en SQL).
 *
 * expires_at se compara contra el reloj de PHP (:now), nunca contra NOW() de
 * MySQL — mismo criterio no negociable que rate_limit_hit() (ver su
 * docblock): expires_at siempre se escribió con date() de PHP
 * (create_password_reset_token()), así que compararlo contra el reloj de
 * MySQL podía dejar el token "vigente" horas de más o de menos si ambos
 * relojes no coinciden exactamente, como pasa en este mismo servidor XAMPP.
 */
function find_password_reset(PDO $pdo, string $token): ?array {
    $stmt = $pdo->prepare("SELECT * FROM auth_tokens WHERE purpose = 'password_reset' AND consumed_at IS NULL AND expires_at > :now");
    $stmt->execute(['now' => date('Y-m-d H:i:s')]);
    foreach ($stmt->fetchAll() as $row) {
        if (password_verify($token, $row['token_hash'])) {
            return $row;
        }
    }
    return null;
}

function consume_password_reset(PDO $pdo, int $tokenId, int $adminId, string $newPassword): void {
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE admin_users SET password_hash = :h, failed_attempts = 0, locked_until = NULL WHERE id = :id')
            ->execute(['h' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => $adminId]);
        $pdo->prepare('UPDATE auth_tokens SET consumed_at = :now WHERE id = :id')
            ->execute(['now' => date('Y-m-d H:i:s'), 'id' => $tokenId]);
        // Una contraseña olvidada puede significar cuenta comprometida:
        // invalida sesiones futuras vía dispositivos confiables y OTPs pendientes.
        $pdo->prepare('DELETE FROM trusted_devices WHERE admin_id = :id')->execute(['id' => $adminId]);
        $pdo->prepare("DELETE FROM auth_tokens WHERE admin_id = :id AND purpose = 'login_otp' AND consumed_at IS NULL")
            ->execute(['id' => $adminId]);
        $pdo->commit();
        log_security_event('password_reset_completed', ['admin_id' => $adminId]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/* ---------- Verificación de correo (tras setup.php, antes del primer login) ---------- */

function create_email_verification_token(PDO $pdo, int $adminId): string {
    $token = bin2hex(random_bytes(32));
    $hash = password_hash($token, PASSWORD_DEFAULT);
    $expires = date('Y-m-d H:i:s', time() + EMAIL_VERIFY_TTL_MINUTES * 60);

    $pdo->prepare("DELETE FROM auth_tokens WHERE admin_id = :id AND purpose = 'email_verify' AND consumed_at IS NULL")
        ->execute(['id' => $adminId]);
    $pdo->prepare("INSERT INTO auth_tokens (admin_id, purpose, token_hash, expires_at) VALUES (:id, 'email_verify', :hash, :exp)")
        ->execute(['id' => $adminId, 'hash' => $hash, 'exp' => $expires]);

    return $token;
}

/**
 * Igual que find_password_reset(): hay que probar todos los tokens vigentes
 * porque están hasheados, no se puede buscar por igualdad directa en SQL.
 * Mismo criterio de reloj de PHP en la comparación de expires_at — ver el
 * docblock de find_password_reset().
 */
function find_email_verification(PDO $pdo, string $token): ?array {
    $stmt = $pdo->prepare("SELECT * FROM auth_tokens WHERE purpose = 'email_verify' AND consumed_at IS NULL AND expires_at > :now");
    $stmt->execute(['now' => date('Y-m-d H:i:s')]);
    foreach ($stmt->fetchAll() as $row) {
        if (password_verify($token, $row['token_hash'])) {
            return $row;
        }
    }
    return null;
}

function consume_email_verification(PDO $pdo, int $tokenId, int $adminId): void {
    $pdo->beginTransaction();
    try {
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE admin_users SET email_verified_at = :now WHERE id = :id')->execute(['now' => $now, 'id' => $adminId]);
        $pdo->prepare('UPDATE auth_tokens SET consumed_at = :now WHERE id = :id')->execute(['now' => $now, 'id' => $tokenId]);
        $pdo->commit();
        log_security_event('email_verified', ['admin_id' => $adminId]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function do_logout(): void {
    start_session_if_needed();
    $_SESSION = [];
    session_destroy();
}
