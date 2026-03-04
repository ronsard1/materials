<?php
// ✅ FIX CORS HEADERS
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

// ✅ Allow both POST and PUT methods
if ($_SERVER["REQUEST_METHOD"] == "POST" || $_SERVER["REQUEST_METHOD"] == "PUT") {
    
    // Get JSON input
    $raw_input = file_get_contents("php://input");
    $data = json_decode($raw_input);
    
    if (!empty($data->visitor_id)) {
        
        try {
            $database = new Database();
            $conn = $database->getConnection();
            
            $visitor_id = $data->visitor_id;
            $checked_by = isset($data->checked_by) ? $data->checked_by : 'Gatekeeper';
            $gatekeeper_id = isset($data->gatekeeper_id) ? $data->gatekeeper_id : 2;
            $notes = isset($data->notes) ? $data->notes : '';
            
            // ✅ Check if visitor exists and is inside
            $check_query = "SELECT * FROM visitors WHERE visitor_id = ? AND status = 'inside'";
            $check_stmt = $conn->prepare($check_query);
            $check_stmt->execute([$visitor_id]);
            $visitor = $check_stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$visitor) {
                $response['message'] = "Visitor not found or already checked out";
                echo json_encode($response);
                exit;
            }
            
            // ✅ Update visitor status to checked_out
            $query = "UPDATE visitors SET 
                      status = 'checked_out', 
                      actual_exit_time = NOW(), 
                      checked_out_by = :checked_by,
                      notes = CONCAT(COALESCE(notes, ''), '\nChecked out: ', NOW(), ' - ', :notes)
                      WHERE visitor_id = :id";
            
            $stmt = $conn->prepare($query);
            $stmt->execute([
                ':checked_by' => $checked_by,
                ':notes' => $notes,
                ':id' => $visitor_id
            ]);
            
            // ✅ Get updated visitor details
            $get_query = "SELECT v.*, CONCAT(u.fname, ' ', u.lname) as gatekeeper_name 
                         FROM visitors v 
                         LEFT JOIN users u ON v.gatekeeper_id = u.userid 
                         WHERE v.visitor_id = ?";
            $get_stmt = $conn->prepare($get_query);
            $get_stmt->execute([$visitor_id]);
            $updated_visitor = $get_stmt->fetch(PDO::FETCH_ASSOC);
            
            $response['success'] = true;
            $response['message'] = "Visitor checked out successfully!";
            $response['data'] = $updated_visitor;
            
        } catch (PDOException $e) {
            $response['message'] = "Database error: " . $e->getMessage();
            error_log("Checkout visitor API error: " . $e->getMessage());
        }
        
    } else {
        $response['message'] = "Visitor ID is required";
    }
    
} else {
    $response['message'] = "Method not allowed. Use POST or PUT";
    http_response_code(405);
}

echo json_encode($response);
?>