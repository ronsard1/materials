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
    
    $type = isset($_GET['type']) ? $_GET['type'] : 'out';
    $status = isset($_GET['status']) ? $_GET['status'] : 'all';
    $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 50;
    $offset = isset($_GET['offset']) ? intval($_GET['offset']) : 0;
    
    if ($type == 'active') {
        // ✅ FIXED: Get active soldiers from soldiers table
        $query = "
            SELECT soldier_id, service_number, 
                   full_name, 
                   rank, unit, 
                   status
            FROM soldiers 
            WHERE status = 'active' 
            ORDER BY full_name
        ";
        
        $stmt = $conn->prepare($query);
        $stmt->execute();
        $soldiers = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $response['success'] = true;
        $response['data'] = $soldiers;
        
    } else {
        // ✅ FIXED: Get soldiers out - using soldiers_out table structure
        $query = "
            SELECT so.*, 
                   CONCAT(u.fname, ' ', u.lname) as gatekeeper_name,
                   DATE(so.exit_time) as exit_date,
                   TIME(so.exit_time) as exit_time_only,
                   DATE(so.actual_return_time) as return_date,
                   TIME(so.actual_return_time) as return_time_only,
                   s.full_name as soldier_full_name,
                   s.service_number,
                   s.status as soldier_status
            FROM soldiers_out so
            LEFT JOIN users u ON so.return_gatekeeper_id = u.userid
            LEFT JOIN soldiers s ON so.soldier_id = s.soldier_id
        ";
        
        $count_query = "SELECT COUNT(*) as total FROM soldiers_out so";
        $params = [];
        $conditions = [];
        
        if ($status != 'all') {
            $conditions[] = "so.status = :status";
            $params[':status'] = $status;
        }
        
        if (!empty($conditions)) {
            $query .= " WHERE " . implode(" AND ", $conditions);
            $count_query .= " WHERE " . implode(" AND ", $conditions);
        }
        
        $query .= " ORDER BY so.exit_time DESC LIMIT :limit OFFSET :offset";
        
        $count_stmt = $conn->prepare($count_query);
        foreach ($params as $key => $value) {
            $count_stmt->bindValue($key, $value);
        }
        $count_stmt->execute();
        $total = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
        
        $stmt = $conn->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        
        $soldiers_out = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $current_time = new DateTime();
        foreach ($soldiers_out as &$soldier) {
            if ($soldier['status'] == 'outside' && $soldier['expected_return_time']) {
                $expected = new DateTime($soldier['expected_return_time']);
                $soldier['is_overdue'] = $current_time > $expected;
            } else {
                $soldier['is_overdue'] = false;
            }
        }
        
        $response['success'] = true;
        $response['data'] = $soldiers_out;
        $response['total'] = $total;
        $response['limit'] = $limit;
        $response['offset'] = $offset;
    }
    
} catch (PDOException $e) {
    $response['message'] = "Error: " . $e->getMessage();
    error_log("Get soldiers API error: " . $e->getMessage());
}

echo json_encode($response);
?>