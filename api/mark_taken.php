<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, PUT, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => null);

if ($_SERVER["REQUEST_METHOD"] == "POST" || $_SERVER["REQUEST_METHOD"] == "PUT") {
    
    $raw_input = file_get_contents("php://input");
    $data = json_decode($raw_input);
    
    if (!empty($data->material_id)) {
        
        try {
            $database = new Database();
            $conn = $database->getConnection();
            
            $material_id = $data->material_id;
            $notes = isset($data->notes) ? $data->notes : '';
            $confirmed_by = isset($data->confirmed_by) ? $data->confirmed_by : 'Gatekeeper';
            
            // Check if material exists and is outside
            $check_query = "SELECT * FROM materials WHERE material_id = ? AND status = 'outside_institution'";
            $check_stmt = $conn->prepare($check_query);
            $check_stmt->execute([$material_id]);
            $material = $check_stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$material) {
                $response['message'] = "Material not found or not in outside status";
                echo json_encode($response);
                exit;
            }
            
            // Update material status to taken
            $query = "UPDATE materials SET 
                      status = 'taken_outside', 
                      taken_date = NOW(),
                      notes = CONCAT(COALESCE(notes, ''), '\nConfirmed taken: ', NOW(), ' - ', :notes)
                      WHERE material_id = :id";
            
            $stmt = $conn->prepare($query);
            $stmt->execute([
                ':notes' => $notes,
                ':id' => $material_id
            ]);
            
            // Log the action
            $log_query = "INSERT INTO activity_log (user_id, action, description, timestamp) 
                         VALUES (?, 'mark_taken', ?, NOW())";
            $log_stmt = $conn->prepare($log_query);
            $log_stmt->execute([2, "Material confirmed taken: " . $material['name'] . " (" . $material['material_code'] . ")"]);
            
            $response['success'] = true;
            $response['message'] = "Material marked as taken successfully!";
            $response['data'] = [
                'material_id' => $material_id,
                'material_code' => $material['material_code'],
                'name' => $material['name'],
                'status' => 'taken_outside',
                'taken_date' => date('Y-m-d H:i:s')
            ];
            
        } catch (PDOException $e) {
            $response['message'] = "Database error: " . $e->getMessage();
            error_log("Mark taken API error: " . $e->getMessage());
        }
        
    } else {
        $response['message'] = "Material ID is required";
    }
    
} else {
    $response['message'] = "Method not allowed. Use POST or PUT";
    http_response_code(405);
}

echo json_encode($response);
?>