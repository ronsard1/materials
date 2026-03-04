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
    
    // Get filter parameters
    $date = isset($_GET['date']) ? $_GET['date'] : null;
    $scan_type = isset($_GET['scan_type']) ? $_GET['scan_type'] : 'all';
    $plate = isset($_GET['plate']) ? $_GET['plate'] : '';
    $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 100;
    $offset = isset($_GET['offset']) ? intval($_GET['offset']) : 0;
    
    // Build query
    $query = "
        SELECT 
            gs.scan_id,
            gs.scan_time,
            gs.scan_type,
            gs.notes as scan_notes,
            gs.scanned_by,
            gp.pass_id,
            gp.pass_number,
            gp.destination,
            gp.description as mission,
            gp.status as pass_status,
            gp.created_at as pass_created,
            gp.actual_time_out,
            gp.actual_return,
            v.vehicle_id,
            v.plate_number,
            v.vehicle_type,
            v.model,
            v.color,
            v.status as vehicle_status,
            CONCAT(d.fname, ' ', d.lname) as driver_name,
            d.rank as driver_rank,
            CONCAT(o.fname, ' ', o.lname) as officer_name,
            o.rank as officer_rank,
            TIMEDIFF(gs.scan_time, gp.actual_time_out) as time_since_exit,
            CASE 
                WHEN gs.scan_type = 'out' AND gp.actual_return IS NULL THEN 'Outside'
                WHEN gs.scan_type = 'out' AND gp.actual_return IS NOT NULL THEN 'Returned'
                WHEN gs.scan_type = 'in' THEN 'Completed'
                ELSE gp.status
            END as trip_status
        FROM gate_scans gs
        INNER JOIN gate_passes gp ON gs.pass_id = gp.pass_id
        LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
        LEFT JOIN workers d ON gp.driver_id = d.worker_id
        LEFT JOIN workers o ON gp.officer_id = o.worker_id
        WHERE 1=1
    ";
    
    $count_query = "
        SELECT COUNT(*) as total 
        FROM gate_scans gs
        INNER JOIN gate_passes gp ON gs.pass_id = gp.pass_id
        WHERE 1=1
    ";
    
    $params = [];
    
    // Apply date filter
    if ($date) {
        $query .= " AND DATE(gs.scan_time) = :date";
        $count_query .= " AND DATE(gs.scan_time) = :date";
        $params[':date'] = $date;
    }
    
    // Apply scan type filter
    if ($scan_type != 'all') {
        if ($scan_type == 'completed') {
            $query .= " AND gs.scan_type = 'in' AND gp.actual_time_out IS NOT NULL AND gp.actual_return IS NOT NULL";
            $count_query .= " AND gs.scan_type = 'in' AND gp.actual_time_out IS NOT NULL AND gp.actual_return IS NOT NULL";
        } else {
            $query .= " AND gs.scan_type = :scan_type";
            $count_query .= " AND gs.scan_type = :scan_type";
            $params[':scan_type'] = $scan_type;
        }
    }
    
    // Apply plate number search
    if (!empty($plate)) {
        $query .= " AND v.plate_number LIKE :plate";
        $count_query .= " AND v.plate_number LIKE :plate";
        $params[':plate'] = '%' . $plate . '%';
    }
    
    // Add ordering and pagination
    $query .= " ORDER BY gs.scan_time DESC LIMIT :limit OFFSET :offset";
    
    // Get total count
    $count_stmt = $conn->prepare($count_query);
    foreach ($params as $key => $value) {
        $count_stmt->bindValue($key, $value);
    }
    $count_stmt->execute();
    $total = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
    
    // Get scans
    $stmt = $conn->prepare($query);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    
    $scans = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get statistics for today
    $stats_query = "
        SELECT 
            (SELECT COUNT(DISTINCT gs.scan_id) 
             FROM gate_scans gs 
             WHERE DATE(gs.scan_time) = CURDATE() AND gs.scan_type = 'out') as scanned_out_today,
             
            (SELECT COUNT(DISTINCT gs.scan_id) 
             FROM gate_scans gs 
             WHERE DATE(gs.scan_time) = CURDATE() AND gs.scan_type = 'in') as scanned_in_today,
             
            (SELECT COUNT(DISTINCT gp.pass_id) 
             FROM gate_passes gp 
             WHERE gp.status = 'outside') as vehicles_outside,
             
            (SELECT COUNT(DISTINCT gp.pass_id) 
             FROM gate_passes gp 
             JOIN gate_scans gs_out ON gp.pass_id = gs_out.pass_id AND gs_out.scan_type = 'out'
             LEFT JOIN gate_scans gs_in ON gp.pass_id = gs_in.pass_id AND gs_in.scan_type = 'in'
             WHERE gs_in.scan_id IS NULL) as active_trips,
             
            (SELECT COUNT(DISTINCT gp.pass_id) 
             FROM gate_passes gp 
             JOIN gate_scans gs_out ON gp.pass_id = gs_out.pass_id AND gs_out.scan_type = 'out'
             JOIN gate_scans gs_in ON gp.pass_id = gs_in.pass_id AND gs_in.scan_type = 'in'
             WHERE DATE(gs_out.scan_time) = CURDATE()) as completed_trips_today,
             
            (SELECT AVG(TIMESTAMPDIFF(MINUTE, gp.actual_time_out, gp.actual_return))
             FROM gate_passes gp
             WHERE gp.actual_time_out IS NOT NULL 
             AND gp.actual_return IS NOT NULL
             AND DATE(gp.actual_time_out) = CURDATE()) as avg_trip_duration,
             
            (SELECT v.plate_number 
             FROM vehicles v
             JOIN gate_passes gp ON v.vehicle_id = gp.vehicle_id
             JOIN gate_scans gs ON gp.pass_id = gs.pass_id
             WHERE gs.scan_type = 'out'
             AND gp.status = 'outside'
             ORDER BY gs.scan_time DESC
             LIMIT 1) as last_vehicle_out,
             
            (SELECT TIME(gs.scan_time) 
             FROM gate_scans gs
             WHERE gs.scan_type = 'out'
             ORDER BY gs.scan_time DESC
             LIMIT 1) as last_exit_time,
             
            (SELECT TIME(gs.scan_time) 
             FROM gate_scans gs
             WHERE gs.scan_type = 'in'
             ORDER BY gs.scan_time DESC
             LIMIT 1) as last_entry_time
    ";
    
    $stats_stmt = $conn->prepare($stats_query);
    $stats_stmt->execute();
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);
    
    // Get recent activity timeline
    $timeline_query = "
        (SELECT 
            'exit' as event_type,
            gs.scan_time as event_time,
            v.plate_number,
            v.vehicle_type,
            gp.destination,
            CONCAT(d.fname, ' ', d.lname) as driver_name,
            'Vehicle Exited' as description
        FROM gate_scans gs
        JOIN gate_passes gp ON gs.pass_id = gp.pass_id
        JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
        LEFT JOIN workers d ON gp.driver_id = d.worker_id
        WHERE gs.scan_type = 'out'
        ORDER BY gs.scan_time DESC
        LIMIT 5)
        
        UNION ALL
        
        (SELECT 
            'entry' as event_type,
            gs.scan_time as event_time,
            v.plate_number,
            v.vehicle_type,
            gp.destination,
            CONCAT(d.fname, ' ', d.lname) as driver_name,
            'Vehicle Returned' as description
        FROM gate_scans gs
        JOIN gate_passes gp ON gs.pass_id = gp.pass_id
        JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
        LEFT JOIN workers d ON gp.driver_id = d.worker_id
        WHERE gs.scan_type = 'in'
        ORDER BY gs.scan_time DESC
        LIMIT 5)
        
        ORDER BY event_time DESC
        LIMIT 10
    ";
    
    $timeline_stmt = $conn->prepare($timeline_query);
    $timeline_stmt->execute();
    $timeline = $timeline_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get vehicle type distribution
    $vehicle_types_query = "
        SELECT 
            v.vehicle_type,
            COUNT(DISTINCT v.vehicle_id) as total,
            SUM(CASE WHEN v.status = 'available' THEN 1 ELSE 0 END) as available,
            SUM(CASE WHEN v.status = 'outside' THEN 1 ELSE 0 END) as outside
        FROM vehicles v
        GROUP BY v.vehicle_type
        ORDER BY total DESC
    ";
    
    $vehicle_types_stmt = $conn->prepare($vehicle_types_query);
    $vehicle_types_stmt->execute();
    $vehicle_types = $vehicle_types_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Format the response
    foreach ($scans as &$scan) {
        // Format times
        if ($scan['scan_time']) {
            $scan['scan_date'] = date('Y-m-d', strtotime($scan['scan_time']));
            $scan['scan_time_only'] = date('H:i:s', strtotime($scan['scan_time']));
            $scan['scan_time_formatted'] = date('d/m/Y H:i:s', strtotime($scan['scan_time']));
        }
        
        if ($scan['actual_time_out']) {
            $scan['exit_date'] = date('Y-m-d', strtotime($scan['actual_time_out']));
            $scan['exit_time'] = date('H:i:s', strtotime($scan['actual_time_out']));
        }
        
        if ($scan['actual_return']) {
            $scan['return_date'] = date('Y-m-d', strtotime($scan['actual_return']));
            $scan['return_time'] = date('H:i:s', strtotime($scan['actual_return']));
        }
        
        // Calculate trip duration
        if ($scan['actual_time_out'] && $scan['actual_return']) {
            $start = new DateTime($scan['actual_time_out']);
            $end = new DateTime($scan['actual_return']);
            $interval = $start->diff($end);
            $scan['trip_duration'] = $interval->format('%h hours %i minutes');
            $scan['trip_duration_minutes'] = ($interval->days * 24 * 60) + ($interval->h * 60) + $interval->i;
        } else {
            $scan['trip_duration'] = null;
            $scan['trip_duration_minutes'] = null;
        }
        
        // Set status badge class
        switch ($scan['trip_status']) {
            case 'Outside':
                $scan['status_class'] = 'warning';
                break;
            case 'Returned':
                $scan['status_class'] = 'success';
                break;
            case 'Completed':
                $scan['status_class'] = 'info';
                break;
            default:
                $scan['status_class'] = 'secondary';
        }
    }
    
    $response['success'] = true;
    $response['data'] = [
        'scans' => $scans,
        'stats' => $stats,
        'timeline' => $timeline,
        'vehicle_types' => $vehicle_types,
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'filters' => [
            'date' => $date,
            'scan_type' => $scan_type,
            'plate' => $plate
        ]
    ];
    
} catch (PDOException $e) {
    $response['message'] = "Database error: " . $e->getMessage();
    error_log("Get vehicle scans API error: " . $e->getMessage());
}

echo json_encode($response);
?>