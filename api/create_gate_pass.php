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
    
    try {
        $database = new Database();
        $conn = $database->getConnection();
        
        // Generate unique pass number
        $pass_number = "GP" . date('YmdHis') . rand(100, 999);
        
        $query = "INSERT INTO gate_passes (pass_number, vehicle_id, driver_id, officer_id, purpose, description, destination, time_out, expected_return, created_by, status) 
                  VALUES (:pass_number, :vehicle_id, :driver_id, :officer_id, :purpose, :description, :destination, :time_out, :expected_return, :created_by, 'approved')";
        
        $stmt = $conn->prepare($query);
        $stmt->execute([
            ':pass_number' => $pass_number,
            ':vehicle_id' => $data->vehicle_id,
            ':driver_id' => $data->driver_id,
            ':officer_id' => $data->officer_id,
            ':purpose' => $data->purpose,
            ':description' => $data->description,
            ':destination' => $data->destination,
            ':time_out' => $data->time_out,
            ':expected_return' => $data->expected_return,
            ':created_by' => $data->user_id ?? 1
        ]);
        
        $pass_id = $conn->lastInsertId();
        
        // Generate QR code data
        $qr_data = "GATEPASS:" . $pass_number . ":" . $pass_id . ":" . $data->vehicle_id;
        
        $update_qr = "UPDATE gate_passes SET qr_code = :qr_code WHERE pass_id = :pass_id";
        $stmt2 = $conn->prepare($update_qr);
        $stmt2->execute([
            ':qr_code' => $qr_data,
            ':pass_id' => $pass_id
        ]);
        
        $response['success'] = true;
        $response['message'] = "Gate pass created successfully";
        $response['data'] = array(
            'pass_id' => $pass_id,
            'pass_number' => $pass_number,
            'qr_data' => $qr_data
        );
        
    } catch (PDOException $e) {
        $response['message'] = "Database error: " . $e->getMessage();
    }
} else {
    $response['message'] = "Method not allowed";
}

echo json_encode($response);
?>