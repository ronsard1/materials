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
        
        $query = "INSERT INTO workers (fname, lname, telephone, rank, department, soldier_role, specific_duty, email) 
                  VALUES (:fname, :lname, :telephone, :rank, :department, :soldier_role, :specific_duty, :email)";
        
        $stmt = $conn->prepare($query);
        $stmt->execute([
            ':fname' => $data->fname,
            ':lname' => $data->lname,
            ':telephone' => $data->telephone,
            ':rank' => $data->rank,
            ':department' => $data->department,
            ':soldier_role' => $data->soldier_role,
            ':specific_duty' => $data->specific_duty ?? null,
            ':email' => $data->email ?? null
        ]);
        
        $worker_id = $conn->lastInsertId();
        
        $response['success'] = true;
        $response['message'] = "Personnel added successfully";
        $response['data'] = array('worker_id' => $worker_id);
        
    } catch (PDOException $e) {
        $response['message'] = "Database error: " . $e->getMessage();
    }
}

echo json_encode($response);
?>