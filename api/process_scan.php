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

$response = array('success' => false, 'message' => '', 'data' => null);

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    $raw_input = file_get_contents("php://input");
    $data = json_decode($raw_input);
    
    if (empty($data->qr_data) || empty($data->scan_type)) {
        $response['message'] = "QR data and scan type are required";
        echo json_encode($response);
        exit;
    }
    
    try {
        $database = new Database();
        $conn = $database->getConnection();
        
        $qr_data = $data->qr_data;
        $scan_type = $data->scan_type;
        $scanned_by = $data->scanned_by ?? 'Gatekeeper';
        $gatekeeper_id = $data->gatekeeper_id ?? 2;
        
        // Parse QR data - can be direct pass number or QR code
        $pass_id = null;
        $pass_number = null;
        $vehicle_id = null;
        
        // Check if it's a direct gate pass number (GP followed by numbers)
        if (preg_match('/^GP\d+$/', $qr_data)) {
            $pass_number = $qr_data;
            
            $pass_query = "SELECT * FROM gate_passes WHERE pass_number = ?";
            $pass_stmt = $conn->prepare($pass_query);
            $pass_stmt->execute([$pass_number]);
            $gate_pass = $pass_stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($gate_pass) {
                $pass_id = $gate_pass['pass_id'];
                $vehicle_id = $gate_pass['vehicle_id'];
            }
        }
        // Format: GATEPASS:PASS_NUMBER:PASS_ID:VEHICLE_ID
        elseif (strpos($qr_data, 'GATEPASS:') === 0) {
            $qr_parts = explode(':', $qr_data);
            if (count($qr_parts) >= 4) {
                $pass_number = $qr_parts[1];
                $pass_id = $qr_parts[2];
                $vehicle_id = $qr_parts[3];
                
                $pass_query = "SELECT * FROM gate_passes WHERE pass_id = ?";
                $pass_stmt = $conn->prepare($pass_query);
                $pass_stmt->execute([$pass_id]);
                $gate_pass = $pass_stmt->fetch(PDO::FETCH_ASSOC);
            }
        }
        
        if (!$pass_id || !$gate_pass) {
            $response['message'] = "Invalid or expired gate pass";
            echo json_encode($response);
            exit;
        }
        
        // Check if already scanned for this type
        $check_query = "SELECT * FROM gate_scans WHERE pass_id = ? AND scan_type = ?";
        $check_stmt = $conn->prepare($check_query);
        $check_stmt->execute([$pass_id, $scan_type]);
        
        if ($check_stmt->rowCount() > 0) {
            $response['message'] = "Gate pass already scanned for " . ($scan_type == 'out' ? 'exit' : 'return');
            $response['already_scanned'] = true;
            echo json_encode($response);
            exit;
        }
        
        // Process OUT scan
        if ($scan_type == 'out') {
            // Check if vehicle is already outside
            $vehicle_check = $conn->prepare("SELECT status FROM vehicles WHERE vehicle_id = ?");
            $vehicle_check->execute([$vehicle_id]);
            $vehicle = $vehicle_check->fetch(PDO::FETCH_ASSOC);
            
            if ($vehicle && $vehicle['status'] == 'outside') {
                $response['message'] = "Vehicle already marked as outside";
                echo json_encode($response);
                exit;
            }
            
            // Record exit scan
            $scan_query = "INSERT INTO gate_scans (pass_id, scan_type, scanned_by, notes, scan_time) 
                           VALUES (?, 'out', ?, 'Mobile scan - Vehicle exited institution', NOW())";
            $scan_stmt = $conn->prepare($scan_query);
            $scan_stmt->execute([$pass_id, $scanned_by]);
            
            // Update gate pass status
            $update_pass = "UPDATE gate_passes SET status = 'outside', actual_time_out = NOW() WHERE pass_id = ?";
            $update_stmt = $conn->prepare($update_pass);
            $update_stmt->execute([$pass_id]);
            
            // Update vehicle status
            if ($vehicle_id) {
                $update_vehicle = "UPDATE vehicles SET status = 'outside' WHERE vehicle_id = ?";
                $vehicle_stmt = $conn->prepare($update_vehicle);
                $vehicle_stmt->execute([$vehicle_id]);
            }
            
            $response['message'] = "Vehicle exit recorded successfully!";
            
        } 
        // Process IN scan
        elseif ($scan_type == 'in') {
            // Check if scanned out first
            $check_out = $conn->prepare("SELECT * FROM gate_scans WHERE pass_id = ? AND scan_type = 'out'");
            $check_out->execute([$pass_id]);
            
            if ($check_out->rowCount() == 0) {
                $response['message'] = "Vehicle must be scanned out first before scanning in";
                echo json_encode($response);
                exit;
            }
            
            // Record entry scan
            $scan_query = "INSERT INTO gate_scans (pass_id, scan_type, scanned_by, notes, scan_time) 
                           VALUES (?, 'in', ?, 'Mobile scan - Vehicle returned to institution', NOW())";
            $scan_stmt = $conn->prepare($scan_query);
            $scan_stmt->execute([$pass_id, $scanned_by]);
            
            // Update gate pass status
            $update_pass = "UPDATE gate_passes SET status = 'returned', actual_return = NOW() WHERE pass_id = ?";
            $update_stmt = $conn->prepare($update_pass);
            $update_stmt->execute([$pass_id]);
            
            // Update vehicle status
            if ($vehicle_id) {
                $update_vehicle = "UPDATE vehicles SET status = 'available' WHERE vehicle_id = ?";
                $vehicle_stmt = $conn->prepare($update_vehicle);
                $vehicle_stmt->execute([$vehicle_id]);
            }
            
            $response['message'] = "Vehicle return recorded successfully!";
        }
        
        // Get vehicle details for response
        $details_query = "
            SELECT 
                v.plate_number, 
                v.vehicle_type, 
                v.model,
                v.color,
                gp.pass_number, 
                gp.destination,
                gp.description,
                CONCAT(d.fname, ' ', d.lname) as driver_name,
                d.rank as driver_rank,
                CONCAT(o.fname, ' ', o.lname) as officer_name,
                o.rank as officer_rank
            FROM gate_passes gp
            LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
            LEFT JOIN workers d ON gp.driver_id = d.worker_id
            LEFT JOIN workers o ON gp.officer_id = o.worker_id
            WHERE gp.pass_id = ?
        ";
        $details_stmt = $conn->prepare($details_query);
        $details_stmt->execute([$pass_id]);
        $details = $details_stmt->fetch(PDO::FETCH_ASSOC);
        
        $response['success'] = true;
        $response['data'] = [
            'pass_id' => $pass_id,
            'pass_number' => $gate_pass['pass_number'],
            'vehicle' => $details,
            'scan_type' => $scan_type,
            'scan_time' => date('Y-m-d H:i:s')
        ];
        
    } catch (PDOException $e) {
        $response['message'] = "Database error: " . $e->getMessage();
        error_log("Process scan API error: " . $e->getMessage());
    }
    
} else {
    $response['message'] = "Method not allowed. Use POST";
    http_response_code(405);
}

echo json_encode($response);
?>
