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
    
    $query = "SELECT vehicle_id, plate_number, model FROM vehicles WHERE status = 'available' ORDER BY plate_number";
    $stmt = $conn->prepare($query);
    $stmt->execute();
    
    $vehicles = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $response['success'] = true;
    $response['data'] = $vehicles;  // ✅ This MUST be an array
    $response['count'] = count($vehicles);
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    $response['data'] = []; // Always return array even on error
}

echo json_encode($response);
?>