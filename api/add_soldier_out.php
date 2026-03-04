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
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        $response['message'] = "Invalid JSON format";
        echo json_encode($response);
        exit;
    }
    
    if (empty($data->soldier_id) || empty($data->purpose) || empty($data->destination) || empty($data->expected_return_time)) {
        $response['message'] = "Missing required fields";
        echo json_encode($response);
        exit;
    }
    
    try {
        $database = new Database();
        $conn = $database->getConnection();
        
        // Get soldier details
        $soldier_query = "SELECT * FROM soldiers WHERE soldier_id = ?";
        $soldier_stmt = $conn->prepare($soldier_query);
        $soldier_stmt->execute([$data->soldier_id]);
        $soldier = $soldier_stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$soldier) {
            $response['message'] = "Soldier not found";
            echo json_encode($response);
            exit;
        }
        
        // ✅ FIXED: Using return_gatekeeper_id instead of gatekeeper_id
        $gatekeeper_id = isset($data->gatekeeper_id) ? $data->gatekeeper_id : 2;
        
        $query = "INSERT INTO soldiers_out (
            soldier_id, 
            full_name, 
            rank, 
            unit, 
            purpose, 
            destination, 
            materials_taken, 
            vehicle_used, 
            expected_return_time, 
            approval_officer, 
            notes, 
            status, 
            exit_time, 
            return_gatekeeper_id  /* ✅ CORRECT COLUMN NAME */
        ) VALUES (
            :soldier_id, 
            :full_name, 
            :rank, 
            :unit, 
            :purpose, 
            :destination,
            :materials, 
            :vehicle, 
            :return_time, 
            :officer, 
            :notes, 
            'outside', 
            NOW(), 
            :gatekeeper_id        /* ✅ This maps to return_gatekeeper_id */
        )";
        
        $stmt = $conn->prepare($query);
        $result = $stmt->execute([
            ':soldier_id' => $data->soldier_id,
            ':full_name' => $soldier['full_name'],
            ':rank' => $soldier['rank'] ?? null,
            ':unit' => $soldier['unit'] ?? null,
            ':purpose' => $data->purpose,
            ':destination' => $data->destination,
            ':materials' => $data->materials_taken ?? null,
            ':vehicle' => $data->vehicle_used ?? null,
            ':return_time' => $data->expected_return_time,
            ':officer' => $data->approval_officer ?? null,
            ':notes' => $data->notes ?? null,
            ':gatekeeper_id' => $gatekeeper_id
        ]);
        
        if ($result) {
            $soldier_out_id = $conn->lastInsertId();
            
            $response['success'] = true;
            $response['message'] = "Soldier logged out successfully!";
            $response['data'] = [
                'soldier_out_id' => $soldier_out_id,
                'soldier_id' => $data->soldier_id,
                'full_name' => $soldier['full_name'],
                'exit_time' => date('Y-m-d H:i:s')
            ];
        } else {
            $response['message'] = "Failed to insert record";
        }
        
    } catch (PDOException $e) {
        $response['message'] = "Database error: " . $e->getMessage();
        error_log("Add soldier out API error: " . $e->getMessage());
    }
    
} else {
    $response['message'] = "Method not allowed. Use POST";
    http_response_code(405);
}

echo json_encode($response);
?>
