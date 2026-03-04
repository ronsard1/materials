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

$response = array('success' => false, 'message' => '', 'data' => array());

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    $query = "
        SELECT 
            m.material_id,
            m.material_code,
            m.name,
            m.description,
            m.quantity,
            m.telephone,
            m.status,
            m.sent_date,
            m.taken_date,
            m.sent_to_person,
            m.sent_to_contact,
            m.reason,
            m.external_notes,
            c.fname as cadet_fname,
            c.lname as cadet_lname,
            c.rollno,
            c.number as cadet_phone,
            CONCAT(c.fname, ' ', c.lname) as cadet_name
        FROM materials m 
        LEFT JOIN cadet c ON m.telephone = c.number 
        WHERE m.status = 'taken_outside'
        ORDER BY m.taken_date DESC, m.sent_date DESC
    ";
    
    $stmt = $conn->prepare($query);
    $stmt->execute();
    $materials = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Format data for Flutter
    foreach ($materials as &$material) {
        $material['cadet_name'] = $material['cadet_name'] ?? 'Not Assigned';
        $material['sent_date_formatted'] = $material['sent_date'] 
            ? date('Y-m-d', strtotime($material['sent_date'])) 
            : null;
        $material['taken_date_formatted'] = $material['taken_date'] 
            ? date('Y-m-d H:i:s', strtotime($material['taken_date'])) 
            : null;
    }
    
    $response['success'] = true;
    $response['data'] = $materials;
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    error_log("Get taken materials API error: " . $e->getMessage());
}

echo json_encode($response);
?>