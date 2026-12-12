<?php
class Notificacion
{
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function crear(int $idUsuario, string $titulo, string $mensaje): int
    {
        $stmt = $this->db->prepare("INSERT INTO notificaciones (id_usuario, titulo, mensaje) VALUES (?, ?, ?)");
        $stmt->execute([$idUsuario, mb_substr($titulo, 0, 100), $mensaje]);
        return (int)$this->db->lastInsertId();
    }

    public function crearParaRoles(array $roles, string $titulo, string $mensaje): int
    {
        $marcas = implode(',', array_fill(0, count($roles), '?'));
        $stmt = $this->db->prepare("SELECT id FROM usuarios WHERE rol IN ($marcas) AND estado = 'activo'");
        $stmt->execute($roles);
        $n = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->crear((int)$id, $titulo, $mensaje);
            $n++;
        }
        return $n;
    }

    public function obtenerNoLeidas(int $idUsuario): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM notificaciones WHERE id_usuario = ? AND leida = FALSE ORDER BY id DESC LIMIT 50"
        );
        $stmt->execute([$idUsuario]);
        return $stmt->fetchAll();
    }

    public function obtenerRecientes(int $idUsuario, int $limite = 15): array
    {
        $limite = max(1, min(100, $limite));
        $stmt = $this->db->prepare(
            "SELECT * FROM notificaciones WHERE id_usuario = ? ORDER BY id DESC LIMIT $limite"
        );
        $stmt->execute([$idUsuario]);
        return $stmt->fetchAll();
    }

    public function contarNoLeidas(int $idUsuario): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM notificaciones WHERE id_usuario = ? AND leida = FALSE");
        $stmt->execute([$idUsuario]);
        return (int)$stmt->fetchColumn();
    }

    public function marcarLeida(int $idNotificacion, int $idUsuario): bool
    {
        $stmt = $this->db->prepare("UPDATE notificaciones SET leida = TRUE WHERE id = ? AND id_usuario = ?");
        $stmt->execute([$idNotificacion, $idUsuario]);
        return $stmt->rowCount() > 0;
    }

    public function marcarTodas(int $idUsuario): int
    {
        $stmt = $this->db->prepare("UPDATE notificaciones SET leida = TRUE WHERE id_usuario = ? AND leida = FALSE");
        $stmt->execute([$idUsuario]);
        return $stmt->rowCount();
    }
}