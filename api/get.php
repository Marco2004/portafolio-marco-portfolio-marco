<?php
// Contraparte de lectura de api/save.php: devuelve el contenido completo del
// portafolio como JSON para que un cliente automatizado (el servidor MCP)
// pueda leer el estado actual, modificar solo la parte relevante y reenviar
// el payload completo a save.php. El dashboard no usa esta ruta: sigue
// recibiendo el mismo Portfolio::getAll() embebido inline en el HTML de
// admin/index.php (#admin-data), sin una petición extra.
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/Portfolio.php';

// Sesión del dashboard (con CSRF) o token Bearer del servidor MCP — ver el
// docblock de esta función en src/auth.php.
require_login_api_or_token();

$pdo = get_pdo();

// Mismo techo defensivo (y mismo perfil) que api_save en api/save.php: leer
// es barato, pero ningún endpoint autenticado se queda sin freno por IP —
// pone un límite a lo que un token o sesión comprometidos pueden golpear.
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
if (rate_limit_hit($pdo, 'api_get', $ip, 60, 5 * 60)) {
    json_response(['error' => 'Demasiadas solicitudes seguidas. Espera unos minutos e intenta de nuevo.'], 429);
}

json_response(['data' => Portfolio::getAll($pdo)]);
