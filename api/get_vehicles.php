<?php
// ✅ FIX CORS FOR FLUTTER WEB - Place these at the VERY TOP
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Credentials: true");
header("Content-Type: application/json; charset=UTF-8");

// ✅ Handle preflight OPTIONS request (CRITICAL for Flutter Web)
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => array());

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    $type = isset($_GET['type']) ? $_GET['type'] : 'stats';
    
    if ($type == 'stats') {
        // Get vehicle statistics
        $stats_query = "
            SELECT 
                (SELECT COUNT(*) FROM vehicles) as total_vehicles,
                (SELECT COUNT(*) FROM vehicles WHERE status = 'available') as available_vehicles,
                (SELECT COUNT(*) FROM vehicles WHERE status = 'outside') as outside_vehicles,
                (SELECT COUNT(*) FROM vehicles WHERE status = 'maintenance') as maintenance_vehicles,
                (SELECT COUNT(*) FROM gate_passes) as total_passes,
                (SELECT COUNT(*) FROM gate_passes WHERE status = 'approved') as approved_passes,
                (SELECT COUNT(*) FROM gate_passes WHERE status = 'outside') as active_passes,
                (SELECT COUNT(*) FROM gate_passes WHERE status = 'returned') as completed_passes,
                (SELECT COUNT(*) FROM gate_passes WHERE DATE(created_at) = CURDATE()) as today_passes
        ";
        
        $stmt = $conn->prepare($stats_query);
        $stmt->execute();
        $stats = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Get recent gate passes
        $passes_query = "
            SELECT gp.*, 
                   v.plate_number, v.vehicle_type, v.model,
                   CONCAT(d.fname, ' ', d.lname) as driver_name,
                   CONCAT(o.fname, ' ', o.lname) as officer_name
            FROM gate_passes gp
            LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
            LEFT JOIN workers d ON gp.driver_id = d.worker_id
            LEFT JOIN workers o ON gp.officer_id = o.worker_id
            ORDER BY gp.created_at DESC
            LIMIT 20
        ";
        
        $passes_stmt = $conn->prepare($passes_query);
        $passes_stmt->execute();
        $recent_passes = $passes_stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $response['success'] = true;
        $response['data'] = [
            'stats' => $stats,
            'recent_passes' => $recent_passes
        ];
        
    } elseif ($type == 'vehicles') {
        // Get all vehicles
        $vehicles_query = "
            SELECT * FROM vehicles 
            ORDER BY plate_number
        ";
        
        $stmt = $conn->prepare($vehicles_query);
        $stmt->execute();
        $vehicles = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $response['success'] = true;
        $response['data'] = $vehicles;
        
    } elseif ($type == 'scans') {
        // Get recent scans
        $scans_query = "
            SELECT gs.*, gp.pass_number, v.plate_number, v.vehicle_type,
                   TIME(gs.scan_time) as scan_time_only,
                   DATE(gs.scan_time) as scan_date
            FROM gate_scans gs
            LEFT JOIN gate_passes gp ON gs.pass_id = gp.pass_id
            LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
            ORDER BY gs.scan_time DESC
            LIMIT 100
        ";
        
        $stmt = $conn->prepare($scans_query);
        $stmt->execute();
        $scans = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $response['success'] = true;
        $response['data'] = $scans;
    }
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    error_log("Get vehicles API error: " . $e->getMessage());
}

echo json_encode($response);
?>