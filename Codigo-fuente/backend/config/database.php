<?php
date_default_timezone_set('America/La_Paz');

if (!defined('APP_SECRET')) {
    define('APP_SECRET', 'DONA-CHAIN-2.0-clave-secreta-academica-cambiar');
}

if (!defined('TOKEN_TTL')) {
    define('TOKEN_TTL', 60 * 60 * 8);
}

class Database
{
    private static $instance = null;

    private $conn;

    private $host     = '127.0.0.1';
    private $port     = '3306';
    private $db_name  = 'dona_chain_db';
    private $username = 'root';
    private $password = '';
    private $charset  = 'utf8mb4';

    private function __construct()
    {
        $dsn = "mysql:host={$this->host};port={$this->port};dbname={$this->db_name};charset={$this->charset}";

        $opciones = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        try {
            $this->conn = new PDO($dsn, $this->username, $this->password, $opciones);
            $this->conn->exec("SET time_zone = '-04:00'");
        } catch (PDOException $e) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'message' => 'No se pudo conectar a la base de datos. Verifique que MySQL esté encendido en XAMPP '
                           . 'y que la BD dona_chain_db exista.',
                'detalle' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    public static function getInstance(): Database
    {
        if (self::$instance === null) {
            self::$instance = new Database();
        }
        return self::$instance;
    }

    public function getConnection(): PDO
    {
        return $this->conn;
    }

    private function __clone() {}

    public function __wakeup()
    {
        throw new Exception('No se puede deserializar un Singleton.');
    }
}