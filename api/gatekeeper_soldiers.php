<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT");
header("Access-Control-Allow-Headers: Content-Type");

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => null);

$database = new Database();
$conn = $database->getConnection();

// GET: List soldiers out
if ($_SERVER["REQUEST_METHOD"] == "GET") {
    $status = isset($_GET['status']) ? $_GET['status'] : 'all';
    
    $query = "SELECT so.*, u.full_name as gatekeeper_name FROM soldiers_out so 
              LEFT JOIN users u ON so.return_gatekeeper_id = u.userid";
    
    if ($status != 'all') {
        $query .= " WHERE so.status = :status";
    }
    
    $query .= " ORDER BY so.exit_time DESC LIMIT 100";
    
    try {
        $stmt = $conn->prepare($query);
        if ($status != 'all') {
            $stmt->bindParam(':status', $status);
        }
        $stmt->execute();
        $soldiers = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $response['success'] = true;
        $response['data'] = $soldiers;
    } catch (PDOException $e) {
        $response['message'] = "Error: " . $e->getMessage();
    }
}

// GET: Active soldiers for dropdown
if ($_SERVER["REQUEST_METHOD"] == "GET" && isset($_GET['active'])) {
    try {
        $soldiers = $conn->query("
            SELECT soldier_id, service_number, full_name, rank, unit 
            FROM soldiers 
            WHERE status = 'active' 
            ORDER BY full_name
        ")->fetchAll(PDO::FETCH_ASSOC);
        
        $response['success'] = true;
        $response['data'] = $soldiers;
    } catch (PDOException $e) {
        $response['message'] = "Error: " . $e->getMessage();
    }
}

// POST: Add soldier out
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $data = json_decode(file_get_contents("php://input"), true);
    
    try {
        $query = "INSERT INTO soldiers_out (soldier_id, full_name, rank, unit, purpose, destination, materials_taken, vehicle_used, expected_return_time, approval_officer, notes, status) 
                  VALUES (:soldier_id, :name, :rank, :unit, :purpose, :destination, :materials, :vehicle, :return_time, :officer, :notes, 'outside')";
        
        $stmt = $conn->prepare($query);
        $stmt->execute([
            ':soldier_id' => $data['soldier_id'],
            ':name' => $data['full_name'],
            ':rank' => $data['rank'],
            ':unit' => $data['unit'],
            ':purpose' => $data['purpose'],
            ':destination' => $data['destination'],
            ':materials' => $data['materials_taken'],
            ':vehicle' => $data['vehicle_used'],
            ':return_time' => $data['expected_return_time'],
            ':officer' => $data['approval_officer'],
            ':notes' => $data['notes']
        ]);
        
        $response['success'] = true;
        $response['message'] = "Soldier logged out successfully!";
        
    } catch (PDOException $e) {
        $response['message'] = "Error: " . $e->getMessage();
    }
}

// PUT: Check in soldier
if ($_SERVER["REQUEST_METHOD"] == "PUT") {
    $data = json_decode(file_get_contents("php://input"), true);
    
    try {
        $query = "UPDATE soldiers_out SET status = 'returned', actual_return_time = NOW(), return_gatekeeper_id = :gatekeeper_id, notes = CONCAT(COALESCE(notes, ''), '\nReturned: ', NOW(), ' - ', :notes) WHERE soldier_out_id = :id";
        
        $stmt = $conn->prepare($query);
        $stmt->execute([
            ':gatekeeper_id' => $data['gatekeeper_id'],
            ':notes' => $data['notes'],
            ':id' => $data['soldier_out_id']
        ]);
        
        $response['success'] = true;
        $response['message'] = "Soldier checked in successfully!";
        
    } catch (PDOException $e) {
        $response['message'] = "Error: " . $e->getMessage();
    }
}

echo json_encode($response);
?>