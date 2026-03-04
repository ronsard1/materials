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
    
    // Get user ID from session or token - for now using gatekeeper ID 2 (from your login)
    $user_id = 2; // You should get this from auth token
    
    // Get user details
    $user_query = "SELECT userid, fname, lname, email, role FROM users WHERE userid = ?";
    $user_stmt = $conn->prepare($user_query);
    $user_stmt->execute([$user_id]);
    $user = $user_stmt->fetch(PDO::FETCH_ASSOC);
    
    // Materials Stats
    $materials_query = "
        SELECT 
            (SELECT COUNT(*) FROM materials) as total_materials,
            (SELECT COUNT(*) FROM materials WHERE registered_by = ?) as my_materials,
            (SELECT COUNT(*) FROM materials WHERE DATE(registered_date) = CURDATE()) as today_materials,
            (SELECT COUNT(*) FROM materials WHERE status = 'outside_institution') as outside_pending,
            (SELECT COUNT(*) FROM materials WHERE status = 'taken_outside') as outside_taken,
            (SELECT COUNT(*) FROM materials WHERE status = 'available' OR status IS NULL OR status = '') as available_materials
    ";
    $materials_stmt = $conn->prepare($materials_query);
    $materials_stmt->execute([$user['fname'] . ' ' . $user['lname']]);
    $materials_stats = $materials_stmt->fetch(PDO::FETCH_ASSOC);
    
    // People Stats (Visitors & Soldiers)
    $people_query = "
        SELECT 
            (SELECT COUNT(*) FROM visitors) as total_visitors,
            (SELECT COUNT(*) FROM visitors WHERE status = 'inside') as visitors_inside,
            (SELECT COUNT(*) FROM visitors WHERE DATE(entry_time) = CURDATE()) as today_visitors,
            (SELECT COUNT(*) FROM visitors WHERE status = 'checked_out') as visitors_checked_out,
            (SELECT COUNT(*) FROM soldiers_out WHERE DATE(exit_time) = CURDATE()) as today_soldiers_out,
            (SELECT COUNT(*) FROM soldiers_out WHERE status = 'outside') as soldiers_outside,
            (SELECT COUNT(*) FROM soldiers_out WHERE status = 'returned' AND DATE(actual_return_time) = CURDATE()) as soldiers_returned_today,
            (SELECT COUNT(*) FROM soldiers WHERE status = 'active') as active_soldiers
    ";
    $people_stmt = $conn->prepare($people_query);
    $people_stmt->execute();
    $people_stats = $people_stmt->fetch(PDO::FETCH_ASSOC);
    
    // Vehicle Stats
    $vehicle_query = "
        SELECT 
            (SELECT COUNT(*) FROM vehicles) as total_vehicles,
            (SELECT COUNT(*) FROM vehicles WHERE status = 'available') as available_vehicles,
            (SELECT COUNT(*) FROM vehicles WHERE status = 'outside') as outside_vehicles,
            (SELECT COUNT(*) FROM gate_passes WHERE DATE(created_at) = CURDATE()) as today_passes,
            (SELECT COUNT(*) FROM gate_passes WHERE status = 'outside') as active_passes
    ";
    $vehicle_stmt = $conn->prepare($vehicle_query);
    $vehicle_stmt->execute();
    $vehicle_stats = $vehicle_stmt->fetch(PDO::FETCH_ASSOC);
    
    // Recent Activity
    $activity_query = "
        (SELECT 
            'visitor' as type,
            visitor_code as code,
            full_name as name,
            'Entered institution' as activity,
            entry_time as timestamp,
            CONCAT('Visitor ', full_name, ' entered to visit ', visiting_who) as description,
            status
        FROM visitors 
        ORDER BY entry_time DESC 
        LIMIT 5)
        
        UNION ALL
        
        (SELECT 
            'soldier' as type,
            '' as code,
            full_name as name,
            CASE WHEN status = 'outside' THEN 'Went outside' ELSE 'Returned' END as activity,
            CASE WHEN status = 'outside' THEN exit_time ELSE actual_return_time END as timestamp,
            CONCAT('Soldier ', full_name, ' ', 
                CASE WHEN status = 'outside' THEN 'went to ' ELSE 'returned from ' END, 
                destination) as description,
            status
        FROM soldiers_out 
        ORDER BY exit_time DESC 
        LIMIT 5)
        
        ORDER BY timestamp DESC 
        LIMIT 10
    ";
    $activity_stmt = $conn->prepare($activity_query);
    $activity_stmt->execute();
    $recent_activity = $activity_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Recent Scans
    $scans_query = "
        SELECT gs.*, gp.pass_number, v.plate_number, v.vehicle_type,
               TIME(gs.scan_time) as scan_time_only,
               DATE(gs.scan_time) as scan_date
        FROM gate_scans gs
        LEFT JOIN gate_passes gp ON gs.pass_id = gp.pass_id
        LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
        ORDER BY gs.scan_time DESC
        LIMIT 10
    ";
    $scans_stmt = $conn->prepare($scans_query);
    $scans_stmt->execute();
    $recent_scans = $scans_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Category Stats for Charts
    $category_query = "
        SELECT category, COUNT(*) as count 
        FROM materials 
        WHERE category IS NOT NULL AND category != ''
        GROUP BY category 
        ORDER BY count DESC
        LIMIT 10
    ";
    $category_stmt = $conn->prepare($category_query);
    $category_stmt->execute();
    $category_stats = $category_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $response['success'] = true;
    $response['data'] = [
        'user' => $user,
        'materials' => $materials_stats,
        'people' => $people_stats,
        'vehicles' => $vehicle_stats,
        'recent_activity' => $recent_activity,
        'recent_scans' => $recent_scans,
        'category_stats' => $category_stats
    ];
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    error_log("Dashboard API error: " . $e->getMessage());
}

echo json_encode($response);
?>