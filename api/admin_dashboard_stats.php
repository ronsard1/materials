<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => array());

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    // Get all statistics
    $total_materials = $conn->query("SELECT COUNT(*) as count FROM materials")->fetch()['count'];
    $total_available = $conn->query("SELECT COUNT(*) as count FROM materials WHERE status IS NULL OR status = 'available' OR status = ''")->fetch()['count'];
    $total_checked_out = $conn->query("SELECT COUNT(*) as count FROM materials WHERE status = 'checked_out'")->fetch()['count'];
    $total_outside = $conn->query("SELECT COUNT(*) as count FROM materials WHERE status = 'outside_institution'")->fetch()['count'];
    
    // Vehicle stats
    $active_passes = $conn->query("
        SELECT COUNT(DISTINCT gs.pass_id) as count 
        FROM gate_scans gs 
        WHERE gs.scan_type = 'out' 
        AND gs.pass_id NOT IN (SELECT pass_id FROM gate_scans WHERE scan_type = 'in')
    ")->fetch()['count'];

    $approved_passes = $conn->query("
        SELECT COUNT(*) as count 
        FROM gate_passes 
        WHERE status = 'approved' 
        AND pass_id NOT IN (SELECT pass_id FROM gate_scans WHERE scan_type = 'out')
    ")->fetch()['count'];

    $returned_passes = $conn->query("
        SELECT COUNT(DISTINCT gs.pass_id) as count 
        FROM gate_scans gs 
        WHERE gs.scan_type = 'in'
    ")->fetch()['count'];
    
    // Personnel stats
    $total_workers = $conn->query("SELECT COUNT(*) as count FROM workers WHERE status = 'active'")->fetch()['count'];
    $total_vehicles = $conn->query("SELECT COUNT(*) as count FROM vehicles")->fetch()['count'];
    $total_cadets = $conn->query("SELECT COUNT(*) as count FROM cadet")->fetch()['count'];
    
    // Recent activities
    $recent_activities = $conn->query("
        (SELECT 'checkout' as type, material_id, checkout_date as date, 'Material Checked Out' as description 
         FROM material_checkouts 
         WHERE checkout_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
         ORDER BY checkout_date DESC 
         LIMIT 10)
        UNION ALL
        (SELECT 'return' as type, material_id, return_date as date, 'Material Returned' as description 
         FROM material_checkouts 
         WHERE return_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY) 
         AND status = 'returned'
         ORDER BY return_date DESC 
         LIMIT 10)
        ORDER BY date DESC 
        LIMIT 15
    ")->fetchAll(PDO::FETCH_ASSOC);
    
    $response['success'] = true;
    $response['data'] = array(
        'materials' => array(
            'total' => $total_materials,
            'available' => $total_available,
            'checked_out' => $total_checked_out,
            'outside' => $total_outside
        ),
        'vehicles' => array(
            'active_passes' => $active_passes,
            'approved_passes' => $approved_passes,
            'returned_passes' => $returned_passes,
            'total_vehicles' => $total_vehicles
        ),
        'personnel' => array(
            'total_workers' => $total_workers,
            'total_cadets' => $total_cadets
        ),
        'recent_activities' => $recent_activities
    );
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
}

echo json_encode($response);
?>