<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Credentials: true");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => array());

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    // Check if soldiers table exists
    $table_check = $conn->query("SHOW TABLES LIKE 'soldiers'");
    if ($table_check->rowCount() == 0) {
        $response['message'] = "Soldiers table not found";
        echo json_encode($response);
        exit;
    }
    
    $query = "
        SELECT 
            soldier_id,
            service_number,
            full_name,
            rank,
            unit,
            status
        FROM soldiers 
        WHERE status = 'active' OR status IS NULL
        ORDER BY full_name
    ";
    
    $stmt = $conn->prepare($query);
    $stmt->execute();
    $soldiers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $response['success'] = true;
    $response['data'] = $soldiers;
    $response['count'] = count($soldiers);
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    error_log("Get active soldiers API error: " . $e->getMessage());
}

echo json_encode($response);
?>