<?php
class Campana
{
    const ESTADOS = ['borrador', 'activa', 'finalizada'];

    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function crear(int $idOrganizacion, array $d): int
    {
        $stmt = $this->db->prepare("SELECT estado_verificacion FROM organizaciones WHERE id = ?");
        $stmt->execute([$idOrganizacion]);
        $estadoOrg = $stmt->fetchColumn();
        if ($estadoOrg !== 'aprobado') {
            throw new Exception('Solo las organizaciones verificadas pueden crear campañas.');
        }

        $titulo = trim($d['titulo'] ?? '');
        $meta   = (float)($d['meta_fondos'] ?? 0);
        $estado = in_array($d['estado'] ?? 'activa', self::ESTADOS, true) ? ($d['estado'] ?? 'activa') : 'activa';
        $cierre = trim($d['fecha_cierre'] ?? '');

        if (mb_strlen($titulo) < 5) {
            throw new Exception('El título debe tener al menos 5 caracteres.');
        }
        if ($meta <= 0) {
            throw new Exception('La meta de fondos debe ser mayor a 0.');
        }
        if ($cierre !== '') {
            $ts = strtotime($cierre);
            if (!$ts || $ts < time()) {
                throw new Exception('La fecha de cierre debe ser futura.');
            }
            $cierre = date('Y-m-d 23:59:59', $ts);
        }

        $stmt = $this->db->prepare(
            "INSERT INTO campanas (id_organizacion, id_categoria, titulo, descripcion, meta_fondos, meta_especies,
                                   fondos_recaudados, estado, fecha_cierre, es_urgente)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)"
        );
        $stmt->execute([
            $idOrganizacion,
            !empty($d['id_categoria']) ? (int)$d['id_categoria'] : null,
            $titulo,
            trim($d['descripcion'] ?? ''),
            $meta,
            trim($d['meta_especies'] ?? '') ?: null,
            $estado,
            $cierre ?: null,
            !empty($d['es_urgente']) && $d['es_urgente'] !== 'false' ? 1 : 0,
        ]);
        return (int)$this->db->lastInsertId();
    }

    public function obtenerActivas(array $f = []): array
    {
        $this->db->exec("UPDATE campanas SET estado = 'finalizada' WHERE estado = 'activa' AND fecha_cierre IS NOT NULL AND fecha_cierre < NOW()");

        $where = ["c.estado = 'activa'"];
        $p = [];
        if (!empty($f['id_categoria'])) {
            $where[] = 'c.id_categoria = :cat';
            $p[':cat'] = (int)$f['id_categoria'];
        }
        if (!empty($f['buscar'])) {
            $where[] = '(c.titulo LIKE :b1 OR c.descripcion LIKE :b2 OR o.nombre_legal LIKE :b3)';
            $p[':b1'] = $p[':b2'] = $p[':b3'] = '%' . $f['buscar'] . '%';
        }
        if (!empty($f['urgente']) && $f['urgente'] !== 'false') {
            $where[] = 'c.es_urgente = TRUE';
        }
        return $this->consultar(implode(' AND ', $where), $p, 'c.es_urgente DESC, c.id DESC');
    }

    public function listarTodas(): array
    {
        return $this->consultar('1=1', [], 'c.id DESC');
    }

    public function listarPorOrganizacion(int $idOrg): array
    {
        return $this->consultar('c.id_organizacion = :o', [':o' => $idOrg], 'c.id DESC');
    }

    public function obtenerPorId(int $id)
    {
        $r = $this->consultar('c.id = :id', [':id' => $id], 'c.id');
        return $r[0] ?? null;
    }

    private function consultar(string $where, array $p, string $orden): array
    {
        $sql = "SELECT c.*, o.nombre_legal AS organizacion, o.id_usuario_representante, o.tipo AS tipo_organizacion,
                       cat.nombre AS categoria, cat.icono AS categoria_icono,
                       ROUND(LEAST(c.fondos_recaudados / NULLIF(c.meta_fondos,0) * 100, 100), 1) AS porcentaje,
                       (SELECT COUNT(DISTINCT d.id_usuario) FROM donaciones d
                         WHERE d.id_campana = c.id AND d.estado IN ('completado','recibido')) AS num_donantes,
                       DATEDIFF(c.fecha_cierre, NOW()) AS dias_restantes
                FROM campanas c
                JOIN organizaciones o ON o.id = c.id_organizacion
                LEFT JOIN categorias cat ON cat.id = c.id_categoria
                WHERE $where ORDER BY $orden";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($p);
        return $stmt->fetchAll();
    }

    public function actualizarFondos(int $idCampana, float $monto): void
    {
        $stmt = $this->db->prepare("UPDATE campanas SET fondos_recaudados = fondos_recaudados + ? WHERE id = ?");
        $stmt->execute([$monto, $idCampana]);
    }

    public function cambiarEstado(int $id, string $estado): void
    {
        if (!in_array($estado, self::ESTADOS, true)) {
            throw new Exception('Estado no válido.');
        }
        $this->db->prepare("UPDATE campanas SET estado = ? WHERE id = ?")->execute([$estado, $id]);
    }

    public function cambiarUrgencia(int $id, bool $urgente): void
    {
        $this->db->prepare("UPDATE campanas SET es_urgente = ? WHERE id = ?")->execute([$urgente ? 1 : 0, $id]);
    }

    public function categorias(): array
    {
        return $this->db->query(
            "SELECT cat.*, (SELECT COUNT(*) FROM campanas c WHERE c.id_categoria = cat.id AND c.estado='activa') AS num_activas
             FROM categorias cat ORDER BY cat.nombre"
        )->fetchAll();
    }

    public function crearCategoria(string $nombre, string $icono, string $desc): int
    {
        if (mb_strlen(trim($nombre)) < 3) {
            throw new Exception('Nombre de categoría inválido.');
        }
        $this->db->prepare("INSERT INTO categorias (nombre, icono, descripcion) VALUES (?, ?, ?)")
                 ->execute([trim($nombre), trim($icono) ?: 'bi-tag', trim($desc)]);
        return (int)$this->db->lastInsertId();
    }

    public function especies(): array
    {
        return $this->db->query("SELECT * FROM especies ORDER BY nombre")->fetchAll();
    }

    public function crearEspecie(string $nombre, string $unidad): int
    {
        if (mb_strlen(trim($nombre)) < 2 || trim($unidad) === '') {
            throw new Exception('Datos de especie inválidos.');
        }
        $this->db->prepare("INSERT INTO especies (nombre, unidad_medida) VALUES (?, ?)")->execute([trim($nombre), trim($unidad)]);
        return (int)$this->db->lastInsertId();
    }
}