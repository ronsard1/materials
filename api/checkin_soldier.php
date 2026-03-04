<?php
// ✅ FIX CORS FOR FLUTTER WEB - Place these at the VERY TOP
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Credentials: true");
header("Content-Type: application/json; charset=UTF-8");

// ✅ Handle preflight OPTIONS request (CRITICAL for Flutter Web)
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => null);

if ($_SERVER["REQUEST_METHOD"] == "POST" || $_SERVER["REQUEST_METHOD"] == "PUT") {
    
    $raw_input = file_get_contents("php://input");
    $data = json_decode($raw_input);
    
    if (!empty($data->soldier_out_id)) {
        
        try {
            $database = new Database();
            $conn = $database->getConnection();
            
            $gatekeeper_id = isset($data->gatekeeper_id) ? $data->gatekeeper_id : 2;
            $notes = isset($data->notes) ? $data->notes : '';
            
            // ✅ FIXED: Using your actual soldiers_out table columns
            $query = "UPDATE soldiers_out SET 
                      status = 'returned', 
                      actual_return_time = NOW(), 
                      return_gatekeeper_id = :gatekeeper_id,
                      notes = CONCAT(COALESCE(notes, ''), '\nReturned: ', NOW(), ' - ', :notes)
                      WHERE soldier_out_id = :id";
            
            $stmt = $conn->prepare($query);
            $stmt->execute([
                ':gatekeeper_id' => $gatekeeper_id,
                ':notes' => $notes,
                ':id' => $data->soldier_out_id
            ]);
            
            $get_query = "SELECT * FROM soldiers_out WHERE soldier_out_id = ?";
            $get_stmt = $conn->prepare($get_query);
            $get_stmt->execute([$data->soldier_out_id]);
            $soldier_out = $get_stmt->fetch(PDO::FETCH_ASSOC);
            
            $response['success'] = true;
            $response['message'] = "Soldier checked in successfully!";
            $response['data'] = $soldier_out;
            
        } catch (PDOException $e) {
            $response['message'] = "Database error: " . $e->getMessage();
            error_log("Checkin soldier API error: " . $e->getMessage());
        }
        
    } else {
        $response['message'] = "Soldier Out ID is required";
    }
    
} else {
    $response['message'] = "Method not allowed. Use POST or PUT";
    http_response_code(405);
}

echo json_encode($response);
?>