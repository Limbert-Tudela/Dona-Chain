<?php
require_once __DIR__ . '/../services/BlockchainSimulator.php';
require_once __DIR__ . '/../services/AuditoriaService.php';
require_once __DIR__ . '/Notificacion.php';

class Usuario
{
    const MAX_INTENTOS = 3;
    const MINUTOS_BLOQUEO = 15;
    const ROLES = ['donante', 'admin', 'superadmin', 'empresa'];

    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function registrar(array $d, $ciFotoUrl = null): int
    {
        $nombre   = trim($d['nombre'] ?? '');
        $email    = strtolower(trim($d['email'] ?? ''));
        $password = (string)($d['password'] ?? '');
        $telefono = trim($d['telefono'] ?? '');
        $ci       = strtoupper(trim($d['ci'] ?? ''));

        if (mb_strlen($nombre) < 3) {
            throw new Exception('El nombre debe tener al menos 3 caracteres.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('El correo electrónico no es válido.');
        }
        if (strlen($password) < 6) {
            throw new Exception('La contraseña debe tener al menos 6 caracteres.');
        }
        if (!preg_match('/^[0-9]{5,10}(-?[0-9A-Z]{1,3})?( ?[A-Z]{2})?$/', $ci)) {
            throw new Exception('El CI no tiene un formato válido (ej: 1234567 LP).');
        }
        if ($telefono !== '' && !preg_match('/^[0-9+ ]{7,20}$/', $telefono)) {
            throw new Exception('El teléfono no es válido.');
        }

        $stmt = $this->db->prepare("SELECT email, ci FROM usuarios WHERE email = ? OR ci = ?");
        $stmt->execute([$email, $ci]);
        if ($fila = $stmt->fetch()) {
            throw new Exception($fila['email'] === $email
                ? 'Ya existe una cuenta con ese correo electrónico.'
                : 'Ya existe una cuenta registrada con ese número de CI.');
        }

        $this->db->beginTransaction();
        try {
            $hash = password_hash($password, PASSWORD_BCRYPT);
            $stmt = $this->db->prepare(
                "INSERT INTO usuarios (nombre, email, password_hash, telefono, ci, ci_foto_url, ci_verificado, rol, estado)
                 VALUES (?, ?, ?, ?, ?, ?, FALSE, 'donante', 'activo')"
            );
            $stmt->execute([$nombre, $email, $hash, $telefono ?: null, $ci, $ciFotoUrl]);
            $id = (int)$this->db->lastInsertId();

            (new BlockchainSimulator($this->db))->generarBilletera($id, $email);

            (new Notificacion($this->db))->crear(
                $id,
                '¡Bienvenido a DONA-CHAIN!',
                $ciFotoUrl
                    ? 'Tu cuenta fue creada. Un administrador verificará tu CI en breve.'
                    : 'Tu cuenta fue creada. Sube la foto de tu CI en "Mi Perfil" para poder donar.'
            );

            $this->db->commit();
            return $id;
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function login(string $email, string $password, $codigo2fa = null): array
    {
        $email = strtolower(trim($email));
        $stmt = $this->db->prepare("SELECT * FROM usuarios WHERE email = ?");
        $stmt->execute([$email]);
        $u = $stmt->fetch();

        if (!$u) {
            throw new Exception('Credenciales incorrectas.');
        }

        if ($u['bloqueado_hasta'] && strtotime($u['bloqueado_hasta']) > time()) {
            $min = (int)ceil((strtotime($u['bloqueado_hasta']) - time()) / 60);
            throw new Exception("Cuenta bloqueada por intentos fallidos. Intente de nuevo en $min minuto(s).");
        }

        if ($u['estado'] === 'suspendido') {
            throw new Exception('Su cuenta está suspendida. Contacte al administrador.');
        }

        if (!password_verify($password, $u['password_hash'])) {
            $this->registrarIntentoFallido($u);
        }

        if (!empty($u['2fa_secret'])) {
            if ($codigo2fa === null || $codigo2fa === '') {
                return ['requiere_2fa' => true];
            }
            if (!self::verificarTOTP($u['2fa_secret'], (string)$codigo2fa)) {
                $this->registrarIntentoFallido($u, 'Código 2FA incorrecto.');
            }
        }

        $this->db->prepare("UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id = ?")
                 ->execute([$u['id']]);

        return ['ok' => true, 'usuario' => $this->limpiar($u)];
    }

    private function registrarIntentoFallido(array $u, string $msg = 'Credenciales incorrectas.'): void
    {
        $intentos = (int)$u['intentos_fallidos'] + 1;

        if ($intentos >= self::MAX_INTENTOS) {
            $hasta = date('Y-m-d H:i:s', time() + self::MINUTOS_BLOQUEO * 60);
            $this->db->prepare("UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = ? WHERE id = ?")
                     ->execute([$hasta, $u['id']]);
            (new AuditoriaService($this->db))->registrar((int)$u['id'], 'CUENTA_BLOQUEADA',
                'Cuenta bloqueada ' . self::MINUTOS_BLOQUEO . ' min tras ' . self::MAX_INTENTOS . ' intentos fallidos.');
            throw new Exception('Demasiados intentos fallidos. Su cuenta fue bloqueada por ' . self::MINUTOS_BLOQUEO . ' minutos.');
        }

        $this->db->prepare("UPDATE usuarios SET intentos_fallidos = ? WHERE id = ?")->execute([$intentos, $u['id']]);
        (new AuditoriaService($this->db))->registrar((int)$u['id'], 'LOGIN_FALLIDO', "Intento fallido $intentos de " . self::MAX_INTENTOS . '.');
        $restantes = self::MAX_INTENTOS - $intentos;
        throw new Exception("$msg Le quedan $restantes intento(s) antes del bloqueo.");
    }

    public function limpiar(array $u): array
    {
        unset($u['password_hash'], $u['2fa_secret']);
        $u['id'] = (int)$u['id'];
        $u['ci_verificado'] = (bool)$u['ci_verificado'];
        return $u;
    }

    public function obtenerPorId(int $id)
    {
        $stmt = $this->db->prepare("SELECT * FROM usuarios WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    public function obtenerPerfil(int $id): array
    {
        $u = $this->obtenerPorId($id);
        if (!$u) {
            throw new Exception('Usuario no encontrado.');
        }
        $tiene2fa = !empty($u['2fa_secret']);
        $perfil = $this->limpiar($u);
        $perfil['tiene_2fa'] = $tiene2fa;
        $perfil['billetera'] = (new BlockchainSimulator($this->db))->obtenerBilletera($id);

        $stmt = $this->db->prepare("SELECT * FROM organizaciones WHERE id_usuario_representante = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$id]);
        $perfil['organizacion'] = $stmt->fetch() ?: null;

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS total_donaciones,
                    COALESCE(SUM(CASE WHEN estado='completado' THEN monto END),0) AS total_donado,
                    COUNT(DISTINCT id_campana) AS campanas_apoyadas
             FROM donaciones WHERE id_usuario = ?"
        );
        $stmt->execute([$id]);
        $perfil['estadisticas'] = $stmt->fetch();
        return $perfil;
    }

    public function listar(array $f = []): array
    {
        $where = [];
        $p = [];
        if (!empty($f['rol']) && in_array($f['rol'], self::ROLES, true)) {
            $where[] = 'u.rol = :rol';
            $p[':rol'] = $f['rol'];
        }
        if (!empty($f['estado'])) {
            $where[] = 'u.estado = :estado';
            $p[':estado'] = $f['estado'];
        }
        if (!empty($f['buscar'])) {
            $where[] = '(u.nombre LIKE :b1 OR u.email LIKE :b2 OR u.ci LIKE :b3)';
            $p[':b1'] = $p[':b2'] = $p[':b3'] = '%' . $f['buscar'] . '%';
        }
        $sql = "SELECT u.id, u.nombre, u.email, u.telefono, u.ci, u.ci_foto_url, u.ci_verificado, u.rol, u.estado,
                       u.intentos_fallidos, u.bloqueado_hasta, u.fecha_registro,
                       (u.`2fa_secret` IS NOT NULL) AS tiene_2fa, b.direccion_publica, b.saldo
                FROM usuarios u LEFT JOIN billeteras b ON b.id_usuario = u.id"
             . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
             . " ORDER BY u.id DESC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($p);
        return $stmt->fetchAll();
    }

    public function subirCI(int $id, string $url): void
    {
        $this->db->prepare("UPDATE usuarios SET ci_foto_url = ?, ci_verificado = FALSE WHERE id = ?")->execute([$url, $id]);
        (new Notificacion($this->db))->crearParaRoles(['superadmin'], 'Nuevo CI por verificar',
            "El usuario #$id subió la foto de su CI.");
    }

    public function pendientesKYC(): array
    {
        return $this->db->query(
            "SELECT id, nombre, email, ci, telefono, ci_foto_url, fecha_registro
             FROM usuarios WHERE ci_verificado = FALSE AND ci_foto_url IS NOT NULL
             ORDER BY id ASC"
        )->fetchAll();
    }

    public function verificarCI(int $id, bool $aprobado, string $motivo = ''): void
    {
        $u = $this->obtenerPorId($id);
        if (!$u) {
            throw new Exception('Usuario no encontrado.');
        }
        $notif = new Notificacion($this->db);
        if ($aprobado) {
            $this->db->prepare("UPDATE usuarios SET ci_verificado = TRUE WHERE id = ?")->execute([$id]);
            $notif->crear($id, 'Identidad verificada ✔', 'Tu CI fue verificado. Ya puedes realizar donaciones.');
        } else {
            $this->db->prepare("UPDATE usuarios SET ci_verificado = FALSE, ci_foto_url = NULL WHERE id = ?")->execute([$id]);
            $notif->crear($id, 'CI rechazado', 'Tu CI no pudo ser verificado' . ($motivo ? ": $motivo" : '.') . ' Vuelve a subir una foto legible.');
        }
    }

    public function cambiarEstado(int $id, string $estado): void
    {
        if (!in_array($estado, ['activo', 'suspendido'], true)) {
            throw new Exception('Estado no válido.');
        }
        $u = $this->obtenerPorId($id);
        if (!$u) {
            throw new Exception('Usuario no encontrado.');
        }
        if ($u['rol'] === 'superadmin') {
            throw new Exception('No se puede suspender a un SuperAdmin.');
        }
        $this->db->prepare("UPDATE usuarios SET estado = ?, intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id = ?")
                 ->execute([$estado, $id]);
    }

    public function cambiarRol(int $id, string $rol): void
    {
        if (!in_array($rol, self::ROLES, true)) {
            throw new Exception('Rol no válido.');
        }
        $this->db->prepare("UPDATE usuarios SET rol = ? WHERE id = ?")->execute([$rol, $id]);
        (new Notificacion($this->db))->crear($id, 'Tu rol cambió', "Ahora tienes el rol: $rol.");
    }

    public function desbloquear(int $id): void
    {
        $this->db->prepare("UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id = ?")->execute([$id]);
    }

    public function cambiarPassword(int $id, string $actual, string $nueva): void
    {
        $u = $this->obtenerPorId($id);
        if (!$u || !password_verify($actual, $u['password_hash'])) {
            throw new Exception('La contraseña actual es incorrecta.');
        }
        if (strlen($nueva) < 6) {
            throw new Exception('La nueva contraseña debe tener al menos 6 caracteres.');
        }
        $this->db->prepare("UPDATE usuarios SET password_hash = ? WHERE id = ?")
                 ->execute([password_hash($nueva, PASSWORD_BCRYPT), $id]);
    }

    public function actualizarDatos(int $id, array $d): void
    {
        $nombre = trim($d['nombre'] ?? '');
        $tel = trim($d['telefono'] ?? '');
        if (mb_strlen($nombre) < 3) {
            throw new Exception('El nombre debe tener al menos 3 caracteres.');
        }
        $this->db->prepare("UPDATE usuarios SET nombre = ?, telefono = ? WHERE id = ?")->execute([$nombre, $tel ?: null, $id]);
    }

    public function generar2FA(int $id): array
    {
        $u = $this->obtenerPorId($id);
        $secreto = self::generarSecreto();
        $label = rawurlencode('DONA-CHAIN:' . $u['email']);
        return [
            'secreto'     => $secreto,
            'otpauth_url' => "otpauth://totp/$label?secret=$secreto&issuer=DONA-CHAIN&digits=6&period=30",
        ];
    }

    public function activar2FA(int $id, string $secreto, string $codigo): void
    {
        if (!preg_match('/^[A-Z2-7]{16,64}$/', $secreto)) {
            throw new Exception('Secreto 2FA inválido.');
        }
        if (!self::verificarTOTP($secreto, $codigo)) {
            throw new Exception('El código ingresado no es correcto. Revise la hora de su teléfono.');
        }
        $this->db->prepare("UPDATE usuarios SET `2fa_secret` = ? WHERE id = ?")->execute([$secreto, $id]);
    }

    public function desactivar2FA(int $id, string $password): void
    {
        $u = $this->obtenerPorId($id);
        if (!password_verify($password, $u['password_hash'])) {
            throw new Exception('Contraseña incorrecta.');
        }
        $this->db->prepare("UPDATE usuarios SET `2fa_secret` = NULL WHERE id = ?")->execute([$id]);
    }

    public static function generarSecreto(int $longitud = 32): string
    {
        $alfabeto = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $s = '';
        for ($i = 0; $i < $longitud; $i++) {
            $s .= $alfabeto[random_int(0, 31)];
        }
        return $s;
    }

    private static function base32Decode(string $b32): string
    {
        $alfabeto = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $b32));
        $bits = '';
        foreach (str_split($b32) as $c) {
            $bits .= str_pad(decbin(strpos($alfabeto, $c)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    public static function calcularTOTP(string $secreto, $tiempo = null): string
    {
        $contador = intdiv($tiempo ?? time(), 30);
        $bin = pack('N*', 0) . pack('N*', $contador);
        $hmac = hash_hmac('sha1', $bin, self::base32Decode($secreto), true);
        $offset = ord($hmac[19]) & 0x0F;
        $num = ((ord($hmac[$offset]) & 0x7F) << 24) | (ord($hmac[$offset + 1]) << 16)
             | (ord($hmac[$offset + 2]) << 8) | ord($hmac[$offset + 3]);
        return str_pad((string)($num % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function verificarTOTP(string $secreto, string $codigo): bool
    {
        $codigo = preg_replace('/\D/', '', $codigo);
        if (strlen($codigo) !== 6) {
            return false;
        }
        for ($i = -1; $i <= 1; $i++) {
            if (hash_equals(self::calcularTOTP($secreto, time() + $i * 30), $codigo)) {
                return true;
            }
        }
        return false;
    }
}