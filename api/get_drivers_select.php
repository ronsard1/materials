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

$response = array('success' => false, 'message' => '', 'drivers' => array());

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    // Get drivers
    $query = "SELECT worker_id, fname, lname, rank, specific_duty 
              FROM workers 
              WHERE soldier_role = 'driver' 
              AND status = 'active'
              ORDER BY rank, fname, lname";
    
    $stmt = $conn->prepare($query);
    $stmt->execute();
    
    $drivers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $response['success'] = true;
    $response['drivers'] = $drivers;
    $response['count'] = count($drivers);
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    $response['drivers'] = [];
}

echo json_encode($response);
?>