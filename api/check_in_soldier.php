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

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    $raw_input = file_get_contents("php://input");
    $data = json_decode($raw_input);
    
    if (!empty($data->soldier_out_id)) {
        
        try {
            $database = new Database();
            $conn = $database->getConnection();
            
            $gatekeeper_id = isset($data->gatekeeper_id) ? $data->gatekeeper_id : 2;
            $notes = isset($data->notes) ? $data->notes : '';
            
            // Check if soldier exists and is outside
            $check_query = "SELECT * FROM soldiers_out WHERE soldier_out_id = ? AND status = 'outside'";
            $check_stmt = $conn->prepare($check_query);
            $check_stmt->execute([$data->soldier_out_id]);
            $soldier = $check_stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$soldier) {
                $response['message'] = "Soldier not found or already checked in";
                echo json_encode($response);
                exit;
            }
            
            // Update to returned
            $update_query = "UPDATE soldiers_out SET 
                            status = 'returned', 
                            actual_return_time = NOW(), 
                            return_gatekeeper_id = :gatekeeper_id,
                            notes = CONCAT(COALESCE(notes, ''), '\nReturned: ', NOW(), ' - ', :notes)
                            WHERE soldier_out_id = :id";
            
            $update_stmt = $conn->prepare($update_query);
            $update_stmt->execute([
                ':gatekeeper_id' => $gatekeeper_id,
                ':notes' => $notes,
                ':id' => $data->soldier_out_id
            ]);
            
            $response['success'] = true;
            $response['message'] = "Soldier checked in successfully!";
            $response['data'] = [
                'soldier_out_id' => $data->soldier_out_id,
                'status' => 'returned',
                'return_time' => date('Y-m-d H:i:s')
            ];
            
        } catch (PDOException $e) {
            $response['message'] = "Database error: " . $e->getMessage();
            error_log("Check in soldier API error: " . $e->getMessage());
        }
        
    } else {
        $response['message'] = "Soldier Out ID is required";
    }
    
} else {
    $response['message'] = "Method not allowed. Use POST";
    http_response_code(405);
}

echo json_encode($response);
?>