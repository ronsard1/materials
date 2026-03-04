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
    
    if (!empty($data->material_id)) {
        
        try {
            $database = new Database();
            $conn = $database->getConnection();
            
            $material_id = $data->material_id;
            $notes = isset($data->notes) ? $data->notes : '';
            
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
            
            // Update to taken status
            $update_query = "UPDATE materials SET 
                            status = 'taken_outside', 
                            taken_date = NOW(),
                            notes = CONCAT(COALESCE(notes, ''), '\nMarked as taken: ', NOW())
                            WHERE material_id = ?";
            
            $update_stmt = $conn->prepare($update_query);
            $update_stmt->execute([$material_id]);
            
            $response['success'] = true;
            $response['message'] = "Material marked as taken successfully!";
            $response['data'] = [
                'material_id' => $material_id,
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
    $response['message'] = "Method not allowed. Use POST";
    http_response_code(405);
}

echo json_encode($response);
?>