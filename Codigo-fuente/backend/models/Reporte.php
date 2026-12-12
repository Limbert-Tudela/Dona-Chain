<?php
require_once __DIR__ . '/Notificacion.php';

class Reporte
{
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function crear(int $idUsuario, $idDonacion, string $motivo): int
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 10) {
            throw new Exception('Describa el motivo del reporte (mínimo 10 caracteres).');
        }

        if ($idDonacion) {
            $stmt = $this->db->prepare("SELECT id FROM donaciones WHERE id = ?");
            $stmt->execute([(int)$idDonacion]);
            if (!$stmt->fetch()) {
                throw new Exception('La donación indicada no existe.');
            }
            $stmt = $this->db->prepare("SELECT 1 FROM reportes WHERE id_usuario = ? AND id_donacion = ? AND estado = 'abierto'");
            $stmt->execute([$idUsuario, (int)$idDonacion]);
            if ($stmt->fetch()) {
                throw new Exception('Ya tiene un reporte abierto sobre esta donación.');
            }
        }

        $stmt = $this->db->prepare("INSERT INTO reportes (id_usuario, id_donacion, motivo, estado) VALUES (?, ?, ?, 'abierto')");
        $stmt->execute([$idUsuario, $idDonacion ? (int)$idDonacion : null, $motivo]);
        $id = (int)$this->db->lastInsertId();

        (new Notificacion($this->db))->crearParaRoles(['admin', 'superadmin'], 'Nuevo reporte #' . $id,
            mb_substr($motivo, 0, 100));
        return $id;
    }

    public function obtenerAbiertos(): array
    {
        return $this->listar("r.estado = 'abierto'");
    }

    public function obtenerTodos(): array
    {
        return $this->listar('1=1');
    }

    private function listar(string $where): array
    {
        return $this->db->query(
            "SELECT r.*, u.nombre AS usuario, u.email,
                    d.tipo_donacion, d.monto, d.estado AS estado_donacion, d.tx_hash, c.titulo AS campana
             FROM reportes r
             LEFT JOIN usuarios u ON u.id = r.id_usuario
             LEFT JOIN donaciones d ON d.id = r.id_donacion
             LEFT JOIN campanas c ON c.id = d.id_campana
             WHERE $where ORDER BY r.estado = 'abierto' DESC, r.id DESC"
        )->fetchAll();
    }

    public function marcarRevisado(int $id, string $respuesta = ''): void
    {
        $stmt = $this->db->prepare("SELECT * FROM reportes WHERE id = ?");
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        if (!$r) {
            throw new Exception('Reporte no encontrado.');
        }
        $this->db->prepare("UPDATE reportes SET estado = 'revisado' WHERE id = ?")->execute([$id]);
        if ($r['id_usuario']) {
            (new Notificacion($this->db))->crear((int)$r['id_usuario'], "Reporte #$id revisado",
                $respuesta !== '' ? $respuesta : 'El equipo de DONA-CHAIN revisó tu reporte. ¡Gracias por ayudarnos!');
        }
    }

    public function obtenerPorUsuario(int $idUsuario): array
    {
        $stmt = $this->db->prepare("SELECT * FROM reportes WHERE id_usuario = ? ORDER BY id DESC");
        $stmt->execute([$idUsuario]);
        return $stmt->fetchAll();
    }
}