<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT");
header("Access-Control-Allow-Headers: Content-Type");

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => null);

$database = new Database();
$conn = $database->getConnection();

// GET: List visitors
if ($_SERVER["REQUEST_METHOD"] == "GET") {
    $status = isset($_GET['status']) ? $_GET['status'] : 'all';
    
    $query = "SELECT v.*, u.full_name as gatekeeper_name FROM visitors v 
              LEFT JOIN users u ON v.gatekeeper_id = u.userid";
    
    if ($status != 'all') {
        $query .= " WHERE v.status = :status";
    }
    
    $query .= " ORDER BY v.entry_time DESC LIMIT 100";
    
    try {
        $stmt = $conn->prepare($query);
        if ($status != 'all') {
            $stmt->bindParam(':status', $status);
        }
        $stmt->execute();
        $visitors = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $response['success'] = true;
        $response['data'] = $visitors;
    } catch (PDOException $e) {
        $response['message'] = "Error: " . $e->getMessage();
    }
}

// POST: Add visitor
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $data = json_decode(file_get_contents("php://input"), true);
    
    try {
        // Generate visitor code
        $visitor_count = $conn->query("SELECT COUNT(*) as count FROM visitors WHERE DATE(entry_time) = CURDATE()")->fetch()['count'];
        $visitor_code = 'VIS-' . date('Ymd') . '-' . str_pad($visitor_count + 1, 4, '0', STR_PAD_LEFT);
        
        $query = "INSERT INTO visitors (visitor_code, full_name, identification_type, identification_number, telephone, email, visiting_who, department, purpose, materials_entered, vehicle_details, expected_exit_time, notes, gatekeeper_id, status) 
                  VALUES (:code, :name, :id_type, :id_number, :tel, :email, :visiting, :dept, :purpose, :materials, :vehicle, :exit_time, :notes, :gatekeeper_id, 'inside')";
        
        $stmt = $conn->prepare($query);
        $stmt->execute([
            ':code' => $visitor_code,
            ':name' => $data['full_name'],
            ':id_type' => $data['identification_type'],
            ':id_number' => $data['identification_number'],
            ':tel' => $data['telephone'],
            ':email' => $data['email'],
            ':visiting' => $data['visiting_who'],
            ':dept' => $data['department'],
            ':purpose' => $data['purpose'],
            ':materials' => $data['materials_entered'],
            ':vehicle' => $data['vehicle_details'],
            ':exit_time' => $data['expected_exit_time'],
            ':notes' => $data['notes'],
            ':gatekeeper_id' => $data['gatekeeper_id']
        ]);
        
        $response['success'] = true;
        $response['message'] = "Visitor registered successfully! Code: $visitor_code";
        
    } catch (PDOException $e) {
        $response['message'] = "Error: " . $e->getMessage();
    }
}

// PUT: Check out visitor
if ($_SERVER["REQUEST_METHOD"] == "PUT") {
    $data = json_decode(file_get_contents("php://input"), true);
    
    try {
        $query = "UPDATE visitors SET status = 'checked_out', actual_exit_time = NOW(), checked_out_by = :checked_by, notes = CONCAT(COALESCE(notes, ''), '\nChecked out: ', NOW(), ' - ', :notes) WHERE visitor_id = :id";
        
        $stmt = $conn->prepare($query);
        $stmt->execute([
            ':checked_by' => $data['checked_by'],
            ':notes' => $data['notes'],
            ':id' => $data['visitor_id']
        ]);
        
        $response['success'] = true;
        $response['message'] = "Visitor checked out successfully!";
        
    } catch (PDOException $e) {
        $response['message'] = "Error: " . $e->getMessage();
    }
}

echo json_encode($response);
?>