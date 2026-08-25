<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php'; // solo para log_security_event() — auth.php nunca incluye este archivo, sin dependencia circular.

/**
 * Envía un correo vía la API HTTP de Brevo (ver BREVO_API_KEY en .env) en vez
 * de SMTP — los hosts gratuitos (Google Cloud, etc.) suelen bloquear los
 * puertos SMTP salientes, pero no el puerto 443/HTTPS que usa esta API.
 * Devuelve false en vez de lanzar una excepción — el llamador decide qué
 * mostrar al usuario si el envío falla (API key mal configurada, sin
 * internet, cuota agotada, etc.), igual que antes con SMTP.
 */
function send_email(string $to, string $subject, string $htmlBody): bool {
    if (BREVO_API_KEY === '' || MAIL_FROM_EMAIL === '') {
        log_security_event('mail_send_failed', ['reason' => 'brevo_not_configured']);
        return false;
    }

    $payload = json_encode([
        'sender' => ['name' => MAIL_FROM_NAME, 'email' => MAIL_FROM_EMAIL],
        'to' => [['email' => $to]],
        'subject' => $subject,
        'htmlContent' => $htmlBody,
        'textContent' => strip_tags($htmlBody),
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'api-key: ' . BREVO_API_KEY,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        // Cortos a propósito: una API de correo caída o lenta no debe colgar
        // una petición de login/setup del panel — el usuario ve el flujo de
        // "?mail_error" y puede reintentar en vez de esperar indefinidamente.
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
    ]);
    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $status < 200 || $status >= 300) {
        // No se loguea $payload/$response completos: podrían incluir el
        // asunto/cuerpo del correo (código OTP, link de reset) en texto
        // plano dentro de la bitácora de seguridad.
        log_security_event('mail_send_failed', ['status' => $status, 'curl_error' => $curlError]);
        return false;
    }
    return true;
}

/**
 * Plantilla HTML compartida por todos los correos del proyecto — header con
 * marca, cuerpo, botón de acción opcional y footer, con la misma paleta
 * oscura que el dashboard (colores en hex porque los clientes de correo no
 * soportan var()/custom properties de CSS). Antes cada archivo (setup.php,
 * login.php, verify.php, forgot-password.php) armaba su propio HTML suelto;
 * centralizarlo aquí evita que cada correo se vea distinto y que un cambio
 * de estilo tenga que repetirse en cuatro lugares.
 *
 * $cta: ['label' => string, 'url' => string] o null si el correo no necesita botón.
 */
function render_email(string $title, string $bodyHtml, ?array $cta = null): string {
    $ctaHtml = '';
    if ($cta) {
        $ctaHtml = '
        <tr>
          <td align="center" style="padding: 8px 0 4px;">
            <a href="' . e($cta['url']) . '" target="_blank" rel="noopener"
              style="display:inline-block; padding:13px 28px; border-radius:8px; background:#1f6feb; color:#ffffff; font-weight:600; font-size:14px; text-decoration:none; font-family:Arial,Helvetica,sans-serif;">
              ' . e($cta['label']) . '
            </a>
          </td>
        </tr>';
    }

    $siteName = e(SITE_NAME);
    $year = date('Y');

    return '<!DOCTYPE html>
<html lang="es">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0; padding:0; background:#0d1117; font-family:Arial,Helvetica,sans-serif;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#0d1117; padding:32px 16px;">
    <tr>
      <td align="center">
        <table role="presentation" width="480" cellpadding="0" cellspacing="0" style="max-width:480px; width:100%; background:#161b22; border:1px solid #30363d; border-radius:14px; overflow:hidden;">
          <tr>
            <td style="padding:20px 28px; background:#010409; border-bottom:1px solid #21262d;">
              <table role="presentation" cellpadding="0" cellspacing="0"><tr>
                <td style="width:32px; height:32px; border-radius:8px; background:#1f6feb; color:#ffffff; font-weight:700; font-size:15px; text-align:center; vertical-align:middle; font-family:monospace;">M</td>
                <td style="padding-left:11px; color:#e6edf3; font-weight:600; font-size:14px;">' . $siteName . '</td>
              </tr></table>
            </td>
          </tr>
          <tr>
            <td style="padding:30px 28px 8px;">
              <h1 style="margin:0 0 16px; color:#e6edf3; font-size:19px; font-weight:700;">' . e($title) . '</h1>
              <div style="color:#c9d1d9; font-size:14.5px; line-height:1.65;">' . $bodyHtml . '</div>
            </td>
          </tr>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $ctaHtml . '</table>
          <tr>
            <td style="padding:22px 28px 26px;">
              <hr style="border:none; border-top:1px solid #21262d; margin:0 0 16px;">
              <p style="margin:0; color:#6e7681; font-size:11.5px; line-height:1.6;">
                Correo automático de ' . $siteName . ' — no respondas a esta dirección.<br>
                © ' . $year . ' ' . $siteName . '.
              </p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>';
}

/* ---------- Correos concretos del proyecto ---------- */

function email_verification(string $to, string $verifyUrl): bool {
    $body = '<p>Gracias por crear tu cuenta de administrador. Antes de poder iniciar sesión, confirma que esta dirección de correo es tuya — así nos aseguramos de que los códigos de acceso y las alertas de seguridad realmente te lleguen.</p>
        <p>Este enlace vence en ' . EMAIL_VERIFY_TTL_MINUTES . ' minutos.</p>';
    $html = render_email('Confirma tu correo electrónico', $body, ['label' => 'Verificar mi correo', 'url' => $verifyUrl]);
    return send_email($to, 'Confirma tu correo — ' . SITE_NAME, $html);
}

function email_welcome(string $to, string $username): bool {
    $body = '<p>Tu cuenta de administrador del panel se creó y verificó correctamente.</p>
        <p><strong>Usuario:</strong> ' . e($username) . '<br>
        <strong>Fecha:</strong> ' . e(date('d/m/Y H:i')) . '</p>
        <p>Cada inicio de sesión te va a pedir un código de acceso enviado a este correo. Si tú no creaste esta cuenta, alguien más tiene acceso a este servidor — revísalo cuanto antes.</p>';
    $html = render_email('Cuenta creada', $body);
    return send_email($to, 'Cuenta creada — ' . SITE_NAME, $html);
}

function email_login_otp(string $to, string $code): bool {
    // El "¿no lo pediste?" de abajo no es cortesía de plantilla: este correo
    // solo se genera DESPUÉS de validar la contraseña correcta, así que
    // recibirlo sin haberlo pedido significa exactamente "alguien tiene tu
    // contraseña". El consejo genérico de "ignora este correo" que llevaba
    // antes era el peor posible para ese caso.
    $body = '<p>Tu código de acceso es:</p>
        <p style="font-size:30px; font-weight:700; letter-spacing:0.12em; color:#e6edf3; margin:10px 0;">' . e($code) . '</p>
        <p>Vence en ' . LOGIN_OTP_TTL_MINUTES . ' minutos.</p>
        <p><strong>¿No pediste este código?</strong> Entonces alguien escribió tu contraseña correcta para llegar hasta aquí. Ignorarlo no basta: restablécela de inmediato con el botón de abajo — eso también cierra los dispositivos recordados y cualquier código pendiente.</p>';
    $html = render_email('Tu código de acceso', $body, ['label' => 'Restablecer contraseña', 'url' => site_url('/admin/forgot-password.php')]);
    return send_email($to, 'Tu código de acceso — ' . SITE_NAME, $html);
}

function email_password_reset_link(string $to, string $resetUrl): bool {
    $body = '<p>Pediste restablecer tu contraseña del panel de administración.</p>
        <p>Este enlace vence en ' . PASSWORD_RESET_TTL_MINUTES . ' minutos. Si no fuiste tú, ignora este correo — tu contraseña actual sigue funcionando.</p>';
    $html = render_email('Recuperar acceso', $body, ['label' => 'Restablecer contraseña', 'url' => $resetUrl]);
    return send_email($to, 'Recuperar acceso — ' . SITE_NAME, $html);
}

function email_password_reset_confirmed(string $to): bool {
    $body = '<p>Tu contraseña se restableció correctamente el ' . e(date('d/m/Y \a \l\a\s H:i')) . '.</p>
        <p>Por seguridad, cerramos todos los dispositivos recordados y sesiones pendientes. Si no fuiste tú quien hizo este cambio, contacta al responsable del sitio de inmediato.</p>';
    $html = render_email('Tu contraseña fue restablecida', $body);
    return send_email($to, 'Tu contraseña fue restablecida — ' . SITE_NAME, $html);
}

/**
 * $meta: ['ip' => string, 'userAgent' => string, 'remembered' => bool].
 * Formato inspirado en las alertas de acceso de Google: encabezado directo
 * ("¿Fuiste tú?"), dispositivo/navegador traducidos a texto legible (ver
 * parse_user_agent() en helpers.php) en vez del User-Agent crudo, y un botón
 * de acción claro — no solo una línea de texto al final — para restablecer
 * la contraseña si el acceso no fue reconocido.
 */
function email_new_login_notice(string $to, array $meta): bool {
    $ua = parse_user_agent($meta['userAgent'] ?? '');
    $deviceSummary = $ua['browser'] . ' en ' . $ua['os'] . ' · ' . $ua['device'];
    $rememberedText = $meta['remembered']
        ? 'Sí — no se te volverá a pedir un código de acceso en este dispositivo durante ' . TRUSTED_DEVICE_DAYS . ' días.'
        : 'No — la próxima vez que inicies sesión desde aquí se te pedirá un código de acceso.';
    // geolocate_ip() nunca lanza ni retrasa perceptiblemente esto (timeout de
    // 2-3s, ver su docblock en helpers.php) — si falla o la IP es privada
    // (ej. red local de XAMPP) simplemente se omite la línea de ubicación.
    $location = geolocate_ip($meta['ip'] ?? '');

    $body = '<p>Detectamos un nuevo inicio de sesión en tu panel de administración de ' . e(SITE_NAME) . '. Si fuiste tú, no necesitas hacer nada más.</p>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:14px 0; background:#0d1117; border:1px solid #21262d; border-radius:10px;">
          <tr><td style="padding:14px 18px;">
            <p style="margin:0 0 8px; color:#e6edf3; font-weight:600; font-size:14px;">' . e($deviceSummary) . '</p>
            <p style="margin:0; color:#8b949e; font-size:13px; line-height:1.7;">
              Fecha: ' . e(date('d/m/Y \a \l\a\s H:i')) . '<br>' .
              ($location ? 'Ubicación aproximada: ' . e($location) . '<br>' : '') . '
              Dirección IP: ' . e($meta['ip'] ?? 'desconocida') . '<br>
              Dispositivo recordado: ' . e($rememberedText) . '
            </p>
          </td></tr>
        </table>
        <p style="color:#6e7681; font-size:12px;">La ubicación es aproximada (se calcula a partir de la IP, no de GPS) y puede no coincidir exactamente con tu ubicación real, sobre todo en redes móviles o VPN.</p>
        <p><strong>¿No fuiste tú?</strong> Alguien más podría tener tu contraseña — restablécela de inmediato con el botón de abajo. Eso cierra todas las sesiones y dispositivos recordados.</p>';
    $html = render_email('Nuevo inicio de sesión', $body, ['label' => 'Restablecer contraseña', 'url' => site_url('/admin/forgot-password.php')]);
    return send_email($to, 'Nuevo inicio de sesión — ' . SITE_NAME, $html);
}

/**
 * Alerta de seguridad al administrador (la dispara maybe_send_security_alert()
 * en src/auth.php, con su doble candado: 1 correo por evento+IP por hora y
 * tope global de 10/hora). Cubre las dos familias de SECURITY_ALERT_EVENTS:
 * insistencia contra un freno (rate_limited, account_locked) y sondeo
 * dirigido desde el primer intento (clave de la reja, contraseña, token
 * Bearer, código OTP). Mismo formato legible que el aviso de nuevo login —
 * qué pasó en lenguaje claro, cuándo, desde qué IP/ubicación/navegador — y
 * cada caso cierra con su recomendación concreta de qué hacer, porque una
 * alerta sin siguiente paso solo genera ansiedad. Nunca se incluye el
 * secreto probado (token, contraseña, código), solo metadatos, igual que la
 * bitácora.
 *
 * $meta: ['event' => string, 'context' => array, 'ip' => string, 'userAgent' => string].
 */
function email_security_alert(string $to, array $meta): bool {
    // Qué protege cada bucket, en palabras — el nombre técnico solo, sin
    // contexto, obliga a ir a buscar en el código qué significaba.
    $bucketLabels = [
        'login_attempt' => 'intentos de iniciar sesión con contraseña',
        'admin_gate' => 'intentos de adivinar la clave de acceso de /admin',
        'mcp_token' => 'intentos con un token de API (Bearer) inválido',
        'password_reset' => 'solicitudes de restablecer la contraseña',
        'password_reset_confirm' => 'intentos de usar un enlace de restablecimiento',
        'login_otp_resend' => 'reenvíos del código de acceso',
        'login_otp_verify' => 'intentos de adivinar el código de acceso (OTP)',
        'email_verify_resend' => 'reenvíos del enlace de verificación de correo',
        'api_save' => 'peticiones de guardado a la API del panel',
        'api_get' => 'peticiones de lectura a la API del panel',
        'api_upload_image' => 'subidas de imagen a la API del panel',
    ];

    $context = $meta['context'] ?? [];
    $event = (string) ($meta['event'] ?? '');
    // Casi toda recomendación desemboca en "restablece tu contraseña": es la
    // única acción con URL propia (las demás — rotar claves/token — se hacen
    // a mano en el .env del servidor y solo se describen en el texto).
    $resetCta = ['label' => 'Restablecer contraseña', 'url' => site_url('/admin/forgot-password.php')];
    $cta = null;

    switch ($event) {
        case 'account_locked':
            $headline = 'La cuenta de administrador quedó bloqueada temporalmente';
            $what = 'Alguien escribió la contraseña incorrecta ' . LOGIN_MAX_FAILED_ATTEMPTS
                . ' veces seguidas y la cuenta quedó bloqueada durante '
                . (int) ($context['minutes'] ?? LOGIN_LOCKOUT_MINUTES) . ' minutos.';
            $reco = 'Si fuiste tú tecleando de más, solo espera ese tiempo y vuelve a intentar. '
                . 'Si no fuiste tú: alguien conoce tu usuario y está probando contraseñas — '
                . 'restablece la tuya con el botón de abajo (eso también cierra los dispositivos '
                . 'recordados y códigos pendientes) y revisa la bitácora del servidor para ver '
                . 'desde qué IPs vienen los intentos.';
            $cta = $resetCta;
            break;

        case 'admin_gate_denied':
            $headline = 'Alguien probó la clave de acceso de /admin';
            $what = 'Llegó una petición a /admin con una clave incorrecta en "?key=". Eso no es '
                . 'un escáner genérico: quien la mandó sabe que el panel existe y que se abre con '
                . 'una clave. Recibió un 404, como si ahí no hubiera nada.';
            $reco = 'Si no fuiste tú (ni un navegador tuyo con una URL vieja guardada), da por '
                . 'hecho que la existencia de la reja ya no es secreta: cambia ADMIN_ACCESS_KEY '
                . 'en el .env del servidor y evita compartir o guardar enlaces que incluyan '
                . '"?key=". Con la clave nueva, quien tenía la vieja vuelve a ver puros 404.';
            break;

        case 'login_failed':
            $who = (string) ($context['username'] ?? $context['identifier'] ?? 'desconocido');
            if (($context['reason'] ?? '') === 'no_such_account') {
                $headline = 'Intento de acceso con un usuario inexistente';
                $what = 'Alguien intentó iniciar sesión en el panel con el usuario «' . $who
                    . '», que no existe. En producción, a esa pantalla solo se llega conociendo '
                    . 'la clave de la reja de /admin.';
                $reco = 'Tu cuenta real no fue tocada (los usuarios inexistentes no mueven el '
                    . 'contador de bloqueo). Lo delicado es que llegaron al login: si tú no '
                    . 'compartiste la clave de la reja con nadie, cámbiala en el .env del servidor.';
            } else {
                $headline = 'Contraseña incorrecta con tu usuario real';
                $what = 'Alguien intentó iniciar sesión con tu usuario real «' . $who
                    . '» y una contraseña incorrecta. En producción, a esa pantalla solo se llega '
                    . 'conociendo la clave de la reja de /admin.';
                $reco = 'Ya conocen tu usuario y la clave de la reja. Si no fuiste tú tecleando '
                    . 'mal: restablece tu contraseña con el botón de abajo y cambia '
                    . 'ADMIN_ACCESS_KEY en el .env del servidor. De cualquier forma, al '
                    . 'intento fallido número ' . LOGIN_MAX_FAILED_ATTEMPTS . ' seguido la '
                    . 'cuenta se bloquea sola ' . LOGIN_LOCKOUT_MINUTES . ' minutos.';
                $cta = $resetCta;
            }
            break;

        case 'mcp_token_denied':
            $headline = 'Probaron un token de API inválido';
            $what = 'Llegó una petición a la API del panel con un token Bearer que no es el '
                . 'real. Nadie manda eso por accidente: quien lo hizo sabe que la API existe y '
                . 'cómo se autentica.';
            $reco = 'Adivinar el token real es inviable en la práctica (es aleatorio, de 160 '
                . 'bits) y cada intento queda frenado y en bitácora, así que no hay acción '
                . 'urgente. Si esto se vuelve constante, o sospechas que el token real se '
                . 'filtró, genera uno nuevo y reemplázalo en el .env del servidor y en el '
                . 'cliente autorizado — es un solo valor en cada lado.';
            break;

        case 'otp_failed':
            $headline = 'Urgente: alguien tiene tu contraseña';
            $what = 'Se acaba de fallar un código de acceso (OTP) en el segundo paso del login. '
                . 'A esa pantalla solo se llega escribiendo tu contraseña CORRECTA — quien está '
                . 'ahí, la tiene. Le falta el código, que llegó a tu correo, vence en '
                . LOGIN_OTP_TTL_MINUTES . ' minutos y admite máximo ' . LOGIN_OTP_MAX_ATTEMPTS
                . ' intentos; pero tu contraseña ya no es secreta.';
            $reco = 'Restablécela ahora mismo con el botón de abajo: eso corta su avance de '
                . 'raíz, además de cerrar dispositivos recordados y códigos pendientes. Después '
                . 'piensa de dónde pudo salir esa contraseña (¿reusada en otro sitio con fuga?, '
                . '¿guardada en un equipo ajeno?) y cambia también la clave de la reja en el .env.';
            $cta = $resetCta;
            break;

        default: // rate_limited, con el bucket diciendo qué freno fue
            $bucket = (string) ($context['bucket'] ?? '');
            $label = $bucketLabels[$bucket] ?? ('peticiones del tipo "' . $bucket . '"');
            $headline = 'Se excedió un límite de seguridad';
            $what = 'Una misma dirección IP acumuló demasiados ' . $label
                . ' en poco tiempo y quedó frenada temporalmente'
                . (isset($context['hits']) ? ' (llevaba ' . (int) $context['hits'] . ' en la ventana vigilada)' : '')
                . '. El sitio ya la está rechazando en automático.';
            $reco = 'No necesitas hacer nada urgente: el freno contiene los intentos solo, y '
                . 'adivinar un secreto bien generado a ese ritmo es inviable. Si esto se repite '
                . 'durante días o llega desde muchas IPs distintas, considera rotar el secreto '
                . 'que están golpeando — la clave de /admin o el token de la API se cambian en '
                . 'el .env del servidor en un minuto.';
    }

    $ua = parse_user_agent($meta['userAgent'] ?? '');
    $deviceSummary = $ua['browser'] . ' en ' . $ua['os'] . ' · ' . $ua['device'];
    // Mismo criterio que email_new_login_notice(): geolocate_ip() nunca lanza
    // ni retrasa perceptiblemente (timeout corto) y se omite sola en IPs
    // privadas, típico en XAMPP local.
    $location = geolocate_ip($meta['ip'] ?? '');

    $body = '<p>' . e($what) . '</p>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:14px 0; background:#0d1117; border:1px solid #21262d; border-radius:10px;">
          <tr><td style="padding:14px 18px;">
            <p style="margin:0 0 8px; color:#e6edf3; font-weight:600; font-size:14px;">' . e($deviceSummary) . '</p>
            <p style="margin:0; color:#8b949e; font-size:13px; line-height:1.7;">
              Fecha: ' . e(date('d/m/Y \a \l\a\s H:i')) . '<br>' .
              ($location ? 'Ubicación aproximada: ' . e($location) . '<br>' : '') . '
              Dirección IP: ' . e($meta['ip'] ?? 'desconocida') . '
            </p>
          </td></tr>
        </table>
        <p><strong>Qué hacer:</strong> ' . e($reco) . '</p>
        <p style="color:#6e7681; font-size:12px;">La ubicación es aproximada (se calcula a partir de la IP, no de GPS). El navegador/dispositivo sale del User-Agent que mandó quien hizo las peticiones y puede estar falseado.</p>
        <p style="color:#6e7681; font-size:12px;">Para no saturar tu bandeja, alertas idénticas (mismo tipo y misma IP) se silencian durante una hora, con un tope global de 10 alertas por hora — el detalle completo de cada intento queda siempre en la bitácora de seguridad del servidor.</p>';

    $html = render_email($headline, $body, $cta);
    return send_email($to, ($event === 'otp_failed' ? 'Alerta crítica de seguridad — ' : 'Alerta de seguridad — ') . SITE_NAME, $html);
}
