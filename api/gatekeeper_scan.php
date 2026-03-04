<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type");

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => null);

$database = new Database();
$conn = $database->getConnection();

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $data = json_decode(file_get_contents("php://input"), true);
    
    try {
        $qr_data = $data['qr_data'];
        $scan_type = $data['scan_type'];
        $scanned_by = $data['scanned_by'];
        
        // Check if it's a direct gate pass number
        if (preg_match('/^GP\d+$/', $qr_data)) {
            // Look up gate pass
            $pass_query = "
                SELECT gp.*, v.plate_number, v.vehicle_type, v.model, v.vehicle_id
                FROM gate_passes gp
                LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
                WHERE gp.pass_number = :pass_number
            ";
            $pass_stmt = $conn->prepare($pass_query);
            $pass_stmt->execute([':pass_number' => $qr_data]);
            $gate_pass = $pass_stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$gate_pass) {
                $response['message'] = "Gate pass not found: " . $qr_data;
                echo json_encode($response);
                exit;
            }
            
            $pass_id = $gate_pass['pass_id'];
            
        } else if (strpos($qr_data, 'GATEPASS:') === 0) {
            // Parse QR format: GATEPASS:PASS_NUMBER:PASS_ID:VEHICLE_ID
            $qr_parts = explode(':', $qr_data);
            $pass_number = $qr_parts[1];
            
            $pass_query = "
                SELECT gp.*, v.plate_number, v.vehicle_type, v.model, v.vehicle_id
                FROM gate_passes gp
                LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
                WHERE gp.pass_number = :pass_number
            ";
            $pass_stmt = $conn->prepare($pass_query);
            $pass_stmt->execute([':pass_number' => $pass_number]);
            $gate_pass = $pass_stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$gate_pass) {
                $response['message'] = "Gate pass not found: " . $pass_number;
                echo json_encode($response);
                exit;
            }
            
            $pass_id = $gate_pass['pass_id'];
        } else {
            $response['message'] = "Invalid QR code format";
            echo json_encode($response);
            exit;
        }
        
        // Process scan based on type
        if ($scan_type === 'out') {
            // Check if already scanned out
            $check_stmt = $conn->prepare("SELECT * FROM gate_scans WHERE pass_id = :pass_id AND scan_type = 'out'");
            $check_stmt->execute([':pass_id' => $pass_id]);
            
            if ($check_stmt->rowCount() > 0) {
                $response['message'] = "Vehicle already scanned out!";
                echo json_encode($response);
                exit;
            }
            
            // Record exit scan
            $scan_query = "INSERT INTO gate_scans (pass_id, scan_type, scanned_by, notes, scan_time) 
                           VALUES (:pass_id, 'out', :scanned_by, 'Mobile scan - Vehicle exited institution', NOW())";
            $scan_stmt = $conn->prepare($scan_query);
            $scan_stmt->execute([
                ':pass_id' => $pass_id,
                ':scanned_by' => $scanned_by
            ]);
            
            // Update gate pass status
            $update_pass = "UPDATE gate_passes SET status = 'outside', actual_time_out = NOW() WHERE pass_id = :pass_id";
            $update_stmt = $conn->prepare($update_pass);
            $update_stmt->execute([':pass_id' => $pass_id]);
            
            // Update vehicle status
            $update_vehicle = "UPDATE vehicles SET status = 'outside' WHERE vehicle_id = :vehicle_id";
            $vehicle_stmt = $conn->prepare($update_vehicle);
            $vehicle_stmt->execute([':vehicle_id' => $gate_pass['vehicle_id']]);
            
            $response['success'] = true;
            $response['message'] = "Vehicle exit recorded successfully! Plate: " . $gate_pass['plate_number'];
            
        } else if ($scan_type === 'in') {
            // Check if scanned out first
            $check_out_stmt = $conn->prepare("SELECT * FROM gate_scans WHERE pass_id = :pass_id AND scan_type = 'out'");
            $check_out_stmt->execute([':pass_id' => $pass_id]);
            
            if ($check_out_stmt->rowCount() == 0) {
                $response['message'] = "Vehicle must be scanned out first before scanning in!";
                echo json_encode($response);
                exit;
            }
            
            // Check if already scanned in
            $check_in_stmt = $conn->prepare("SELECT * FROM gate_scans WHERE pass_id = :pass_id AND scan_type = 'in'");
            $check_in_stmt->execute([':pass_id' => $pass_id]);
            
            if ($check_in_stmt->rowCount() > 0) {
                $response['message'] = "Vehicle already scanned in!";
                echo json_encode($response);
                exit;
            }
            
            // Record entry scan
            $scan_query = "INSERT INTO gate_scans (pass_id, scan_type, scanned_by, notes, scan_time) 
                           VALUES (:pass_id, 'in', :scanned_by, 'Mobile scan - Vehicle returned to institution', NOW())";
            $scan_stmt = $conn->prepare($scan_query);
            $scan_stmt->execute([
                ':pass_id' => $pass_id,
                ':scanned_by' => $scanned_by
            ]);
            
            // Update gate pass status
            $update_pass = "UPDATE gate_passes SET status = 'returned', actual_return = NOW() WHERE pass_id = :pass_id";
            $update_stmt = $conn->prepare($update_pass);
            $update_stmt->execute([':pass_id' => $pass_id]);
            
            // Update vehicle status
            $update_vehicle = "UPDATE vehicles SET status = 'available' WHERE vehicle_id = :vehicle_id";
            $vehicle_stmt = $conn->prepare($update_vehicle);
            $vehicle_stmt->execute([':vehicle_id' => $gate_pass['vehicle_id']]);
            
            $response['success'] = true;
            $response['message'] = "Vehicle return recorded successfully! Plate: " . $gate_pass['plate_number'];
        }
        
    } catch (PDOException $e) {
        $response['message'] = "Database error: " . $e->getMessage();
    }
}

echo json_encode($response);
?>