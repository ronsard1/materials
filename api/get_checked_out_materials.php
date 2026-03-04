<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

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
            m.*,
            c.fname as cadet_fname,
            c.lname as cadet_lname,
            c.rollno,
            c.number as cadet_telephone,
            mc.checkout_date,
            mc.expected_return_date,
            mc.purpose
        FROM materials m
        LEFT JOIN cadet c ON m.telephone = c.number
        LEFT JOIN material_checkouts mc ON m.material_id = mc.material_id
        WHERE m.status = 'checked_out'
        ORDER BY mc.checkout_date DESC
    ";
    
    $stmt = $conn->prepare($query);
    $stmt->execute();
    $materials = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($materials as &$material) {
        $material['cadet_name'] = ($material['cadet_fname'] ?? '') . ' ' . ($material['cadet_lname'] ?? '');
    }
    
    $response['success'] = true;
    $response['data'] = $materials;
    $response['count'] = count($materials);
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
}

echo json_encode($response);
?>