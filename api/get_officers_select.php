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

$response = array('success' => false, 'message' => '', 'officers' => array());

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    // Get officers with ranks from Second Lieutenant to Captain
    $query = "SELECT worker_id, fname, lname, rank, department 
              FROM workers 
              WHERE rank IN ('Second Lieutenant', 'First Lieutenant', 'Captain') 
              AND status = 'active'
              ORDER BY 
                CASE rank
                    WHEN 'Captain' THEN 1
                    WHEN 'First Lieutenant' THEN 2
                    WHEN 'Second Lieutenant' THEN 3
                END,
                fname, lname";
    
    $stmt = $conn->prepare($query);
    $stmt->execute();
    
    $officers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $response['success'] = true;
    $response['officers'] = $officers;
    $response['count'] = count($officers);
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    $response['officers'] = [];
}

echo json_encode($response);
?>