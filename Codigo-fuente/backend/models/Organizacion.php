<?php
require_once __DIR__ . '/Notificacion.php';

class Organizacion
{
    const TIPOS = ['ONG', 'Fundacion', 'Empresa'];

    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function registrar(int $idUsuario, array $d, $documentoUrl = null): int
    {
        $nombre = trim($d['nombre_legal'] ?? '');
        $nit    = preg_replace('/\s+/', '', $d['nit'] ?? '');
        $tipo   = $d['tipo'] ?? '';

        if (mb_strlen($nombre) < 3) {
            throw new Exception('El nombre legal es obligatorio.');
        }
        if (!preg_match('/^[0-9]{7,20}$/', $nit)) {
            throw new Exception('El NIT debe contener solo números (7 a 20 dígitos).');
        }
        if (!in_array($tipo, self::TIPOS, true)) {
            throw new Exception('Tipo de organización no válido.');
        }
        if (!$documentoUrl) {
            throw new Exception('Debe adjuntar el documento legal (NIT / personería jurídica).');
        }

        $stmt = $this->db->prepare("SELECT id FROM organizaciones WHERE nit = ?");
        $stmt->execute([$nit]);
        if ($stmt->fetch()) {
            throw new Exception('Ya existe una organización registrada con ese NIT.');
        }

        $stmt = $this->db->prepare(
            "SELECT id FROM organizaciones WHERE id_usuario_representante = ? AND estado_verificacion IN ('pendiente','aprobado')"
        );
        $stmt->execute([$idUsuario]);
        if ($stmt->fetch()) {
            throw new Exception('Usted ya representa una organización registrada o en revisión.');
        }

        $stmt = $this->db->prepare(
            "INSERT INTO organizaciones (id_usuario_representante, nombre_legal, nit, tipo, estado_verificacion, documento_url)
             VALUES (?, ?, ?, ?, 'pendiente', ?)"
        );
        $stmt->execute([$idUsuario, $nombre, $nit, $tipo, $documentoUrl]);
        $id = (int)$this->db->lastInsertId();

        (new Notificacion($this->db))->crearParaRoles(['superadmin'], 'Nueva organización por verificar',
            "\"$nombre\" (NIT $nit) solicitó verificación.");
        return $id;
    }

    public function verificar(int $id, string $estado, string $motivo = ''): array
    {
        if (!in_array($estado, ['aprobado', 'rechazado'], true)) {
            throw new Exception('Estado de verificación no válido.');
        }
        $org = $this->obtenerPorId($id);
        if (!$org) {
            throw new Exception('Organización no encontrada.');
        }

        $this->db->prepare("UPDATE organizaciones SET estado_verificacion = ? WHERE id = ?")->execute([$estado, $id]);

        $notif = new Notificacion($this->db);
        if ($estado === 'aprobado') {
            $this->db->prepare("UPDATE usuarios SET rol = 'empresa' WHERE id = ? AND rol = 'donante'")
                     ->execute([$org['id_usuario_representante']]);
            $notif->crear((int)$org['id_usuario_representante'], 'Organización aprobada ✔',
                "\"{$org['nombre_legal']}\" fue verificada. Ya puedes crear campañas desde Mi Perfil.");
        } else {
            $notif->crear((int)$org['id_usuario_representante'], 'Organización rechazada',
                "\"{$org['nombre_legal']}\" no fue aprobada" . ($motivo ? ": $motivo" : '.'));
        }
        $org['estado_verificacion'] = $estado;
        return $org;
    }

    public function obtenerPorId(int $id)
    {
        $stmt = $this->db->prepare("SELECT * FROM organizaciones WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    public function obtenerPorUsuario(int $idUsuario)
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM organizaciones WHERE id_usuario_representante = ? ORDER BY (estado_verificacion='aprobado') DESC, id DESC LIMIT 1"
        );
        $stmt->execute([$idUsuario]);
        return $stmt->fetch();
    }

    public function listarPendientes(): array
    {
        return $this->db->query(
            "SELECT o.*, u.nombre AS representante, u.email, u.ci, u.ci_verificado
             FROM organizaciones o JOIN usuarios u ON u.id = o.id_usuario_representante
             WHERE o.estado_verificacion = 'pendiente' ORDER BY o.id ASC"
        )->fetchAll();
    }

    public function listar(): array
    {
        return $this->db->query(
            "SELECT o.*, u.nombre AS representante, u.email,
                    (SELECT COUNT(*) FROM campanas c WHERE c.id_organizacion = o.id) AS num_campanas
             FROM organizaciones o JOIN usuarios u ON u.id = o.id_usuario_representante
             ORDER BY o.id DESC"
        )->fetchAll();
    }
}