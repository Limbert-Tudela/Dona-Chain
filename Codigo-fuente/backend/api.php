<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Access-Control-Max-Age: 86400');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/services/AuditoriaService.php';
require_once __DIR__ . '/services/BlockchainSimulator.php';
require_once __DIR__ . '/services/OptimizationService.php';
require_once __DIR__ . '/models/Usuario.php';
require_once __DIR__ . '/models/Organizacion.php';
require_once __DIR__ . '/models/Campana.php';
require_once __DIR__ . '/models/Donacion.php';
require_once __DIR__ . '/models/Mensaje.php';
require_once __DIR__ . '/models/Reporte.php';
require_once __DIR__ . '/models/Notificacion.php';

function responder(bool $ok, string $mensaje = '', $data = null, int $codigo = 200): void
{
    http_response_code($codigo);
    echo json_encode(['success' => $ok, 'message' => $mensaje, 'data' => $data],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function b64url_encode(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64url_decode(string $s): string
{
    return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
}

function crearToken(array $u): string
{
    $payload = b64url_encode(json_encode(['id' => (int)$u['id'], 'rol' => $u['rol'], 'exp' => time() + TOKEN_TTL]));
    $firma = b64url_encode(hash_hmac('sha256', $payload, APP_SECRET, true));
    return "$payload.$firma";
}

function leerToken()
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!$auth && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $auth = $v;
            }
        }
    }
    if (!preg_match('/Bearer\s+([A-Za-z0-9\-_]+)\.([A-Za-z0-9\-_]+)/', $auth, $m)) {
        return null;
    }
    $esperada = b64url_encode(hash_hmac('sha256', $m[1], APP_SECRET, true));
    if (!hash_equals($esperada, $m[2])) {
        return null;
    }
    $data = json_decode(b64url_decode($m[1]), true);
    if (!$data || ($data['exp'] ?? 0) < time()) {
        return null;
    }
    return $data;
}

function requerirAuth(PDO $db, array $roles = []): array
{
    $t = leerToken();
    if (!$t) {
        responder(false, 'Sesión no válida o expirada. Inicie sesión nuevamente.', null, 401);
    }
    $stmt = $db->prepare("SELECT id, nombre, email, rol, estado, ci_verificado FROM usuarios WHERE id = ?");
    $stmt->execute([$t['id']]);
    $u = $stmt->fetch();
    if (!$u || $u['estado'] !== 'activo') {
        responder(false, 'Su cuenta no está activa.', null, 401);
    }
    if ($roles && !in_array($u['rol'], $roles, true)) {
        responder(false, 'No tiene permisos para realizar esta acción.', null, 403);
    }
    $u['id'] = (int)$u['id'];
    return $u;
}

function requerirAdmin(PDO $db): array
{
    return requerirAuth($db, ['admin', 'superadmin']);
}

function param(string $clave, $defecto = null)
{
    global $input;
    if (array_key_exists($clave, $input)) {
        return $input[$clave];
    }
    return $_GET[$clave] ?? $defecto;
}

function soloPost(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responder(false, 'Esta acción requiere el método POST.', null, 405);
    }
}

function guardarArchivo(string $campo, string $carpeta, bool $obligatorio = false)
{
    if (empty($_FILES[$campo]) || $_FILES[$campo]['error'] === UPLOAD_ERR_NO_FILE) {
        if ($obligatorio) {
            throw new Exception('Debe adjuntar el archivo solicitado.');
        }
        return null;
    }
    $f = $_FILES[$campo];
    if ($f['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Error al subir el archivo (código ' . $f['error'] . ').');
    }
    if ($f['size'] > 5 * 1024 * 1024) {
        throw new Exception('El archivo supera el tamaño máximo de 5 MB.');
    }
    $permitidos = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'];
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!isset($permitidos[$ext])) {
        throw new Exception('Formato no permitido. Use JPG, PNG, WEBP o PDF.');
    }
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($fi, $f['tmp_name']);
        finfo_close($fi);
        if (!in_array($mime, array_values($permitidos), true)) {
            throw new Exception('El contenido del archivo no corresponde a una imagen o PDF.');
        }
    }
    $dir = __DIR__ . "/uploads/$carpeta";
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $nombre = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . ".$ext";
    if (!move_uploaded_file($f['tmp_name'], "$dir/$nombre")) {
        throw new Exception('No se pudo guardar el archivo en el servidor.');
    }
    return "uploads/$carpeta/$nombre";
}

function direccionMinero(PDO $db, int $idUsuario): string
{
    $b = (new BlockchainSimulator($db))->obtenerBilletera($idUsuario);
    return $b ? $b['direccion_publica'] : 'DONA-CHAIN-NODE';
}

$raw = file_get_contents('php://input');
$json = json_decode($raw ?: '[]', true);
$input = is_array($json) ? $json : [];
if (!empty($_POST)) {
    $input = array_merge($input, $_POST);
}
$action = $_GET['action'] ?? ($input['action'] ?? '');

$db = Database::getInstance()->getConnection();
$auditoria = new AuditoriaService($db);

try {
    switch ($action) {

        case 'login':
            soloPost();
            $usuario = new Usuario($db);
            $r = $usuario->login((string)param('email', ''), (string)param('password', ''), param('codigo_2fa'));
            if (!empty($r['requiere_2fa'])) {
                responder(true, 'Ingrese el código de 6 dígitos de su aplicación autenticadora.', ['requiere_2fa' => true]);
            }
            $u = $r['usuario'];
            $auditoria->registrar($u['id'], 'LOGIN_OK', "Inicio de sesión de {$u['email']}.");
            responder(true, "Bienvenido, {$u['nombre']}.", ['token' => crearToken($u), 'usuario' => $u]);
            break;

        case 'registro':
            soloPost();
            $foto = guardarArchivo('ci_foto', 'ci');
            if ((string)param('password') !== (string)param('confirmar_password', param('password'))) {
                throw new Exception('Las contraseñas no coinciden.');
            }
            $usuario = new Usuario($db);
            $id = $usuario->registrar($input, $foto);
            $auditoria->registrar($id, 'REGISTRO', 'Nuevo usuario: ' . param('email') . ' (CI ' . param('ci') . ').');
            $u = $usuario->limpiar($usuario->obtenerPorId($id));
            responder(true, 'Cuenta creada correctamente. Se generó tu billetera digital.',
                ['token' => crearToken($u), 'usuario' => $u], 201);
            break;

        case 'perfil':
            $yo = requerirAuth($db);
            responder(true, '', (new Usuario($db))->obtenerPerfil($yo['id']));
            break;

        case 'actualizar_perfil':
            soloPost();
            $yo = requerirAuth($db);
            (new Usuario($db))->actualizarDatos($yo['id'], $input);
            $auditoria->registrar($yo['id'], 'PERFIL_ACTUALIZADO', 'Actualizó sus datos personales.');
            responder(true, 'Datos actualizados.');
            break;

        case 'subir_ci':
            soloPost();
            $yo = requerirAuth($db);
            $url = guardarArchivo('ci_foto', 'ci', true);
            (new Usuario($db))->subirCI($yo['id'], $url);
            $auditoria->registrar($yo['id'], 'CI_SUBIDO', 'Subió la foto de su CI para verificación.');
            responder(true, 'Foto del CI enviada. Un administrador la verificará pronto.', ['ci_foto_url' => $url]);
            break;

        case 'cambiar_password':
            soloPost();
            $yo = requerirAuth($db);
            (new Usuario($db))->cambiarPassword($yo['id'], (string)param('actual', ''), (string)param('nueva', ''));
            $auditoria->registrar($yo['id'], 'PASSWORD_CAMBIADO', 'Cambió su contraseña.');
            responder(true, 'Contraseña actualizada correctamente.');
            break;

        case 'generar_2fa':
            $yo = requerirAuth($db);
            responder(true, '', (new Usuario($db))->generar2FA($yo['id']));
            break;

        case 'activar_2fa':
            soloPost();
            $yo = requerirAuth($db);
            (new Usuario($db))->activar2FA($yo['id'], (string)param('secreto', ''), (string)param('codigo', ''));
            $auditoria->registrar($yo['id'], '2FA_ACTIVADO', 'Activó la autenticación de dos factores.');
            responder(true, 'Autenticación de dos factores activada.');
            break;

        case 'desactivar_2fa':
            soloPost();
            $yo = requerirAuth($db);
            (new Usuario($db))->desactivar2FA($yo['id'], (string)param('password', ''));
            $auditoria->registrar($yo['id'], '2FA_DESACTIVADO', 'Desactivó la autenticación de dos factores.');
            responder(true, 'Autenticación de dos factores desactivada.');
            break;

        case 'registrar_organizacion':
            soloPost();
            $yo = requerirAuth($db);
            if (!$yo['ci_verificado']) {
                throw new Exception('Debe tener su CI verificado para registrar una organización.');
            }
            $doc = guardarArchivo('documento', 'documentos', true);
            $id = (new Organizacion($db))->registrar($yo['id'], $input, $doc);
            $auditoria->registrar($yo['id'], 'ORGANIZACION_REGISTRADA', "Organización #$id (NIT " . param('nit') . ') en revisión.');
            responder(true, 'Organización registrada. Quedó pendiente de verificación.', ['id' => $id], 201);
            break;

        case 'mi_organizacion':
            $yo = requerirAuth($db);
            $org = (new Organizacion($db))->obtenerPorUsuario($yo['id']);
            $campanas = $org ? (new Campana($db))->listarPorOrganizacion((int)$org['id']) : [];
            responder(true, '', ['organizacion' => $org ?: null, 'campanas' => $campanas]);
            break;

        case 'verificar_organizacion':
            soloPost();
            $yo = requerirAuth($db, ['superadmin']);
            $estado = (string)param('estado', '');
            $org = (new Organizacion($db))->verificar((int)param('id'), $estado, (string)param('motivo', ''));
            $auditoria->registrar($yo['id'], 'ORGANIZACION_' . strtoupper($estado),
                "Organización \"{$org['nombre_legal']}\" (NIT {$org['nit']}) marcada como $estado.");
            responder(true, 'Organización ' . ($estado === 'aprobado' ? 'aprobada' : 'rechazada') . ' correctamente.', $org);
            break;

        case 'listar_organizaciones':
            requerirAdmin($db);
            responder(true, '', (new Organizacion($db))->listar());
            break;

        case 'listar_campanas':
            responder(true, '', (new Campana($db))->obtenerActivas([
                'id_categoria' => param('id_categoria'),
                'buscar'       => param('buscar'),
                'urgente'      => param('urgente'),
            ]));
            break;

        case 'obtener_campana':
            $c = (new Campana($db))->obtenerPorId((int)param('id'));
            if (!$c) {
                responder(false, 'Campaña no encontrada.', null, 404);
            }
            responder(true, '', $c);
            break;

        case 'categorias':
            responder(true, '', (new Campana($db))->categorias());
            break;

        case 'especies':
            responder(true, '', (new Campana($db))->especies());
            break;

        case 'estadisticas_publicas':
            $m = (new Donacion($db))->metricas();
            responder(true, '', [
                'total_recaudado'  => $m['total_recaudado'],
                'donantes_unicos'  => $m['donantes_unicos'],
                'campanas_activas' => $m['campanas_activas'],
                'total_bloques'    => $m['total_bloques'],
                'recientes'        => (new Donacion($db))->recientes(8),
            ]);
            break;

        case 'crear_campana':
            soloPost();
            $yo = requerirAuth($db, ['empresa', 'admin', 'superadmin']);
            $org = (new Organizacion($db))->obtenerPorUsuario($yo['id']);
            $idOrg = (int)param('id_organizacion', $org['id'] ?? 0);
            if (!in_array($yo['rol'], ['admin', 'superadmin'], true) && (!$org || (int)$org['id'] !== $idOrg)) {
                throw new Exception('Solo puede crear campañas para su propia organización.');
            }
            $id = (new Campana($db))->crear($idOrg, $input);
            $auditoria->registrar($yo['id'], 'CAMPANA_CREADA', "Campaña #$id: " . param('titulo'));
            responder(true, 'Campaña creada correctamente.', ['id' => $id], 201);
            break;

        case 'cambiar_estado_campana':
            soloPost();
            $yo = requerirAuth($db, ['empresa', 'admin', 'superadmin']);
            $camp = new Campana($db);
            $c = $camp->obtenerPorId((int)param('id'));
            if (!$c) {
                throw new Exception('Campaña no encontrada.');
            }
            if ($yo['rol'] === 'empresa' && (int)$c['id_usuario_representante'] !== $yo['id']) {
                throw new Exception('No puede modificar campañas de otra organización.');
            }
            if (param('estado') !== null) {
                $camp->cambiarEstado((int)$c['id'], (string)param('estado'));
            }
            if (param('es_urgente') !== null) {
                $camp->cambiarUrgencia((int)$c['id'], filter_var(param('es_urgente'), FILTER_VALIDATE_BOOLEAN));
            }
            $auditoria->registrar($yo['id'], 'CAMPANA_MODIFICADA', "Campaña #{$c['id']} actualizada.");
            responder(true, 'Campaña actualizada.');
            break;

        case 'listar_todas_campanas':
            requerirAdmin($db);
            responder(true, '', (new Campana($db))->listarTodas());
            break;

        case 'donar_qr':
            soloPost();
            $yo = requerirAuth($db);
            if (!$yo['ci_verificado']) {
                throw new Exception('Su CI aún no fue verificado. Súbalo en "Mi Perfil" para poder donar.');
            }
            $tipo = (string)param('tipo_donacion', 'efectivo');
            $comprobante = $tipo === 'efectivo' ? guardarArchivo('comprobante', 'comprobantes', true) : null;
            $r = (new Donacion($db))->registrarPendiente($yo['id'], $input, $comprobante);
            $auditoria->registrar($yo['id'], 'DONACION_REGISTRADA',
                "Donación #{$r['id']} ($tipo) pendiente de conciliación para la campaña #" . param('id_campana') . '.');
            responder(true, $tipo === 'especie'
                ? 'Donación en especie registrada. Presente el código QR al entregar los bienes.'
                : 'Donación registrada. Será confirmada cuando se verifique el comprobante.', $r, 201);
            break;

        case 'donar_crypto':
            soloPost();
            $yo = requerirAuth($db);
            if (!$yo['ci_verificado']) {
                throw new Exception('Su CI aún no fue verificado. Súbalo en "Mi Perfil" para poder donar.');
            }
            $r = (new Donacion($db))->registrarCrypto($yo['id'], (int)param('id_campana'), (float)param('monto', 0));
            $auditoria->registrar($yo['id'], 'DONACION_CRYPTO',
                "Donación crypto #{$r['id']} de {$r['monto']} DCT. TX {$r['tx_hash']}");
            foreach ($r['bloques_minados'] as $b) {
                $auditoria->registrar($yo['id'], 'BLOQUE_MINADO', "Bloque #{$b['indice']} minado (nonce {$b['nonce']}).");
            }
            responder(true, 'Donación crypto confirmada y registrada en la blockchain.', $r, 201);
            break;

        case 'mis_donaciones':
            $yo = requerirAuth($db);
            responder(true, '', (new Donacion($db))->obtenerPorUsuario($yo['id']));
            break;

        case 'listar_pendientes':
            requerirAdmin($db);
            responder(true, '', (new Donacion($db))->obtenerPendientes());
            break;

        case 'conciliar':
            soloPost();
            $yo = requerirAdmin($db);
            $ids = param('ids', []);
            if (!is_array($ids)) {
                $ids = array_filter(explode(',', (string)$ids));
            }
            $accion = (string)param('accion', 'aprobar');
            $r = (new Donacion($db))->conciliarLote($ids, $accion, $yo['id'], direccionMinero($db, $yo['id']));
            $auditoria->registrar($yo['id'], 'CONCILIACION_' . strtoupper($accion),
                "{$r['total']} donación(es) " . ($accion === 'aprobar' ? 'aprobadas' : 'rechazadas') . ': #'
                . implode(', #', array_column($r['procesadas'], 'id')));
            foreach ($r['bloques_minados'] as $b) {
                $auditoria->registrar($yo['id'], 'BLOQUE_MINADO', "Bloque #{$b['indice']} minado automáticamente (nonce {$b['nonce']}).");
            }
            responder(true, "{$r['total']} donación(es) procesada(s).", $r);
            break;

        case 'confirmar_recepcion':
            soloPost();
            $yo = requerirAdmin($db);
            $r = (new Donacion($db))->confirmarRecepcion((string)param('codigo', ''), $yo['id'], direccionMinero($db, $yo['id']));
            $auditoria->registrar($yo['id'], 'ESPECIE_RECIBIDA', 'Recepción confirmada con código ' . strtoupper((string)param('codigo')));
            responder(true, 'Recepción confirmada y registrada en la blockchain.', $r);
            break;

        case 'validar_blockchain':
            $bc = new BlockchainSimulator($db);
            $r = $bc->validarCadena();
            $t = leerToken();
            $auditoria->registrar($t['id'] ?? null, $r['valida'] ? 'CADENA_VALIDADA' : 'ALERTA_MANIPULACION', $r['mensaje']);
            if (!$r['valida']) {
                (new Notificacion($db))->crearParaRoles(['admin', 'superadmin'], '⚠ Cadena alterada', $r['mensaje']);
            }
            responder(true, $r['mensaje'], $r);
            break;

        case 'obtener_bloques':
            $bc = new BlockchainSimulator($db);
            responder(true, '', [
                'bloques'      => $bc->obtenerBloques((int)param('limite', 50), (int)param('offset', 0)),
                'pendientes'   => $bc->obtenerPendientes(),
                'estadisticas' => $bc->estadisticas(),
            ]);
            break;

        case 'obtener_transacciones_bloque':
            responder(true, '', (new BlockchainSimulator($db))->obtenerTransaccionesBloque((int)param('indice', 0)));
            break;

        case 'buscar_transaccion':
            $tx = (new BlockchainSimulator($db))->buscarTransaccion((string)param('hash', ''));
            if (!$tx) {
                responder(false, 'No se encontró ninguna transacción con ese hash.', null, 404);
            }
            responder(true, '', $tx);
            break;

        case 'minar_bloque':
            soloPost();
            $yo = requerirAdmin($db);
            $b = (new BlockchainSimulator($db))->minarBloque(direccionMinero($db, $yo['id']), true);
            if (!$b) {
                throw new Exception('No hay transacciones pendientes para minar.');
            }
            $auditoria->registrar($yo['id'], 'BLOQUE_MINADO',
                "Bloque #{$b['indice']} minado manualmente: nonce {$b['nonce']}, {$b['transacciones']} TX, {$b['tiempo_ms']} ms.");
            responder(true, "Bloque #{$b['indice']} minado con éxito.", $b);
            break;

        case 'mi_billetera':
            $yo = requerirAuth($db);
            responder(true, '', (new BlockchainSimulator($db))->obtenerBilletera($yo['id']));
            break;

        case 'crear_fondo':
            soloPost();
            $yo = requerirAdmin($db);
            $id = (new OptimizationService($db))->crearFondo((float)param('monto_total', 0), $yo['id']);
            $auditoria->registrar($yo['id'], 'FONDO_CREADO', "Fondo de reserva #$id de Bs " . param('monto_total'));
            responder(true, 'Fondo de reserva creado.', ['id' => $id], 201);
            break;

        case 'listar_fondos':
            requerirAdmin($db);
            responder(true, '', (new OptimizationService($db))->listarFondos());
            break;

        case 'simular_optimizacion':
            requerirAdmin($db);
            responder(true, 'Simulación calculada (no se guardó nada).',
                (new OptimizationService($db))->simular((float)param('monto', 0)));
            break;

        case 'ejecutar_optimizacion':
            soloPost();
            $yo = requerirAdmin($db);
            $r = (new OptimizationService($db))->ejecutar((int)param('id_fondo'), $yo['id']);
            responder(true, 'Fondo distribuido correctamente.', $r);
            break;

        case 'historial_distribuciones':
            requerirAdmin($db);
            responder(true, '', (new OptimizationService($db))->historial());
            break;

        case 'enviar_mensaje':
            soloPost();
            $yo = requerirAuth($db);
            $id = (new Mensaje($db))->enviar($yo['id'], (int)param('id_receptor'), param('id_campana'), (string)param('mensaje', ''));
            responder(true, 'Mensaje enviado.', ['id' => $id], 201);
            break;

        case 'obtener_conversacion':
            $yo = requerirAuth($db);
            responder(true, '', (new Mensaje($db))->obtenerConversacion($yo['id'], (int)param('id_otro')));
            break;

        case 'contactos':
            $yo = requerirAuth($db);
            $m = new Mensaje($db);
            responder(true, '', ['contactos' => $m->contactos($yo['id']), 'disponibles' => $m->destinatariosDisponibles($yo['id'])]);
            break;

        case 'crear_reporte':
            soloPost();
            $yo = requerirAuth($db);
            $id = (new Reporte($db))->crear($yo['id'], param('id_donacion'), (string)param('motivo', ''));
            $auditoria->registrar($yo['id'], 'REPORTE_CREADO', "Reporte #$id sobre la donación #" . (param('id_donacion') ?: '-'));
            responder(true, 'Reporte enviado. El equipo lo revisará.', ['id' => $id], 201);
            break;

        case 'mis_reportes':
            $yo = requerirAuth($db);
            responder(true, '', (new Reporte($db))->obtenerPorUsuario($yo['id']));
            break;

        case 'obtener_notificaciones':
            $yo = requerirAuth($db);
            $n = new Notificacion($db);
            responder(true, '', [
                'no_leidas'      => $n->obtenerNoLeidas($yo['id']),
                'recientes'      => $n->obtenerRecientes($yo['id'], 15),
                'total_no_leidas'=> $n->contarNoLeidas($yo['id']),
                'mensajes_no_leidos' => (new Mensaje($db))->contarNoLeidos($yo['id']),
            ]);
            break;

        case 'marcar_notificacion':
            soloPost();
            $yo = requerirAuth($db);
            $n = new Notificacion($db);
            if (param('todas')) {
                responder(true, 'Notificaciones marcadas como leídas.', ['marcadas' => $n->marcarTodas($yo['id'])]);
            }
            $n->marcarLeida((int)param('id'), $yo['id']);
            responder(true, 'Notificación marcada como leída.');
            break;

        case 'metricas':
            requerirAdmin($db);
            $m = (new Donacion($db))->metricas();
            $m['blockchain'] = (new BlockchainSimulator($db))->estadisticas();
            responder(true, '', $m);
            break;

        case 'listar_usuarios':
            requerirAdmin($db);
            responder(true, '', (new Usuario($db))->listar([
                'rol' => param('rol'), 'estado' => param('estado'), 'buscar' => param('buscar'),
            ]));
            break;

        case 'cambiar_estado_usuario':
            soloPost();
            $yo = requerirAdmin($db);
            if ((int)param('id') === $yo['id']) {
                throw new Exception('No puede cambiar el estado de su propia cuenta.');
            }
            $estado = (string)param('estado');
            (new Usuario($db))->cambiarEstado((int)param('id'), $estado);
            $auditoria->registrar($yo['id'], 'USUARIO_' . strtoupper($estado), 'Usuario #' . param('id') . " marcado como $estado.");
            responder(true, "Usuario $estado.");
            break;

        case 'desbloquear_usuario':
            soloPost();
            $yo = requerirAdmin($db);
            (new Usuario($db))->desbloquear((int)param('id'));
            $auditoria->registrar($yo['id'], 'USUARIO_DESBLOQUEADO', 'Usuario #' . param('id') . ' desbloqueado.');
            responder(true, 'Usuario desbloqueado.');
            break;

        case 'listar_reportes':
            requerirAdmin($db);
            $rep = new Reporte($db);
            responder(true, '', param('todos') ? $rep->obtenerTodos() : $rep->obtenerAbiertos());
            break;

        case 'revisar_reporte':
            soloPost();
            $yo = requerirAdmin($db);
            (new Reporte($db))->marcarRevisado((int)param('id'), (string)param('respuesta', ''));
            $auditoria->registrar($yo['id'], 'REPORTE_REVISADO', 'Reporte #' . param('id') . ' revisado.');
            responder(true, 'Reporte marcado como revisado.');
            break;

        case 'crear_categoria':
            soloPost();
            $yo = requerirAdmin($db);
            $id = (new Campana($db))->crearCategoria((string)param('nombre', ''), (string)param('icono', ''), (string)param('descripcion', ''));
            $auditoria->registrar($yo['id'], 'CATEGORIA_CREADA', 'Categoría: ' . param('nombre'));
            responder(true, 'Categoría creada.', ['id' => $id], 201);
            break;

        case 'crear_especie':
            soloPost();
            $yo = requerirAdmin($db);
            $id = (new Campana($db))->crearEspecie((string)param('nombre', ''), (string)param('unidad_medida', ''));
            $auditoria->registrar($yo['id'], 'ESPECIE_CREADA', 'Especie: ' . param('nombre'));
            responder(true, 'Especie creada.', ['id' => $id], 201);
            break;

        case 'auditoria':
            requerirAdmin($db);
            responder(true, '', [
                'registros' => $auditoria->listar([
                    'accion' => param('accion'), 'id_usuario' => param('id_usuario'),
                    'desde' => param('desde'), 'hasta' => param('hasta'),
                    'buscar' => param('buscar'), 'limite' => param('limite', 200),
                ]),
                'acciones' => $auditoria->accionesDistintas(),
            ]);
            break;

        case 'pendientes_verificacion':
            requerirAuth($db, ['superadmin']);
            responder(true, '', [
                'usuarios'       => (new Usuario($db))->pendientesKYC(),
                'organizaciones' => (new Organizacion($db))->listarPendientes(),
            ]);
            break;

        case 'verificar_ci':
            soloPost();
            $yo = requerirAuth($db, ['superadmin']);
            $aprobado = filter_var(param('aprobado'), FILTER_VALIDATE_BOOLEAN);
            (new Usuario($db))->verificarCI((int)param('id'), $aprobado, (string)param('motivo', ''));
            $auditoria->registrar($yo['id'], $aprobado ? 'CI_APROBADO' : 'CI_RECHAZADO', 'CI del usuario #' . param('id'));
            responder(true, $aprobado ? 'CI verificado correctamente.' : 'CI rechazado.');
            break;

        case 'cambiar_rol':
            soloPost();
            $yo = requerirAuth($db, ['superadmin']);
            if ((int)param('id') === $yo['id']) {
                throw new Exception('No puede cambiar su propio rol.');
            }
            (new Usuario($db))->cambiarRol((int)param('id'), (string)param('rol'));
            $auditoria->registrar($yo['id'], 'ROL_CAMBIADO', 'Usuario #' . param('id') . ' ahora es ' . param('rol'));
            responder(true, 'Rol actualizado.');
            break;

        case 'ping':
            responder(true, 'DONA-CHAIN API funcionando', ['version' => '2.0', 'hora' => date('Y-m-d H:i:s')]);
            break;

        default:
            responder(false, $action === '' ? 'Debe indicar una acción (?action=...).' : "Acción desconocida: $action", null, 404);
    }
} catch (PDOException $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    responder(false, 'Error de base de datos: ' . $e->getMessage(), null, 500);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    responder(false, $e->getMessage(), null, 400);
}