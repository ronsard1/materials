<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => array());

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    $status = isset($_GET['status']) ? $_GET['status'] : '';
    $date = isset($_GET['date']) ? $_GET['date'] : '';
    
    $query = "
        SELECT 
            gp.*,
            v.plate_number, 
            v.vehicle_type, 
            v.model,
            d.fname as driver_fname, 
            d.lname as driver_lname,
            d.rank as driver_rank,
            o.fname as officer_fname, 
            o.lname as officer_lname,
            o.rank as officer_rank,
            (SELECT scan_time FROM gate_scans WHERE pass_id = gp.pass_id AND scan_type = 'out' ORDER BY scan_time DESC LIMIT 1) as actual_time_out,
            (SELECT scan_time FROM gate_scans WHERE pass_id = gp.pass_id AND scan_type = 'in' ORDER BY scan_time DESC LIMIT 1) as actual_return
        FROM gate_passes gp
        LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
        LEFT JOIN workers d ON gp.driver_id = d.worker_id
        LEFT JOIN workers o ON gp.officer_id = o.worker_id
        ORDER BY gp.created_at DESC
    ";
    
    $stmt = $conn->prepare($query);
    $stmt->execute();
    
    $gate_passes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $response['success'] = true;
    $response['data'] = $gate_passes;
    $response['count'] = count($gate_passes);
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
}

echo json_encode($response);
?>