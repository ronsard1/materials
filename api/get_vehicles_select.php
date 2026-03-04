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

$response = array('success' => false, 'message' => '', 'vehicles' => array());

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    // Get only vehicles that are available for gate pass
    $query = "SELECT vehicle_id, plate_number, vehicle_type, model, color 
              FROM vehicles 
              WHERE status = 'available' OR status IS NULL 
              ORDER BY plate_number";
    
    $stmt = $conn->prepare($query);
    $stmt->execute();
    
    $vehicles = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $response['success'] = true;
    $response['vehicles'] = $vehicles;
    $response['count'] = count($vehicles);
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    $response['vehicles'] = [];
}

echo json_encode($response);
?>