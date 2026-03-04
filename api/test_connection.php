<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json");

require_once "../config/database.php";

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    // Test users table
    $users = $conn->query("SELECT COUNT(*) as count FROM users WHERE role = 'gatekeeper'")->fetch(PDO::FETCH_ASSOC);
    
    echo json_encode([
        'success' => true,
        'message' => 'Database connected successfully',
        'gatekeeper_count' => $users['count'],
        'server_time' => date('Y-m-d H:i:s')
    ]);
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
?>