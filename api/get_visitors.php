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
    
    $status = isset($_GET['status']) ? $_GET['status'] : 'all';
    $date = isset($_GET['date']) ? $_GET['date'] : null;
    $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 50;
    $offset = isset($_GET['offset']) ? intval($_GET['offset']) : 0;
    
    // ✅ FIXED: Using CONCAT with fname, lname from users table
    $query = "
        SELECT v.*, 
               CONCAT(u.fname, ' ', u.lname) as gatekeeper_name,
               DATE(v.entry_time) as entry_date,
               TIME(v.entry_time) as entry_time_only,
               DATE(v.actual_exit_time) as exit_date,
               TIME(v.actual_exit_time) as exit_time_only
        FROM visitors v
        LEFT JOIN users u ON v.gatekeeper_id = u.userid
    ";
    
    $count_query = "SELECT COUNT(*) as total FROM visitors v";
    $params = [];
    $conditions = [];
    
    if ($status != 'all' && $status != 'null' && $status != '') {
        $conditions[] = "v.status = :status";
        $params[':status'] = $status;
    }
    
    if ($date) {
        $conditions[] = "DATE(v.entry_time) = :date";
        $params[':date'] = $date;
    }
    
    if (!empty($conditions)) {
        $query .= " WHERE " . implode(" AND ", $conditions);
        $count_query .= " WHERE " . implode(" AND ", $conditions);
    }
    
    $query .= " ORDER BY v.entry_time DESC LIMIT :limit OFFSET :offset";
    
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
    
    $visitors = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $current_time = new DateTime();
    foreach ($visitors as &$visitor) {
        if ($visitor['status'] == 'inside' && $visitor['expected_exit_time']) {
            $expected = new DateTime($visitor['expected_exit_time']);
            $visitor['is_overdue'] = $current_time > $expected;
        } else {
            $visitor['is_overdue'] = false;
        }
        
        // Format dates for Flutter
        if (!empty($visitor['entry_time'])) {
            $visitor['entry_time_formatted'] = date('Y-m-d H:i:s', strtotime($visitor['entry_time']));
        }
        if (!empty($visitor['actual_exit_time'])) {
            $visitor['exit_time_formatted'] = date('Y-m-d H:i:s', strtotime($visitor['actual_exit_time']));
        }
    }
    
    $response['success'] = true;
    $response['data'] = $visitors;
    $response['total'] = $total;
    $response['limit'] = $limit;
    $response['offset'] = $offset;
    
} catch (PDOException $e) {
    $response['success'] = false;
    $response['message'] = "Error: " . $e->getMessage();
    error_log("Get visitors API error: " . $e->getMessage());
}

echo json_encode($response);
?>