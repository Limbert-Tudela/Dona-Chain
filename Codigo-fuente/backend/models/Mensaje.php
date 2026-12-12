<?php
require_once __DIR__ . '/Notificacion.php';

class Mensaje
{
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function enviar(int $idEmisor, int $idReceptor, $idCampana, string $texto): int
    {
        $texto = trim($texto);
        if ($texto === '') {
            throw new Exception('El mensaje no puede estar vacío.');
        }
        if (mb_strlen($texto) > 2000) {
            throw new Exception('El mensaje es demasiado largo (máx. 2000 caracteres).');
        }
        if ($idEmisor === $idReceptor) {
            throw new Exception('No puede enviarse mensajes a sí mismo.');
        }

        $stmt = $this->db->prepare("SELECT id, nombre, estado FROM usuarios WHERE id = ?");
        $stmt->execute([$idReceptor]);
        $receptor = $stmt->fetch();
        if (!$receptor || $receptor['estado'] !== 'activo') {
            throw new Exception('El destinatario no existe o no está activo.');
        }

        $stmt = $this->db->prepare(
            "INSERT INTO mensajes (id_emisor, id_receptor, id_campana, mensaje) VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$idEmisor, $idReceptor, $idCampana ? (int)$idCampana : null, $texto]);
        $id = (int)$this->db->lastInsertId();

        $emisor = $this->db->prepare("SELECT nombre FROM usuarios WHERE id = ?");
        $emisor->execute([$idEmisor]);
        (new Notificacion($this->db))->crear($idReceptor, 'Nuevo mensaje',
            $emisor->fetchColumn() . ': ' . mb_substr($texto, 0, 80));
        return $id;
    }

    public function obtenerConversacion(int $idUsuario, int $idOtro): array
    {
        $this->db->prepare("UPDATE mensajes SET leido = TRUE WHERE id_emisor = ? AND id_receptor = ? AND leido = FALSE")
                 ->execute([$idOtro, $idUsuario]);

        $stmt = $this->db->prepare(
            "SELECT m.*, c.titulo AS campana, ue.nombre AS emisor
             FROM mensajes m
             JOIN usuarios ue ON ue.id = m.id_emisor
             LEFT JOIN campanas c ON c.id = m.id_campana
             WHERE (m.id_emisor = :a AND m.id_receptor = :b) OR (m.id_emisor = :b2 AND m.id_receptor = :a2)
             ORDER BY m.id ASC LIMIT 500"
        );
        $stmt->execute([':a' => $idUsuario, ':b' => $idOtro, ':b2' => $idOtro, ':a2' => $idUsuario]);
        return $stmt->fetchAll();
    }

    public function contactos(int $idUsuario): array
    {
        $stmt = $this->db->prepare(
            "SELECT u.id, u.nombre, u.rol,
                    (SELECT o.nombre_legal FROM organizaciones o WHERE o.id_usuario_representante = u.id
                       AND o.estado_verificacion = 'aprobado' LIMIT 1) AS organizacion,
                    (SELECT COUNT(*) FROM mensajes m2 WHERE m2.id_emisor = u.id AND m2.id_receptor = :u1 AND m2.leido = FALSE) AS no_leidos,
                    (SELECT m3.mensaje FROM mensajes m3
                      WHERE (m3.id_emisor = u.id AND m3.id_receptor = :u2) OR (m3.id_emisor = :u3 AND m3.id_receptor = u.id)
                      ORDER BY m3.id DESC LIMIT 1) AS ultimo_mensaje,
                    (SELECT MAX(m4.fecha) FROM mensajes m4
                      WHERE (m4.id_emisor = u.id AND m4.id_receptor = :u4) OR (m4.id_emisor = :u5 AND m4.id_receptor = u.id)) AS ultima_fecha
             FROM usuarios u
             WHERE u.id IN (SELECT id_receptor FROM mensajes WHERE id_emisor = :u6
                            UNION SELECT id_emisor FROM mensajes WHERE id_receptor = :u7)
             ORDER BY ultima_fecha DESC"
        );
        $p = [];
        for ($i = 1; $i <= 7; $i++) {
            $p[":u$i"] = $idUsuario;
        }
        $stmt->execute($p);
        return $stmt->fetchAll();
    }

    public function destinatariosDisponibles(int $idUsuario): array
    {
        $stmt = $this->db->prepare(
            "SELECT u.id, u.nombre, o.nombre_legal AS organizacion
             FROM organizaciones o JOIN usuarios u ON u.id = o.id_usuario_representante
             WHERE o.estado_verificacion = 'aprobado' AND u.id <> ? AND u.estado = 'activo'
             ORDER BY o.nombre_legal"
        );
        $stmt->execute([$idUsuario]);
        return $stmt->fetchAll();
    }

    public function contarNoLeidos(int $idUsuario): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM mensajes WHERE id_receptor = ? AND leido = FALSE");
        $stmt->execute([$idUsuario]);
        return (int)$stmt->fetchColumn();
    }
}