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

$response = array('success' => false, 'message' => '', 'data' => array(), 'stats' => array());

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    // Get statistics - MATCHING YOUR PHP CODE
    $stats_query = "
        SELECT 
            (SELECT COUNT(*) FROM soldiers_out WHERE DATE(exit_time) = CURDATE()) as today_soldiers_out,
            (SELECT COUNT(*) FROM soldiers_out WHERE status = 'outside') as soldiers_outside,
            (SELECT COUNT(*) FROM soldiers_out WHERE status = 'returned' AND DATE(actual_return_time) = CURDATE()) as soldiers_returned_today
    ";
    $stats_stmt = $conn->prepare($stats_query);
    $stats_stmt->execute();
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);
    
    // Get filter parameters
    $status = isset($_GET['status']) ? $_GET['status'] : 'all';
    $date = isset($_GET['date']) ? $_GET['date'] : null;
    
    // Build query - MATCHING YOUR PHP TABLE STRUCTURE
    $query = "
        SELECT 
            so.soldier_out_id,
            so.soldier_id,
            so.full_name,
            so.rank,
            so.unit,
            so.purpose,
            so.destination,
            so.materials_taken,
            so.vehicle_used,
            so.expected_return_time,
            so.actual_return_time,
            so.exit_time,
            so.return_gatekeeper_id,
            so.status,
            so.approval_officer,
            so.notes,
            CONCAT(u.fname, ' ', u.lname) as gatekeeper_name
        FROM soldiers_out so
        LEFT JOIN users u ON so.return_gatekeeper_id = u.userid
        WHERE 1=1
    ";
    
    $params = [];
    
    if ($status != 'all') {
        $query .= " AND so.status = :status";
        $params[':status'] = $status;
    }
    
    if ($date) {
        $query .= " AND DATE(so.exit_time) = :date";
        $params[':date'] = $date;
    }
    
    $query .= " ORDER BY so.exit_time DESC";
    
    $stmt = $conn->prepare($query);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    
    $soldiers_out = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Calculate overdue status - MATCHING YOUR PHP LOGIC
    $current_time = new DateTime();
    foreach ($soldiers_out as &$soldier) {
        $isOverdue = false;
        if ($soldier['status'] === 'outside' && !empty($soldier['expected_return_time'])) {
            $expectedDateTime = new DateTime($soldier['expected_return_time']);
            $isOverdue = $current_time > $expectedDateTime;
        }
        $soldier['is_overdue'] = $isOverdue;
        
        // Format times to match your PHP display
        if (!empty($soldier['exit_time'])) {
            $soldier['exit_time_formatted'] = date('h:i A', strtotime($soldier['exit_time']));
            $soldier['exit_date'] = date('Y-m-d', strtotime($soldier['exit_time']));
        }
        
        if (!empty($soldier['actual_return_time'])) {
            $soldier['return_time_formatted'] = date('h:i A', strtotime($soldier['actual_return_time']));
        }
        
        // Truncate materials if too long (matching your PHP)
        if (!empty($soldier['materials_taken']) && strlen($soldier['materials_taken']) > 50) {
            $soldier['materials_taken_short'] = substr($soldier['materials_taken'], 0, 50) . '...';
        }
    }
    
    $response['success'] = true;
    $response['data'] = $soldiers_out;
    $response['stats'] = $stats;
    $response['count'] = count($soldiers_out);
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    error_log("Get soldiers out API error: " . $e->getMessage());
}

echo json_encode($response);
?>