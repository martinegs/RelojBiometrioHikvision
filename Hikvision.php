<?php
// ============================================
// ACTIVAR REPORTE DE ERRORES Y LOGGING
// ============================================
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/php_errors.log');

/**
 * RECEPTOR DE EVENTOS HIKVISION
 * Recibe eventos del dispositivo de control de acceso
 * Genera logs en archivo de texto plano
 */

// ============================================
// CARGAR VARIABLES DE ENTORNO (OPCIONAL)
// ============================================
function loadEnv($path) {
    if (file_exists($path)) {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if (strpos(trim($line), '#') === 0 || strpos($line, '=') === false) {
                continue;
            }
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if (!defined($key)) {
                define($key, $value);
            }
        }
    }
}

// Intentar cargar .env
loadEnv(__DIR__ . '/.env');

// ============================================
// CONFIGURACIÓN
// ============================================
// Definir constantes por defecto si no están en .env
if (!defined('DB_HOST')) define('DB_HOST', 'srv1526.hstgr.io');
if (!defined('DB_NAME')) define('DB_NAME', 'u371726528_dtex');
if (!defined('DB_USER')) define('DB_USER', 'u371726528_dtex');
if (!defined('DB_PASS')) define('DB_PASS', '@hnc|I*]GN0');
if (!defined('TIMEZONE')) define('TIMEZONE', 'America/Argentina/Buenos_Aires');
if (!defined('TIEMPO_MIN_ENTRE_MARCACIONES')) define('TIEMPO_MIN_ENTRE_MARCACIONES', 10);
if (!defined('MAX_MARCACIONES_12H')) define('MAX_MARCACIONES_12H', 2);
if (!defined('LOG_FILE')) define('LOG_FILE', 'eventos_hikvision.txt');

// Configurar zona horaria
date_default_timezone_set(TIMEZONE);

// Definir ruta completa del log
define('LOG_FILE_PATH', __DIR__ . '/' . LOG_FILE);

// ============================================
// CAPTURAR DATOS ENVIADOS POR HIKVISION
// ============================================
$rawData = file_get_contents("php://input");
$timestamp = date("Y-m-d H:i:s");
$headers = getallheaders();
$getParams = $_GET;
$postParams = $_POST;

// ============================================
// LOG DE DEBUG - REGISTRAR TODO LO QUE LLEGA
// ============================================
$debugLog = "================================================================================\n";
$debugLog .= "🔍 DEBUG - EVENTO RECIBIDO: $timestamp\n";
$debugLog .= "--------------------------------------------------------------------------------\n";
$debugLog .= "RAW DATA: " . $rawData . "\n";
$debugLog .= "GET PARAMS: " . json_encode($getParams) . "\n";
$debugLog .= "POST PARAMS: " . json_encode($postParams) . "\n";
$debugLog .= "================================================================================\n\n";
file_put_contents(LOG_FILE_PATH, $debugLog, FILE_APPEND);

// ============================================
// INTENTAR DECODIFICAR JSON
// ============================================
$evento = null;

// El Hikvision envía los datos en $_POST['event_log'] como JSON string
if (isset($_POST['event_log'])) {
    $evento = json_decode($_POST['event_log'], true);
} else {
    // Intentar decodificar desde el body directo
    $evento = json_decode($rawData, true);
}

if ($evento && is_array($evento)) {
    // ✅ Es JSON válido
    
    // Extraer datos del AccessControllerEvent
    $ace = $evento['AccessControllerEvent'] ?? [];
    $subEventType = $ace['subEventType'] ?? 0;
    
    // Solo registrar eventos de ACCESO EXITOSO (subEventType = 38)
    // 38 = Acceso permitido/verificación exitosa
    if ($subEventType == 38 && !empty($ace['name'])) {
        
        $logEntry = "================================================================================\n";
        $logEntry .= "FECHA/HORA REGISTRO: $timestamp\n";
        $logEntry .= "--------------------------------------------------------------------------------\n";
        $logEntry .= "IP Dispositivo...: " . ($evento['ipAddress'] ?? 'N/A') . "\n";
        $logEntry .= "MAC Address......: " . ($evento['macAddress'] ?? 'N/A') . "\n";
        $logEntry .= "Fecha/Hora Evento: " . ($evento['dateTime'] ?? 'N/A') . "\n";
        $logEntry .= "Tipo Evento......: " . ($evento['eventType'] ?? 'N/A') . "\n";
        $logEntry .= "Sub Tipo.........: " . $subEventType . " (Acceso Exitoso)\n";
        $logEntry .= "--------------------------------------------------------------------------------\n";
        $logEntry .= "DATOS DE LA PERSONA:\n";
        $logEntry .= "Nombre...........: " . ($ace['name'] ?? 'Sin nombre') . "\n";
        $logEntry .= "Empleado No......: " . ($ace['employeeNoString'] ?? 'N/A') . "\n";
        $logEntry .= "Verify No........: " . ($ace['verifyNo'] ?? 'N/A') . "\n";
        $logEntry .= "Serial No........: " . ($ace['serialNo'] ?? 'N/A') . "\n";
        $logEntry .= "Tipo Usuario.....: " . ($ace['userType'] ?? 'N/A') . "\n";
        $logEntry .= "Modo Verificación: " . ($ace['currentVerifyMode'] ?? 'N/A') . "\n";
        $logEntry .= "Card Reader No...: " . ($ace['cardReaderNo'] ?? 'N/A') . "\n";
        $logEntry .= "Door No..........: " . ($ace['doorNo'] ?? 'N/A') . "\n";
        $logEntry .= "Mascara..........: " . ($ace['mask'] ?? 'N/A') . "\n";
        $logEntry .= "--------------------------------------------------------------------------------\n";
        $logEntry .= "DATOS COMPLETOS (JSON):\n";
        $logEntry .= json_encode($evento, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        $logEntry .= "================================================================================\n\n";
        
        file_put_contents(LOG_FILE_PATH, $logEntry, FILE_APPEND);
        
        // ============================================
        // GUARDAR EN BASE DE DATOS (tabla asistencias)
        // ============================================
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", 
                DB_USER, 
                DB_PASS,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            
            // Extraer ID de usuario del campo employeeNoString
            $idUsuario = $ace['employeeNoString'] ?? null;
            
            // Usar hora de Argentina (ya configurada con date_default_timezone_set)
            $fechaActual = date('Y-m-d');
            $horaActual = date('H:i:s');
            $fechaHoraActual = date('Y-m-d H:i:s');
            
            // ============================================
            // VERIFICAR ÚLTIMA MARCACIÓN (Seguridad anti-duplicados)
            // ============================================
            $stmtUltima = $pdo->prepare("
                SELECT 
                    CASE 
                        WHEN horaSalida IS NOT NULL THEN CONCAT(fecha, ' ', horaSalida)
                        ELSE CONCAT(fecha, ' ', horaEntrada)
                    END as ultimaMarcacion
                FROM asistencias 
                WHERE idUsuario = ? 
                ORDER BY fecha DESC, 
                    CASE WHEN horaSalida IS NOT NULL THEN horaSalida ELSE horaEntrada END DESC 
                LIMIT 1
            ");
            $stmtUltima->execute([$idUsuario]);
            $ultimaMarcacion = $stmtUltima->fetchColumn();
            
            if ($ultimaMarcacion) {
                $minutosDesdeUltimaMarcacion = (strtotime($fechaHoraActual) - strtotime($ultimaMarcacion)) / 60;
                
                if ($minutosDesdeUltimaMarcacion < TIEMPO_MIN_ENTRE_MARCACIONES) {
                    $minutosRestantes = ceil(TIEMPO_MIN_ENTRE_MARCACIONES - $minutosDesdeUltimaMarcacion);
                    file_put_contents(LOG_FILE_PATH, "  ⚠️ BLOQUEADO: Debe esperar $minutosRestantes minuto(s) antes de marcar nuevamente\n\n", FILE_APPEND);
                    http_response_code(200);
                    echo "OK";
                    exit;
                }
            }
            
            // ============================================
            // VERIFICAR LÍMITE DE 2 MARCACIONES EN 12 HORAS
            // ============================================
            $hace12Horas = date('Y-m-d H:i:s', strtotime('-12 hours'));
            
            $stmtCount = $pdo->prepare("
                SELECT 
                    SUM(
                        CASE WHEN horaEntrada IS NOT NULL THEN 1 ELSE 0 END +
                        CASE WHEN horaSalida IS NOT NULL THEN 1 ELSE 0 END
                    ) as totalMarcaciones
                FROM asistencias 
                WHERE idUsuario = ? 
                AND (
                    CONCAT(fecha, ' ', horaEntrada) >= ? OR
                    (horaSalida IS NOT NULL AND CONCAT(fecha, ' ', horaSalida) >= ?)
                )
            ");
            $stmtCount->execute([$idUsuario, $hace12Horas, $hace12Horas]);
            $totalMarcaciones = $stmtCount->fetchColumn() ?? 0;
            
            if ($totalMarcaciones >= MAX_MARCACIONES_12H) {
                file_put_contents(LOG_FILE_PATH, "  ⚠️ BLOQUEADO: Ya realizó " . MAX_MARCACIONES_12H . " marcaciones en las últimas 12 horas\n\n", FILE_APPEND);
                http_response_code(200);
                echo "OK";
                exit;
            }
            
            // ============================================
            // PROCESAR MARCACIÓN
            // ============================================
            // Verificar si ya hay un registro para este usuario en esta fecha
            $stmtCheck = $pdo->prepare("SELECT id, horaEntrada, horaSalida FROM asistencias WHERE idUsuario = ? AND fecha = ?");
            $stmtCheck->execute([$idUsuario, $fechaActual]);
            $registroExistente = $stmtCheck->fetch(PDO::FETCH_ASSOC);
            
            if ($registroExistente && $registroExistente['horaSalida'] === null) {
                // Ya existe registro y no tiene horaSalida - actualizar horaSalida
                $stmt = $pdo->prepare("UPDATE asistencias SET horaSalida = ? WHERE id = ?");
                $stmt->execute([$horaActual, $registroExistente['id']]);
                file_put_contents(LOG_FILE_PATH, "  ✅ Actualizado horaSalida en BD (ID: " . $registroExistente['id'] . ") - Hora: $horaActual\n\n", FILE_APPEND);
            } else {
                // No existe registro o ya tiene horaSalida - crear nuevo con horaEntrada
                $stmt = $pdo->prepare("
                    INSERT INTO asistencias 
                    (idUsuario, fecha, horaEntrada, pagado)
                    VALUES (?, ?, ?, 0)
                ");
                $stmt->execute([$idUsuario, $fechaActual, $horaActual]);
                file_put_contents(LOG_FILE_PATH, "  ✅ Guardado horaEntrada en BD (ID: " . $pdo->lastInsertId() . ") - Hora: $horaActual\n\n", FILE_APPEND);
            }
            
        } catch (PDOException $e) {
            file_put_contents(LOG_FILE_PATH, "  ❌ Error BD: " . $e->getMessage() . "\n\n", FILE_APPEND);
        }
    }
    
    // Responder OK al dispositivo
    http_response_code(200);
    echo "OK";
    
} 

// Siempre responder OK al dispositivo (aunque no guardemos el evento)
http_response_code(200);
echo "OK";
