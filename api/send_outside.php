<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => null);

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    $raw_input = file_get_contents("php://input");
    $data = json_decode($raw_input);
    
    if (!empty($data->material_id) && !empty($data->sent_to_person) && 
        !empty($data->sent_to_contact) && !empty($data->reason)) {
        
        try {
            $database = new Database();
            $conn = $database->getConnection();
            
            $material_id = $data->material_id;
            
            // Check if material exists and is available
            $check_query = "SELECT * FROM materials WHERE material_id = ? AND (status IS NULL OR status = '' OR status = 'available')";
            $check_stmt = $conn->prepare($check_query);
            $check_stmt->execute([$material_id]);
            $material = $check_stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$material) {
                $response['message'] = "Material not found or not available";
                echo json_encode($response);
                exit;
            }
            
            // Update material status to outside
            $query = "UPDATE materials SET 
                      status = 'outside_institution',
                      sent_to_person = :sent_to_person,
                      sent_to_contact = :sent_to_contact,
                      reason = :reason,
                      external_notes = :external_notes,
                      sent_date = CURDATE()
                      WHERE material_id = :id";
            
            $stmt = $conn->prepare($query);
            $stmt->execute([
                ':sent_to_person' => $data->sent_to_person,
                ':sent_to_contact' => $data->sent_to_contact,
                ':reason' => $data->reason,
                ':external_notes' => $data->external_notes ?? null,
                ':id' => $material_id
            ]);
            
            // Log the action
            $log_query = "INSERT INTO activity_log (user_id, action, description, timestamp) 
                         VALUES (?, 'send_outside', ?, NOW())";
            $log_stmt = $conn->prepare($log_query);
            $log_stmt->execute([2, "Material sent outside: " . $material['name'] . " to " . $data->sent_to_person]);
            
            $response['success'] = true;
            $response['message'] = "Material sent outside successfully!";
            $response['data'] = [
                'material_id' => $material_id,
                'material_code' => $material['material_code'],
                'name' => $material['name'],
                'status' => 'outside_institution',
                'sent_date' => date('Y-m-d')
            ];
            
        } catch (PDOException $e) {
            $response['message'] = "Database error: " . $e->getMessage();
            error_log("Send outside API error: " . $e->getMessage());
        }
        
    } else {
        $response['message'] = "Missing required fields";
    }
    
} else {
    $response['message'] = "Method not allowed. Use POST";
    http_response_code(405);
}

echo json_encode($response);
?>