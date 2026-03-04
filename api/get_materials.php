<?php
// ✅ FIX CORS FOR FLUTTER WEB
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

$response = array('success' => false, 'message' => '', 'data' => array());

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    // Get filter parameters
    $status = isset($_GET['status']) ? $_GET['status'] : 'all';
    $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 100;
    $offset = isset($_GET['offset']) ? intval($_GET['offset']) : 0;
    
    // Base query with cadet information
    $query = "
        SELECT 
            m.material_id,
            m.material_code,
            m.name,
            m.description,
            m.size,
            m.quantity,
            m.barcode,
            m.supplier_name,
            m.supplier_contact,
            m.supplier_email,
            m.telephone,
            m.category,
            m.notes,
            m.registered_by,
            m.status,
            m.registered_date,
            m.sent_date,
            m.taken_date,
            m.sent_to_person,
            m.sent_to_contact,
            m.reason,
            m.external_notes,
            c.fname as cadet_fname,
            c.lname as cadet_lname,
            c.rollno,
            c.number as cadet_telephone,
            c.rank as cadet_rank
        FROM materials m
        LEFT JOIN cadet c ON m.telephone = c.number
    ";
    
    $count_query = "SELECT COUNT(*) as total FROM materials m";
    $params = [];
    
    // Apply status filter
    if ($status != 'all') {
        if ($status == 'available') {
            $query .= " WHERE (m.status IS NULL OR m.status = '' OR m.status = 'available')";
            $count_query .= " WHERE (status IS NULL OR status = '' OR status = 'available')";
        } else {
            $query .= " WHERE m.status = :status";
            $count_query .= " WHERE status = :status";
            $params[':status'] = $status;
        }
    }
    
    // Order by most recent first
    $query .= " ORDER BY m.registered_date DESC LIMIT :limit OFFSET :offset";
    
    // Get total count
    $count_stmt = $conn->prepare($count_query);
    foreach ($params as $key => $value) {
        $count_stmt->bindValue($key, $value);
    }
    $count_stmt->execute();
    $total = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
    
    // Get materials
    $stmt = $conn->prepare($query);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    
    $materials = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Format the data for Flutter app
    foreach ($materials as &$material) {
        // Set default status if null
        if (empty($material['status'])) {
            $material['status'] = 'available';
        }
        
        // Create cadet_name field
        if (!empty($material['cadet_fname'])) {
            $material['cadet_name'] = trim($material['cadet_fname'] . ' ' . $material['cadet_lname']);
        } else {
            $material['cadet_name'] = null;
        }
        
        // Format dates
        if (!empty($material['registered_date'])) {
            $material['registered_date_formatted'] = date('Y-m-d H:i:s', strtotime($material['registered_date']));
        }
        
        if (!empty($material['sent_date'])) {
            $material['sent_date_formatted'] = date('Y-m-d', strtotime($material['sent_date']));
        }
        
        if (!empty($material['taken_date'])) {
            $material['taken_date_formatted'] = date('Y-m-d H:i:s', strtotime($material['taken_date']));
        }
        
        // Add availability flag
        $material['is_available'] = ($material['status'] == 'available');
        $material['is_outside'] = ($material['status'] == 'outside_institution');
        $material['is_taken'] = ($material['status'] == 'taken_outside');
        
        // Remove raw cadet fields
        unset($material['cadet_fname']);
        unset($material['cadet_lname']);
    }
    
    $response['success'] = true;
    $response['message'] = 'Materials retrieved successfully';
    $response['data'] = $materials;
    $response['total'] = intval($total);
    $response['limit'] = $limit;
    $response['offset'] = $offset;
    
} catch (PDOException $e) {
    $response['success'] = false;
    $response['message'] = 'Database error: ' . $e->getMessage();
    error_log("Get materials API error: " . $e->getMessage());
}

echo json_encode($response);
?>