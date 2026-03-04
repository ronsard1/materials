<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET");
header("Access-Control-Allow-Headers: Content-Type");

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => array());

$database = new Database();
$conn = $database->getConnection();

try {
    // Get visitor stats
    $visitor_stats = $conn->query("
        SELECT 
            (SELECT COUNT(*) FROM visitors) as total_visitors,
            (SELECT COUNT(*) FROM visitors WHERE status = 'inside') as visitors_inside,
            (SELECT COUNT(*) FROM visitors WHERE DATE(entry_time) = CURDATE()) as today_visitors
    ")->fetch(PDO::FETCH_ASSOC);
    
    // Get material stats
    $material_stats = $conn->query("
        SELECT 
            (SELECT COUNT(*) FROM materials) as total_materials,
            (SELECT COUNT(*) FROM materials WHERE DATE(registered_date) = CURDATE()) as today_materials,
            (SELECT COUNT(*) FROM materials WHERE status = 'outside_institution') as outside_pending,
            (SELECT COUNT(*) FROM materials WHERE status = 'taken_outside') as outside_taken
    ")->fetch(PDO::FETCH_ASSOC);
    
    // Get vehicle stats
    $vehicle_stats = $conn->query("
        SELECT 
            (SELECT COUNT(*) FROM vehicles) as total_vehicles,
            (SELECT COUNT(*) FROM vehicles WHERE status = 'available') as available_vehicles,
            (SELECT COUNT(*) FROM vehicles WHERE status = 'outside') as outside_vehicles,
            (SELECT COUNT(*) FROM gate_passes WHERE DATE(created_at) = CURDATE()) as today_passes
    ")->fetch(PDO::FETCH_ASSOC);
    
    // Get soldier stats
    $soldier_stats = $conn->query("
        SELECT 
            (SELECT COUNT(*) FROM soldiers_out WHERE DATE(exit_time) = CURDATE()) as today_soldiers_out,
            (SELECT COUNT(*) FROM soldiers_out WHERE status = 'outside') as soldiers_outside
    ")->fetch(PDO::FETCH_ASSOC);
    
    $response['success'] = true;
    $response['data'] = array_merge(
        $visitor_stats ?: [],
        $material_stats ?: [],
        $vehicle_stats ?: [],
        $soldier_stats ?: []
    );
    
} catch (PDOException $e) {
    $response['message'] = "Error: " . $e->getMessage();
}

echo json_encode($response);
?>