<?php
// ✅ FIX CORS HEADERS - Place at VERY TOP
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Credentials: true");
header("Content-Type: application/json; charset=UTF-8");

// ✅ Handle preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => null);

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    $raw_input = file_get_contents("php://input");
    $data = json_decode($raw_input);
    
    if (!empty($data->full_name) && !empty($data->identification_type) && 
        !empty($data->identification_number) && !empty($data->visiting_who) && 
        !empty($data->purpose) && !empty($data->expected_exit_time)) {
        
        try {
            $database = new Database();
            $conn = $database->getConnection();
            
            // Generate visitor code
            $visitor_count = $conn->query("SELECT COUNT(*) as count FROM visitors WHERE DATE(entry_time) = CURDATE()")->fetch()['count'];
            $visitor_code = 'VIS-' . date('Ymd') . '-' . str_pad($visitor_count + 1, 4, '0', STR_PAD_LEFT);
            
            $gatekeeper_id = isset($data->gatekeeper_id) ? $data->gatekeeper_id : 2;
            
            $query = "INSERT INTO visitors (
                visitor_code, full_name, identification_type, identification_number, 
                telephone, email, visiting_who, department, purpose, materials_entered, 
                vehicle_details, expected_exit_time, notes, gatekeeper_id, status, entry_time
            ) VALUES (
                :code, :name, :id_type, :id_number, :tel, :email, :visiting, :dept, 
                :purpose, :materials, :vehicle, :exit_time, :notes, :gatekeeper_id, 'inside', NOW()
            )";
            
            $stmt = $conn->prepare($query);
            $stmt->execute([
                ':code' => $visitor_code,
                ':name' => $data->full_name,
                ':id_type' => $data->identification_type,
                ':id_number' => $data->identification_number,
                ':tel' => $data->telephone ?? null,
                ':email' => $data->email ?? null,
                ':visiting' => $data->visiting_who,
                ':dept' => $data->department ?? null,
                ':purpose' => $data->purpose,
                ':materials' => $data->materials_entered ?? null,
                ':vehicle' => $data->vehicle_details ?? null,
                ':exit_time' => $data->expected_exit_time,
                ':notes' => $data->notes ?? null,
                ':gatekeeper_id' => $gatekeeper_id
            ]);
            
            $visitor_id = $conn->lastInsertId();
            
            $response['success'] = true;
            $response['message'] = "Visitor registered successfully!";
            $response['data'] = [
                'visitor_id' => $visitor_id,
                'visitor_code' => $visitor_code
            ];
            
        } catch (PDOException $e) {
            $response['message'] = "Database error: " . $e->getMessage();
            error_log("Add visitor API error: " . $e->getMessage());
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