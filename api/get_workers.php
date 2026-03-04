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
    
    $role = isset($_GET['role']) ? $_GET['role'] : '';
    
    $query = "SELECT worker_id, fname, lname, rank FROM workers WHERE status = 'active'";
    $params = array();
    
    if (!empty($role) && $role != 'all') {
        $query .= " AND soldier_role = :role";
        $params[':role'] = $role;
    }
    
    $query .= " ORDER BY rank, fname, lname";
    
    $stmt = $conn->prepare($query);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    
    $workers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $response['success'] = true;
    $response['data'] = $workers;  // ✅ This MUST be an array
    $response['count'] = count($workers);
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    $response['data'] = []; // Always return array even on error
}

echo json_encode($response);
?>