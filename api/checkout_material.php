<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Credentials: true");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}
require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => null);

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $data = json_decode(file_get_contents("php://input"));
    
    if (!empty($data->material_id) && !empty($data->cadet_telephone)) {
        try {
            $database = new Database();
            $conn = $database->getConnection();
            
            // Check if material exists and is available
            $check_material = $conn->prepare("SELECT * FROM materials WHERE material_id = ? AND (status IS NULL OR status = '' OR status = 'available')");
            $check_material->execute([$data->material_id]);
            $material = $check_material->fetch(PDO::FETCH_ASSOC);
            
            if (!$material) {
                $response['message'] = "Material not available";
                echo json_encode($response);
                exit;
            }
            
            // Find cadet by telephone
            $cadet_query = "SELECT cadetid, fname, lname FROM cadet WHERE number = ?";
            $cadet_stmt = $conn->prepare($cadet_query);
            $cadet_stmt->execute([$data->cadet_telephone]);
            $cadet = $cadet_stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$cadet) {
                $response['message'] = "Cadet not found with this telephone";
                echo json_encode($response);
                exit;
            }
            
            // Update material status
            $update_query = "UPDATE materials SET status = 'checked_out', telephone = :telephone, checkout_date = NOW() WHERE material_id = :material_id";
            $update_stmt = $conn->prepare($update_query);
            $update_stmt->execute([
                ':telephone' => $data->cadet_telephone,
                ':material_id' => $data->material_id
            ]);
            
            // Record checkout
            $checkout_query = "INSERT INTO material_checkouts (material_id, cadet_id, purpose, expected_return_date, checkout_date) 
                              VALUES (:material_id, :cadet_id, :purpose, DATE_ADD(NOW(), INTERVAL 7 DAY), NOW())";
            $checkout_stmt = $conn->prepare($checkout_query);
            $checkout_stmt->execute([
                ':material_id' => $data->material_id,
                ':cadet_id' => $cadet['cadetid'],
                ':purpose' => $data->purpose ?? 'General checkout'
            ]);
            
            $response['success'] = true;
            $response['message'] = "Material checked out to " . $cadet['fname'] . " " . $cadet['lname'];
            $response['data'] = array(
                'material_id' => $data->material_id,
                'cadet_name' => $cadet['fname'] . ' ' . $cadet['lname'],
                'checkout_date' => date('Y-m-d H:i:s')
            );
            
        } catch (PDOException $e) {
            $response['message'] = "Database error: " . $e->getMessage();
        }
    } else {
        $response['message'] = "Material ID and cadet telephone required";
    }
} else {
    $response['message'] = "Method not allowed";
}

echo json_encode($response);
?>