<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => null);

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $data = json_decode(file_get_contents("php://input"));
    
    try {
        $database = new Database();
        $conn = $database->getConnection();
        
        $query = "INSERT INTO vehicles (plate_number, vehicle_type, model, color, capacity, department) 
                  VALUES (:plate_number, :vehicle_type, :model, :color, :capacity, :department)";
        
        $stmt = $conn->prepare($query);
        $stmt->execute([
            ':plate_number' => $data->plate_number,
            ':vehicle_type' => $data->vehicle_type,
            ':model' => $data->model ?? null,
            ':color' => $data->color ?? null,
            ':capacity' => $data->capacity ?? 4,
            ':department' => $data->department ?? null
        ]);
        
        $vehicle_id = $conn->lastInsertId();
        
        $response['success'] = true;
        $response['message'] = "Vehicle added successfully";
        $response['data'] = array('vehicle_id' => $vehicle_id);
        
    } catch (PDOException $e) {
        $response['message'] = "Database error: " . $e->getMessage();
    }
}

echo json_encode($response);
?>