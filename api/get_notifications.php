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
    
    $notifications = $conn->query("
        SELECT * FROM notifications 
        ORDER BY created_at DESC 
        LIMIT 100
    ")->fetchAll(PDO::FETCH_ASSOC);
    
    $unread_count = $conn->query("SELECT COUNT(*) as count FROM notifications WHERE is_read = 0")->fetch()['count'];
    
    $response['success'] = true;
    $response['data'] = array(
        'notifications' => $notifications,
        'unread_count' => (int)$unread_count
    );
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
}

echo json_encode($response);
?>