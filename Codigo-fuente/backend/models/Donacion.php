<?php

require_once __DIR__ . '/../services/BlockchainSimulator.php';
require_once __DIR__ . '/Campana.php';
require_once __DIR__ . '/Notificacion.php';

class Donacion
{
    const TIPOS = ['efectivo', 'crypto', 'especie'];
    const MONTO_MINIMO = 1;
    const MONTO_MAXIMO = 1000000;

    private $db;
    private $blockchain;
    private $campana;
    private $notif;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->blockchain = new BlockchainSimulator($db);
        $this->campana = new Campana($db);
        $this->notif = new Notificacion($db);
    }

    private function validarCampana(int $idCampana): array
    {
        $c = $this->campana->obtenerPorId($idCampana);
        if (!$c) {
            throw new Exception('La campaña no existe.');
        }
        if ($c['estado'] !== 'activa') {
            throw new Exception('La campaña no está activa.');
        }
        return $c;
    }

    private function generarCodigoRecepcion(): string
    {
        do {
            $codigo = 'DC-' . strtoupper(bin2hex(random_bytes(3)));
            $stmt = $this->db->prepare("SELECT 1 FROM donaciones WHERE codigo_recepcion = ?");
            $stmt->execute([$codigo]);
        } while ($stmt->fetch());
        return $codigo;
    }

    public function registrarPendiente(int $idUsuario, array $d, $comprobanteUrl = null): array
    {
        $idCampana = (int)($d['id_campana'] ?? 0);
        $tipo = $d['tipo_donacion'] ?? 'efectivo';
        $campana = $this->validarCampana($idCampana);

        if ($tipo === 'efectivo') {
            $monto = round((float)($d['monto'] ?? 0), 2);
            if ($monto < self::MONTO_MINIMO || $monto > self::MONTO_MAXIMO) {
                throw new Exception('El monto debe estar entre Bs ' . self::MONTO_MINIMO . ' y Bs ' . number_format(self::MONTO_MAXIMO) . '.');
            }
            if (!$comprobanteUrl) {
                throw new Exception('Debe adjuntar la foto del comprobante de pago QR.');
            }
            $stmt = $this->db->prepare(
                "INSERT INTO donaciones (id_campana, id_usuario, tipo_donacion, monto, estado, comprobante_url)
                 VALUES (?, ?, 'efectivo', ?, 'pendiente', ?)"
            );
            $stmt->execute([$idCampana, $idUsuario, $monto, $comprobanteUrl]);
            $id = (int)$this->db->lastInsertId();

            $this->notif->crearParaRoles(['admin', 'superadmin'], 'Donación por conciliar',
                "Donación QR #$id de Bs " . number_format($monto, 2) . " para \"{$campana['titulo']}\".");
            return ['id' => $id, 'estado' => 'pendiente', 'monto' => $monto];
        }

        if ($tipo === 'especie') {
            $idEspecie = (int)($d['id_especie'] ?? 0);
            $cantidad = round((float)($d['cantidad_especie'] ?? 0), 2);
            $stmt = $this->db->prepare("SELECT * FROM especies WHERE id = ?");
            $stmt->execute([$idEspecie]);
            $especie = $stmt->fetch();
            if (!$especie) {
                throw new Exception('Seleccione un tipo de especie válido.');
            }
            if ($cantidad <= 0 || $cantidad > 100000) {
                throw new Exception('La cantidad debe ser mayor a 0.');
            }
            $codigo = $this->generarCodigoRecepcion();
            $stmt = $this->db->prepare(
                "INSERT INTO donaciones (id_campana, id_usuario, tipo_donacion, monto, id_especie, cantidad_especie, estado, codigo_recepcion)
                 VALUES (?, ?, 'especie', 0, ?, ?, 'pendiente', ?)"
            );
            $stmt->execute([$idCampana, $idUsuario, $idEspecie, $cantidad, $codigo]);
            $id = (int)$this->db->lastInsertId();

            $this->notif->crearParaRoles(['admin', 'superadmin'], 'Donación en especie registrada',
                "$cantidad {$especie['unidad_medida']} de {$especie['nombre']} (código $codigo) para \"{$campana['titulo']}\".");
            return [
                'id' => $id, 'estado' => 'pendiente', 'codigo_recepcion' => $codigo,
                'especie' => $especie['nombre'], 'unidad' => $especie['unidad_medida'], 'cantidad' => $cantidad,
            ];
        }

        throw new Exception('Tipo de donación no válido para este método.');
    }

    public function registrarCrypto(int $idUsuario, int $idCampana, float $monto): array
    {
        $campana = $this->validarCampana($idCampana);
        $monto = round($monto, 8);
        if ($monto < self::MONTO_MINIMO || $monto > self::MONTO_MAXIMO) {
            throw new Exception('Monto fuera de rango.');
        }

        $origen = $this->blockchain->obtenerBilletera($idUsuario);
        $destino = $this->blockchain->obtenerBilletera((int)$campana['id_usuario_representante']);
        if (!$origen || !$destino) {
            throw new Exception('No se encontró la billetera de origen o de destino.');
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT saldo FROM billeteras WHERE id_usuario = ? FOR UPDATE");
            $stmt->execute([$idUsuario]);
            $saldo = (float)$stmt->fetchColumn();
            if ($saldo < $monto) {
                throw new Exception('Saldo insuficiente. Su saldo es ' . number_format($saldo, 2) . ' DCT.');
            }

            $this->blockchain->ajustarSaldo($idUsuario, -$monto);
            $this->blockchain->ajustarSaldo((int)$campana['id_usuario_representante'], $monto);

            $stmt = $this->db->prepare(
                "INSERT INTO donaciones (id_campana, id_usuario, tipo_donacion, monto, estado) VALUES (?, ?, 'crypto', ?, 'completado')"
            );
            $stmt->execute([$idCampana, $idUsuario, $monto]);
            $id = (int)$this->db->lastInsertId();

            $tx = $this->blockchain->registrarTransaccion($id, $origen['direccion_publica'], $destino['direccion_publica'], $monto);
            $this->db->prepare("UPDATE donaciones SET tx_hash = ? WHERE id = ?")->execute([$tx, $id]);
            $this->campana->actualizarFondos($idCampana, $monto);

            $bloques = $this->blockchain->minarSiCorresponde($origen['direccion_publica']);
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->notif->crear($idUsuario, 'Donación crypto confirmada',
            number_format($monto, 2) . " DCT enviados a \"{$campana['titulo']}\". TX: " . substr($tx, 0, 18) . '…');
        $this->notif->crear((int)$campana['id_usuario_representante'], 'Nueva donación recibida',
            'Recibiste ' . number_format($monto, 2) . " DCT en \"{$campana['titulo']}\".");

        return ['id' => $id, 'tx_hash' => $tx, 'monto' => $monto, 'saldo_restante' => $saldo - $monto, 'bloques_minados' => $bloques];
    }

    public function obtenerPendientes(): array
    {
        return $this->db->query(
            "SELECT d.*, u.nombre AS donante, u.email, u.ci, c.titulo AS campana,
                    e.nombre AS especie, e.unidad_medida
             FROM donaciones d
             LEFT JOIN usuarios u ON u.id = d.id_usuario
             JOIN campanas c ON c.id = d.id_campana
             LEFT JOIN especies e ON e.id = d.id_especie
             WHERE d.estado = 'pendiente'
             ORDER BY d.id ASC"
        )->fetchAll();
    }

    public function conciliarLote(array $ids, string $accion, int $idAdmin, string $minero = 'DONA-CHAIN-NODE'): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids)) {
            throw new Exception('Seleccione al menos una donación.');
        }
        if (!in_array($accion, ['aprobar', 'rechazar'], true)) {
            throw new Exception('Acción no válida.');
        }

        $procesadas = [];
        $avisos = [];
        $this->db->beginTransaction();
        try {
            $sel = $this->db->prepare(
                "SELECT d.*, c.titulo, o.id_usuario_representante AS id_usuario_representante_c
                 FROM donaciones d
                 JOIN campanas c ON c.id = d.id_campana
                 JOIN organizaciones o ON o.id = c.id_organizacion
                 WHERE d.id = ? FOR UPDATE"
            );

            foreach ($ids as $id) {
                $sel->execute([$id]);
                $d = $sel->fetch();
                if (!$d || $d['estado'] !== 'pendiente') {
                    continue;
                }

                if ($accion === 'rechazar') {
                    $this->db->prepare("UPDATE donaciones SET estado = 'rechazado' WHERE id = ?")->execute([$id]);
                    if ($d['id_usuario']) {
                        $avisos[] = [(int)$d['id_usuario'], 'Donación rechazada',
                            "Tu donación #$id para \"{$d['titulo']}\" no pudo ser verificada. Revisa el comprobante."];
                    }
                    $procesadas[] = ['id' => $id, 'estado' => 'rechazado'];
                    continue;
                }

                $nuevoEstado = $d['tipo_donacion'] === 'especie' ? 'recibido' : 'completado';
                $from = BlockchainSimulator::DIRECCION_SISTEMA;
                if ($d['id_usuario'] && ($bo = $this->blockchain->obtenerBilletera((int)$d['id_usuario']))) {
                    $from = $bo['direccion_publica'];
                }
                $bd = $this->blockchain->obtenerBilletera((int)$d['id_usuario_representante_c']);
                $to = $bd ? $bd['direccion_publica'] : BlockchainSimulator::DIRECCION_SISTEMA;

                $tx = $this->blockchain->registrarTransaccion($id, $from, $to, $d['monto']);
                $this->db->prepare("UPDATE donaciones SET estado = ?, tx_hash = ? WHERE id = ?")->execute([$nuevoEstado, $tx, $id]);

                if ($d['tipo_donacion'] !== 'especie') {
                    $this->campana->actualizarFondos((int)$d['id_campana'], (float)$d['monto']);
                }
                if ($d['id_usuario']) {
                    $detalle = $d['tipo_donacion'] === 'especie'
                        ? "Tu donación en especie (código {$d['codigo_recepcion']}) fue recibida"
                        : 'Tu donación de Bs ' . number_format((float)$d['monto'], 2) . ' fue confirmada';
                    $avisos[] = [(int)$d['id_usuario'], 'Donación confirmada ✔',
                        "$detalle para \"{$d['titulo']}\" y registrada en la blockchain."];
                }
                $procesadas[] = ['id' => $id, 'estado' => $nuevoEstado, 'tx_hash' => $tx];
            }

            $bloques = $this->blockchain->minarSiCorresponde($minero);
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }

        foreach ($avisos as $a) {
            $this->notif->crear($a[0], $a[1], $a[2]);
        }

        return ['procesadas' => $procesadas, 'total' => count($procesadas), 'bloques_minados' => $bloques];
    }

    public function confirmarRecepcion(string $codigo, int $idAdmin, string $minero = 'DONA-CHAIN-NODE'): array
    {
        $codigo = strtoupper(trim($codigo));
        $stmt = $this->db->prepare("SELECT id, estado FROM donaciones WHERE codigo_recepcion = ? AND tipo_donacion = 'especie'");
        $stmt->execute([$codigo]);
        $d = $stmt->fetch();
        if (!$d) {
            throw new Exception("No existe una donación en especie con el código $codigo.");
        }
        if ($d['estado'] !== 'pendiente') {
            throw new Exception("La donación con código $codigo ya fue procesada (estado: {$d['estado']}).");
        }
        return $this->conciliarLote([(int)$d['id']], 'aprobar', $idAdmin, $minero);
    }

    public function obtenerPorUsuario(int $idUsuario): array
    {
        $stmt = $this->db->prepare(
            "SELECT d.*, c.titulo AS campana, e.nombre AS especie, e.unidad_medida,
                    b.indice AS bloque_indice
             FROM donaciones d
             JOIN campanas c ON c.id = d.id_campana
             LEFT JOIN especies e ON e.id = d.id_especie
             LEFT JOIN transacciones_blockchain t ON t.hash_transaccion = d.tx_hash
             LEFT JOIN bloques b ON b.id = t.id_bloque
             WHERE d.id_usuario = ?
             ORDER BY d.id DESC"
        );
        $stmt->execute([$idUsuario]);
        return $stmt->fetchAll();
    }

    public function obtenerPorId(int $id)
    {
        $stmt = $this->db->prepare("SELECT * FROM donaciones WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    public function recientes(int $limite = 10): array
    {
        $limite = max(1, min(50, $limite));
        return $this->db->query(
            "SELECT d.id, d.tipo_donacion, d.monto, d.cantidad_especie, d.fecha, d.tx_hash,
                    c.titulo AS campana, e.nombre AS especie, e.unidad_medida,
                    CONCAT(LEFT(u.nombre, 1), '***') AS donante
             FROM donaciones d
             JOIN campanas c ON c.id = d.id_campana
             LEFT JOIN usuarios u ON u.id = d.id_usuario
             LEFT JOIN especies e ON e.id = d.id_especie
             WHERE d.estado IN ('completado','recibido')
             ORDER BY d.id DESC LIMIT $limite"
        )->fetchAll();
    }

    public function metricas(): array
    {
        $m = $this->db->query(
            "SELECT
              (SELECT COALESCE(SUM(monto),0) FROM donaciones WHERE estado='completado') AS total_recaudado,
              (SELECT COUNT(*) FROM donaciones) AS total_donaciones,
              (SELECT COUNT(*) FROM donaciones WHERE estado='pendiente') AS pendientes,
              (SELECT COUNT(*) FROM donaciones WHERE estado IN ('completado','recibido')) AS confirmadas,
              (SELECT COUNT(*) FROM donaciones WHERE estado='rechazado') AS rechazadas,
              (SELECT COUNT(DISTINCT id_usuario) FROM donaciones WHERE estado IN ('completado','recibido')) AS donantes_unicos,
              (SELECT COUNT(*) FROM campanas WHERE estado='activa') AS campanas_activas,
              (SELECT COUNT(*) FROM usuarios) AS total_usuarios,
              (SELECT COUNT(*) FROM usuarios WHERE ci_verificado = FALSE AND ci_foto_url IS NOT NULL) AS kyc_pendientes,
              (SELECT COUNT(*) FROM organizaciones WHERE estado_verificacion='pendiente') AS org_pendientes,
              (SELECT COUNT(*) FROM reportes WHERE estado='abierto') AS reportes_abiertos,
              (SELECT COUNT(*) FROM bloques) AS total_bloques,
              (SELECT COUNT(*) FROM transacciones_blockchain WHERE id_bloque IS NULL) AS tx_pendientes"
        )->fetch();

        $m['por_tipo'] = $this->db->query(
            "SELECT tipo_donacion, COUNT(*) AS cantidad, COALESCE(SUM(monto),0) AS monto
             FROM donaciones WHERE estado IN ('completado','recibido') GROUP BY tipo_donacion"
        )->fetchAll();

        $m['por_campana'] = $this->db->query(
            "SELECT c.id, c.titulo, c.meta_fondos, c.fondos_recaudados,
                    ROUND(LEAST(c.fondos_recaudados / NULLIF(c.meta_fondos,0) * 100, 100), 1) AS porcentaje
             FROM campanas c WHERE c.estado <> 'borrador' ORDER BY c.fondos_recaudados DESC LIMIT 8"
        )->fetchAll();

        $stmt = $this->db->query(
            "SELECT DATE(fecha) AS dia, COUNT(*) AS cantidad, COALESCE(SUM(monto),0) AS monto
             FROM donaciones WHERE fecha >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
             GROUP BY DATE(fecha)"
        );
        $porDia = [];
        foreach ($stmt->fetchAll() as $r) {
            $porDia[$r['dia']] = $r;
        }
        $m['ultimos_7_dias'] = [];
        for ($i = 6; $i >= 0; $i--) {
            $dia = date('Y-m-d', strtotime("-$i day"));
            $m['ultimos_7_dias'][] = [
                'dia' => $dia,
                'cantidad' => (int)($porDia[$dia]['cantidad'] ?? 0),
                'monto' => (float)($porDia[$dia]['monto'] ?? 0),
            ];
        }
        return $m;
    }
}