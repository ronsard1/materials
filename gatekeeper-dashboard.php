<?php
// Enable error reporting
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/php_errors.log');

// Start session
session_start();

// Remove or comment out the HTTPS enforcement for local development
// Force HTTPS for camera access
/*
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    $redirect_url = 'https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
    header('Location: ' . $redirect_url);    
    exit();
}
*/

require_once "config/database.php";
require_once "auth/check_role.php";
require_once "notification_functions.php";

checkRole('gatekeeper');

$database = new Database();
$conn = $database->getConnection();

$success = $error = "";

// Handle material registration
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Register new material
    if (isset($_POST['register_material'])) {
        try {
            // Generate material code
            $material_count = $conn->query("SELECT COUNT(*) as count FROM materials")->fetch()['count'];
            $material_code = 'MAT-' . str_pad($material_count + 1, 6, '0', STR_PAD_LEFT);
            
            // Get form data
            $name = $_POST['name'];
            $description = $_POST['description'];
            $size = $_POST['size'];
            $quantity = $_POST['quantity'];
            $barcode = $_POST['barcode'];
            $supplier_name = $_POST['supplier_name'];
            $supplier_contact = $_POST['supplier_contact'];
            $supplier_email = $_POST['supplier_email'];
            $telephone = $_POST['telephone'];
            $category = $_POST['category'];
            $notes = $_POST['notes'];
            
            $query = "INSERT INTO materials (material_code, name, description, size, quantity, barcode, supplier_name, supplier_contact, supplier_email, telephone, category, notes, registered_by, status) 
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'available')";
            $stmt = $conn->prepare($query);
            
            if ($stmt->execute([$material_code, $name, $description, $size, $quantity, $barcode, $supplier_name, $supplier_contact, $supplier_email, $telephone, $category, $notes, $_SESSION['full_name']])) {
                $material_id = $conn->lastInsertId();
                
                // Check if telephone matches any cadet
                $cadet_match = $conn->query("SELECT cadetid, fname, lname FROM cadet WHERE number = '$telephone'")->fetch();
                if ($cadet_match) {
                    $log_notes = "Material automatically assigned to cadet (telephone match)";
                    $query = "INSERT INTO material_assignments (material_id, cadet_id, assigned_by, notes) VALUES (?, ?, ?, ?)";
                    $stmt = $conn->prepare($query);
                    $stmt->execute([$material_id, $cadet_match['cadetid'], $_SESSION['full_name'], $log_notes]);
                    
                    createNotification($conn, $cadet_match['cadetid'], "New Material Assigned", 
                        "Material '{$name}' has been assigned to you", 'new_material');
                }
                
                logAction($conn, $_SESSION['user_id'], 'register_material', "Registered new material: $name ($material_code)");
                $success = "Material registered successfully! Code: $material_code";
            }
        } catch (PDOException $e) {
            $error = "Error registering material: " . $e->getMessage();
        }
    }
    
    // Update material
    if (isset($_POST['update_material'])) {
        try {
            $material_id = $_POST['material_id'];
            $name = $_POST['name'];
            $description = $_POST['description'];
            $size = $_POST['size'];
            $quantity = $_POST['quantity'];
            $barcode = $_POST['barcode'];
            $supplier_name = $_POST['supplier_name'];
            $supplier_contact = $_POST['supplier_contact'];
            $supplier_email = $_POST['supplier_email'];
            $telephone = $_POST['telephone'];
            $category = $_POST['category'];
            $notes = $_POST['notes'];
            
            $query = "UPDATE materials SET name=?, description=?, size=?, quantity=?, barcode=?, supplier_name=?, supplier_contact=?, supplier_email=?, telephone=?, category=?, notes=? WHERE material_id=?";
            $stmt = $conn->prepare($query);
            
            if ($stmt->execute([$name, $description, $size, $quantity, $barcode, $supplier_name, $supplier_contact, $supplier_email, $telephone, $category, $notes, $material_id])) {
                logAction($conn, $_SESSION['user_id'], 'update_material', "Updated material: $name (ID: $material_id)");
                $success = "Material updated successfully!";
            }
        } catch (PDOException $e) {
            $error = "Error updating material: " . $e->getMessage();
        }
    }
    
    // Handle send outside
    if (isset($_POST['send_outside'])) {
        try {
            $material_id = $_POST['material_id'];
            $sent_to_person = $_POST['sent_to_person'];
            $sent_to_contact = $_POST['sent_to_contact'];
            $reason = $_POST['reason'];
            $external_notes = $_POST['external_notes'];
            
            // Update material to mark as outside institution
            $query = "UPDATE materials SET status = 'outside_institution', sent_to_person = ?, sent_to_contact = ?, reason = ?, external_notes = ?, sent_date = CURDATE() WHERE material_id = ?";
            $stmt = $conn->prepare($query);
            
            if ($stmt->execute([$sent_to_person, $sent_to_contact, $reason, $external_notes, $material_id])) {
                $material_query = $conn->query("SELECT m.telephone, m.name FROM materials m WHERE material_id = $material_id");
                $material_data = $material_query->fetch();
                
                $cadet_match = $conn->query("SELECT cadetid FROM cadet WHERE number = '{$material_data['telephone']}'")->fetch();
                if ($cadet_match) {
                    createNotification($conn, $cadet_match['cadetid'], "Material Sent Outside", 
                        "Your material '{$material_data['name']}' has been sent outside institution", 'material_sent');
                }
                
                logAction($conn, $_SESSION['user_id'], 'send_outside', "Sent material outside institution: ID $material_id");
                $success = "Material sent outside institution successfully!";
            }
        } catch (PDOException $e) {
            $error = "Error sending material outside: " . $e->getMessage();
        }
    }
    
    // Handle mark as taken
    if (isset($_POST['mark_taken'])) {
        try {
            $material_id = $_POST['material_id'];
            
            $check_sql = "SELECT material_id, status, name, material_code, telephone FROM materials WHERE material_id = ?";
            $check_stmt = $conn->prepare($check_sql);
            $check_stmt->execute([$material_id]);
            $material = $check_stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$material) {
                $error = "Error: Material not found!";
            } elseif ($material['status'] == 'taken_outside') {
                $error = "Info: This material was already confirmed as taken.";
            } elseif ($material['status'] != 'outside_institution') {
                $error = "Error: This material cannot be confirmed as taken. Its current status is '" . $material['status'] . "'.";
            } else {
                // Check if taken_date column exists
                $check_column = $conn->query("SHOW COLUMNS FROM materials LIKE 'taken_date'")->fetch();
                if ($check_column) {
                    $update_sql = "UPDATE materials SET status = 'taken_outside', taken_date = NOW() WHERE material_id = ?";
                } else {
                    $update_sql = "UPDATE materials SET status = 'taken_outside' WHERE material_id = ?";
                }
                
                $update_stmt = $conn->prepare($update_sql);
                $update_stmt->execute([$material_id]);
                $affected_rows = $update_stmt->rowCount();
                
                if ($affected_rows > 0) {
                    $cadet_match = $conn->query("SELECT cadetid FROM cadet WHERE number = '{$material['telephone']}'")->fetch();
                    if ($cadet_match) {
                        createNotification($conn, $cadet_match['cadetid'], "Material Taken Outside",
                            "Your material '{$material['name']}' has been confirmed as taken outside", 'material_taken');
                    }
                    
                    logAction($conn, $_SESSION['user_id'], 'mark_taken', "Marked material as taken outside: ID $material_id");
                    $success = "Material successfully marked as taken outside!";
                } else {
                    $error = "No rows were updated. The material status may not have changed.";
                }
            }
        } catch (PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
    
    // Handle QR code scanning
    if (isset($_POST['scan_qr_code'])) {
        try {
            $pass_id = $_POST['pass_id'];
            $pass_number = $_POST['pass_number'];
            $vehicle_id = $_POST['vehicle_id'];
            $scan_type = $_POST['scan_type'];
            $scanned_by = $_POST['scanned_by'];
            
            // Get gate pass details
            $pass_query = "
                SELECT gp.*, 
                       v.plate_number, v.vehicle_type, v.model,
                       d.fname as driver_fname, d.lname as driver_lname,
                       o.fname as officer_fname, o.lname as officer_lname
                FROM gate_passes gp
                LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
                LEFT JOIN workers d ON gp.driver_id = d.worker_id
                LEFT JOIN workers o ON gp.officer_id = o.worker_id
                WHERE gp.pass_id = ?
            ";
            $pass_stmt = $conn->prepare($pass_query);
            $pass_stmt->execute([$pass_id]);
            $gate_pass = $pass_stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$gate_pass) {
                $error = "Invalid gate pass QR code!";
            } else {
                if ($scan_type === 'out') {
                    // Check if already scanned out
                    $check_scan = $conn->query("SELECT * FROM gate_scans WHERE pass_id = $pass_id AND scan_type = 'out'")->fetch();
                    
                    if (!$check_scan) {
                        // Record exit scan with actual time
                        $scan_query = "INSERT INTO gate_scans (pass_id, scan_type, scanned_by, notes, scan_time) 
                                       VALUES (?, 'out', ?, 'Vehicle exited institution', NOW())";
                        $scan_stmt = $conn->prepare($scan_query);
                        $scan_stmt->execute([$pass_id, $scanned_by]);
                        
                        // Update gate pass status and actual time out
                        $update_pass = "UPDATE gate_passes SET status = 'outside', actual_time_out = NOW() WHERE pass_id = ?";
                        $update_stmt = $conn->prepare($update_pass);
                        $update_stmt->execute([$pass_id]);
                        
                        // Update vehicle status
                        $update_vehicle = "UPDATE vehicles SET status = 'outside' WHERE vehicle_id = ?";
                        $vehicle_stmt = $conn->prepare($update_vehicle);
                        $vehicle_stmt->execute([$gate_pass['vehicle_id']]);
                        
                        logAction($conn, $_SESSION['user_id'], 'scan_out', "Vehicle exit scanned: {$gate_pass['plate_number']} (Pass: {$gate_pass['pass_number']})");
                        $success = "Vehicle exit recorded successfully! Plate: " . $gate_pass['plate_number'] . " is now outside institution.";
                    } else {
                        $error = "Vehicle already scanned out!";
                    }
                } else if ($scan_type === 'in') {
                    // Check if scanned out first
                    $check_out_scan = $conn->query("SELECT * FROM gate_scans WHERE pass_id = $pass_id AND scan_type = 'out'")->fetch();
                    
                    if ($check_out_scan) {
                        // Check if already scanned in
                        $check_in_scan = $conn->query("SELECT * FROM gate_scans WHERE pass_id = $pass_id AND scan_type = 'in'")->fetch();
                        
                        if (!$check_in_scan) {
                            // Record entry scan with actual time
                            $scan_query = "INSERT INTO gate_scans (pass_id, scan_type, scanned_by, notes, scan_time) 
                                           VALUES (?, 'in', ?, 'Vehicle returned to institution', NOW())";
                            $scan_stmt = $conn->prepare($scan_query);
                            $scan_stmt->execute([$pass_id, $scanned_by]);
                            
                            // Update gate pass status and actual return time
                            $update_pass = "UPDATE gate_passes SET status = 'returned', actual_return = NOW() WHERE pass_id = ?";
                            $update_stmt = $conn->prepare($update_pass);
                            $update_stmt->execute([$pass_id]);
                            
                            // Update vehicle status
                            $update_vehicle = "UPDATE vehicles SET status = 'available' WHERE vehicle_id = ?";
                            $vehicle_stmt = $conn->prepare($update_vehicle);
                            $vehicle_stmt->execute([$gate_pass['vehicle_id']]);
                            
                            logAction($conn, $_SESSION['user_id'], 'scan_in', "Vehicle return scanned: {$gate_pass['plate_number']} (Pass: {$gate_pass['pass_number']})");
                            $success = "Vehicle return recorded successfully! Plate: " . $gate_pass['plate_number'] . " is now back in institution.";
                        } else {
                            $error = "Vehicle already scanned in!";
                        }
                    } else {
                        $error = "Vehicle must be scanned out first before scanning in!";
                    }
                }
            }
        } catch (PDOException $e) {
            $error = "Error processing QR scan: " . $e->getMessage();
        }
    }
    
    // Handle get pass details request
    if (isset($_POST['get_pass_details'])) {
        try {
            $pass_id = $_POST['pass_id'];
            
            $pass_query = "
                SELECT gp.*, 
                       v.plate_number, v.vehicle_type, v.model,
                       d.fname as driver_fname, d.lname as driver_lname, d.rank as driver_rank,
                       o.fname as officer_fname, o.lname as officer_lname, o.rank as officer_rank
                FROM gate_passes gp
                LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
                LEFT JOIN workers d ON gp.driver_id = d.worker_id
                LEFT JOIN workers o ON gp.officer_id = o.worker_id
                WHERE gp.pass_id = ?
            ";
            $pass_stmt = $conn->prepare($pass_query);
            $pass_stmt->execute([$pass_id]);
            $gate_pass = $pass_stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($gate_pass) {
                echo json_encode([
                    'success' => true,
                    'data' => $gate_pass
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'message' => 'Gate pass not found'
                ]);
            }
            exit;
            
        } catch (PDOException $e) {
            echo json_encode([
                'success' => false,
                'message' => 'Error fetching gate pass details: ' . $e->getMessage()
            ]);
            exit;
        }
    }
    
    // Handle manual QR code processing
    if (isset($_POST['process_manual_qr'])) {
        try {
            $qr_data = $_POST['qr_data'];
            $scan_type = $_POST['scan_type'];
            
            // Check if it's a direct gate pass number (starts with GP and has numbers)
            if (preg_match('/^GP\d+$/', $qr_data)) {
                // It's a direct gate pass number - look it up directly
                $pass_query = "
                    SELECT gp.*, 
                           v.plate_number, v.vehicle_type, v.model, v.vehicle_id,
                           d.fname as driver_fname, d.lname as driver_lname,
                           o.fname as officer_fname, o.lname as officer_lname
                    FROM gate_passes gp
                    LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
                    LEFT JOIN workers d ON gp.driver_id = d.worker_id
                    LEFT JOIN workers o ON gp.officer_id = o.worker_id
                    WHERE gp.pass_number = ?
                ";
                $pass_stmt = $conn->prepare($pass_query);
                $pass_stmt->execute([$qr_data]);
                $gate_pass = $pass_stmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$gate_pass) {
                    $error = "Gate pass not found in database: " . $qr_data;
                } else {
                    // Process the scan based on type
                    if ($scan_type === 'out') {
                        // Check if already scanned out
                        $check_scan = $conn->query("SELECT * FROM gate_scans WHERE pass_id = {$gate_pass['pass_id']} AND scan_type = 'out'")->fetch();
                        
                        if (!$check_scan) {
                            // Record exit scan
                            $scan_query = "INSERT INTO gate_scans (pass_id, scan_type, scanned_by, notes, scan_time) 
                                           VALUES (?, 'out', ?, 'Manual entry - Vehicle exited institution', NOW())";
                            $scan_stmt = $conn->prepare($scan_query);
                            $scan_stmt->execute([$gate_pass['pass_id'], $_SESSION['user_id']]);
                            
                            // Update gate pass status
                            $update_pass = "UPDATE gate_passes SET status = 'outside', actual_time_out = NOW() WHERE pass_id = ?";
                            $update_stmt = $conn->prepare($update_pass);
                            $update_stmt->execute([$gate_pass['pass_id']]);
                            
                            // Update vehicle status
                            $update_vehicle = "UPDATE vehicles SET status = 'outside' WHERE vehicle_id = ?";
                            $vehicle_stmt = $conn->prepare($update_vehicle);
                            $vehicle_stmt->execute([$gate_pass['vehicle_id']]);
                            
                            logAction($conn, $_SESSION['user_id'], 'manual_scan_out', "Manual vehicle exit: {$gate_pass['plate_number']} (Pass: {$gate_pass['pass_number']})");
                            $success = "Vehicle exit recorded successfully! Plate: " . $gate_pass['plate_number'] . " is now outside institution.";
                        } else {
                            $error = "Vehicle already scanned out!";
                        }
                    } 
                    else if ($scan_type === 'in') {
                        // Check if scanned out first
                        $check_out_scan = $conn->query("SELECT * FROM gate_scans WHERE pass_id = {$gate_pass['pass_id']} AND scan_type = 'out'")->fetch();
                        
                        if ($check_out_scan) {
                            // Check if already scanned in
                            $check_in_scan = $conn->query("SELECT * FROM gate_scans WHERE pass_id = {$gate_pass['pass_id']} AND scan_type = 'in'")->fetch();
                            
                            if (!$check_in_scan) {
                                // Record entry scan
                                $scan_query = "INSERT INTO gate_scans (pass_id, scan_type, scanned_by, notes, scan_time) 
                                               VALUES (?, 'in', ?, 'Manual entry - Vehicle returned to institution', NOW())";
                                $scan_stmt = $conn->prepare($scan_query);
                                $scan_stmt->execute([$gate_pass['pass_id'], $_SESSION['user_id']]);
                                
                                // Update gate pass status
                                $update_pass = "UPDATE gate_passes SET status = 'returned', actual_return = NOW() WHERE pass_id = ?";
                                $update_stmt = $conn->prepare($update_pass);
                                $update_stmt->execute([$gate_pass['pass_id']]);
                                
                                // Update vehicle status
                                $update_vehicle = "UPDATE vehicles SET status = 'available' WHERE vehicle_id = ?";
                                $vehicle_stmt = $conn->prepare($update_vehicle);
                                $vehicle_stmt->execute([$gate_pass['vehicle_id']]);
                                
                                logAction($conn, $_SESSION['user_id'], 'manual_scan_in', "Manual vehicle return: {$gate_pass['plate_number']} (Pass: {$gate_pass['pass_number']})");
                                $success = "Vehicle return recorded successfully! Plate: " . $gate_pass['plate_number'] . " is now back in institution.";
                            } else {
                                $error = "Vehicle already scanned in!";
                            }
                        } else {
                            $error = "Vehicle must be scanned out first before scanning in!";
                        }
                    }
                }
            } 
            // Parse QR data (format: GATEPASS:PASS_NUMBER:PASS_ID:VEHICLE_ID)
            else if (strpos($qr_data, 'GATEPASS:') === 0) {
                $qr_parts = explode(':', $qr_data);
                
                if (count($qr_parts) >= 4 && $qr_parts[0] === 'GATEPASS') {
                    $pass_number = $qr_parts[1];
                    
                    // Get gate pass details using pass_number
                    $pass_query = "
                        SELECT gp.*, 
                               v.plate_number, v.vehicle_type, v.model, v.vehicle_id,
                               d.fname as driver_fname, d.lname as driver_lname,
                               o.fname as officer_fname, o.lname as officer_lname
                        FROM gate_passes gp
                        LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
                        LEFT JOIN workers d ON gp.driver_id = d.worker_id
                        LEFT JOIN workers o ON gp.officer_id = o.worker_id
                        WHERE gp.pass_number = ?
                    ";
                    $pass_stmt = $conn->prepare($pass_query);
                    $pass_stmt->execute([$pass_number]);
                    $gate_pass = $pass_stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if ($gate_pass) {
                        // Process the scan (same logic as above)
                        if ($scan_type === 'out') {
                            $check_scan = $conn->query("SELECT * FROM gate_scans WHERE pass_id = {$gate_pass['pass_id']} AND scan_type = 'out'")->fetch();
                            if (!$check_scan) {
                                $scan_query = "INSERT INTO gate_scans (pass_id, scan_type, scanned_by, notes, scan_time) VALUES (?, 'out', ?, 'QR scan - Vehicle exited institution', NOW())";
                                $scan_stmt = $conn->prepare($scan_query);
                                $scan_stmt->execute([$gate_pass['pass_id'], $_SESSION['user_id']]);
                                
                                $update_pass = "UPDATE gate_passes SET status = 'outside', actual_time_out = NOW() WHERE pass_id = ?";
                                $update_stmt = $conn->prepare($update_pass);
                                $update_stmt->execute([$gate_pass['pass_id']]);
                                
                                $update_vehicle = "UPDATE vehicles SET status = 'outside' WHERE vehicle_id = ?";
                                $vehicle_stmt = $conn->prepare($update_vehicle);
                                $vehicle_stmt->execute([$gate_pass['vehicle_id']]);
                                
                                logAction($conn, $_SESSION['user_id'], 'qr_scan_out', "QR vehicle exit: {$gate_pass['plate_number']} (Pass: {$gate_pass['pass_number']})");
                                $success = "Vehicle exit recorded successfully! Plate: " . $gate_pass['plate_number'];
                            } else {
                                $error = "Vehicle already scanned out!";
                            }
                        } else if ($scan_type === 'in') {
                            $check_out_scan = $conn->query("SELECT * FROM gate_scans WHERE pass_id = {$gate_pass['pass_id']} AND scan_type = 'out'")->fetch();
                            if ($check_out_scan) {
                                $check_in_scan = $conn->query("SELECT * FROM gate_scans WHERE pass_id = {$gate_pass['pass_id']} AND scan_type = 'in'")->fetch();
                                if (!$check_in_scan) {
                                    $scan_query = "INSERT INTO gate_scans (pass_id, scan_type, scanned_by, notes, scan_time) VALUES (?, 'in', ?, 'QR scan - Vehicle returned to institution', NOW())";
                                    $scan_stmt = $conn->prepare($scan_query);
                                    $scan_stmt->execute([$gate_pass['pass_id'], $_SESSION['user_id']]);
                                    
                                    $update_pass = "UPDATE gate_passes SET status = 'returned', actual_return = NOW() WHERE pass_id = ?";
                                    $update_stmt = $conn->prepare($update_pass);
                                    $update_stmt->execute([$gate_pass['pass_id']]);
                                    
                                    $update_vehicle = "UPDATE vehicles SET status = 'available' WHERE vehicle_id = ?";
                                    $vehicle_stmt = $conn->prepare($update_vehicle);
                                    $vehicle_stmt->execute([$gate_pass['vehicle_id']]);
                                    
                                    logAction($conn, $_SESSION['user_id'], 'qr_scan_in', "QR vehicle return: {$gate_pass['plate_number']} (Pass: {$gate_pass['pass_number']})");
                                    $success = "Vehicle return recorded successfully! Plate: " . $gate_pass['plate_number'];
                                } else {
                                    $error = "Vehicle already scanned in!";
                                }
                            } else {
                                $error = "Vehicle must be scanned out first before scanning in!";
                            }
                        }
                    } else {
                        $error = "Gate pass not found: " . $pass_number;
                    }
                } else {
                    $error = "Invalid QR code format!";
                }
            }
            else {
                $error = "Invalid input! Please enter a gate pass number (like GP20251112123722169) or a valid QR code.";
            }
        } catch (PDOException $e) {
            $error = "Error processing scan: " . $e->getMessage();
        }
    }
    
    // Handle People Management Actions
    if (isset($_POST['add_visitor'])) {
        try {
            // Generate visitor code
            $visitor_count = $conn->query("SELECT COUNT(*) as count FROM visitors WHERE DATE(entry_time) = CURDATE()")->fetch()['count'];
            $visitor_code = 'VIS-' . date('Ymd') . '-' . str_pad($visitor_count + 1, 4, '0', STR_PAD_LEFT);
            
            // Get form data
            $full_name = $_POST['full_name'];
            $identification_type = $_POST['identification_type'];
            $identification_number = $_POST['identification_number'];
            $telephone = $_POST['telephone'];
            $email = $_POST['email'];
            $visiting_who = $_POST['visiting_who'];
            $department = $_POST['department'];
            $purpose = $_POST['purpose'];
            $materials_entered = $_POST['materials_entered'];
            $vehicle_details = $_POST['vehicle_details'];
            $expected_exit_time = $_POST['expected_exit_time'];
            $notes = $_POST['notes'];
            
            $query = "INSERT INTO visitors (visitor_code, full_name, identification_type, identification_number, telephone, email, visiting_who, department, purpose, materials_entered, vehicle_details, expected_exit_time, notes, gatekeeper_id, status) 
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'inside')";
            $stmt = $conn->prepare($query);
            
            if ($stmt->execute([$visitor_code, $full_name, $identification_type, $identification_number, $telephone, $email, $visiting_who, $department, $purpose, $materials_entered, $vehicle_details, $expected_exit_time, $notes, $_SESSION['user_id']])) {
                logAction($conn, $_SESSION['user_id'], 'add_visitor', "Registered new visitor: $full_name ($visitor_code)");
                $success = "Visitor registered successfully! Code: $visitor_code";
            }
        } catch (PDOException $e) {
            $error = "Error registering visitor: " . $e->getMessage();
        }
    }
    
    if (isset($_POST['check_out_visitor'])) {
        try {
            $visitor_id = $_POST['visitor_id'];
            $check_out_notes = $_POST['notes'];
            
            $query = "UPDATE visitors SET status = 'checked_out', actual_exit_time = NOW(), checked_out_by = ?, notes = CONCAT(COALESCE(notes, ''), '\nChecked out: ', NOW(), ' - ', ?) WHERE visitor_id = ?";
            $stmt = $conn->prepare($query);
            
            if ($stmt->execute([$_SESSION['full_name'], $check_out_notes, $visitor_id])) {
                logAction($conn, $_SESSION['user_id'], 'check_out_visitor', "Checked out visitor ID: $visitor_id");
                $success = "Visitor checked out successfully!";
            }
        } catch (PDOException $e) {
            $error = "Error checking out visitor: " . $e->getMessage();
        }
    }
    
    if (isset($_POST['add_soldier_out'])) {
        try {
            // Get form data
            $soldier_id = $_POST['soldier_id'];
            $full_name = $_POST['full_name'];
            $rank = $_POST['rank'];
            $unit = $_POST['unit'];
            $purpose = $_POST['purpose'];
            $destination = $_POST['destination'];
            $materials_taken = $_POST['materials_taken'];
            $vehicle_used = $_POST['vehicle_used'];
            $expected_return_time = $_POST['expected_return_time'];
            $approval_officer = $_POST['approval_officer'];
            $notes = $_POST['notes'];
            
            $query = "INSERT INTO soldiers_out (soldier_id, full_name, rank, unit, purpose, destination, materials_taken, vehicle_used, expected_return_time, approval_officer, notes, status) 
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'outside')";
            $stmt = $conn->prepare($query);
            
            if ($stmt->execute([$soldier_id, $full_name, $rank, $unit, $purpose, $destination, $materials_taken, $vehicle_used, $expected_return_time, $approval_officer, $notes])) {
                logAction($conn, $_SESSION['user_id'], 'add_soldier_out', "Logged soldier out: $full_name");
                $success = "Soldier logged out successfully!";
            }
        } catch (PDOException $e) {
            $error = "Error logging soldier out: " . $e->getMessage();
        }
    }
    
    if (isset($_POST['check_in_soldier'])) {
        try {
            $soldier_out_id = $_POST['soldier_out_id'];
            $check_in_notes = $_POST['notes'];
            
            $query = "UPDATE soldiers_out SET status = 'returned', actual_return_time = NOW(), return_gatekeeper_id = ?, notes = CONCAT(COALESCE(notes, ''), '\nReturned: ', NOW(), ' - ', ?) WHERE soldier_out_id = ?";
            $stmt = $conn->prepare($query);
            
            if ($stmt->execute([$_SESSION['user_id'], $check_in_notes, $soldier_out_id])) {
                logAction($conn, $_SESSION['user_id'], 'check_in_soldier', "Checked in soldier ID: $soldier_out_id");
                $success = "Soldier checked in successfully!";
            }
        } catch (PDOException $e) {
            $error = "Error checking in soldier: " . $e->getMessage();
        }
    }
}

// Get materials data with cadet names
try {
    $materials = $conn->query("
        SELECT m.*, c.fname, c.lname, c.rollno 
        FROM materials m 
        LEFT JOIN cadet c ON m.telephone = c.number 
        ORDER BY m.registered_date DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $materials = [];
    error_log("Error fetching materials: " . $e->getMessage());
}

// Get outside materials for the dedicated page
try {
    $outside_materials = $conn->query("
        SELECT m.*, c.fname, c.lname, c.rollno, c.number as cadet_phone
        FROM materials m 
        LEFT JOIN cadet c ON m.telephone = c.number 
        WHERE m.status IN ('outside_institution', 'taken_outside')
        ORDER BY m.sent_date DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $outside_materials = [];
    error_log("Error fetching outside materials: " . $e->getMessage());
}

// Get statistics for charts
try {
    $today_materials = $conn->query("
        SELECT category, COUNT(*) as count 
        FROM materials 
        WHERE DATE(registered_date) = CURDATE() 
        GROUP BY category
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $today_materials = [];
}

try {
    $weekly_stats = $conn->query("
        SELECT 
            DATE(registered_date) as date,
            COUNT(*) as count
        FROM materials 
        WHERE registered_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
        GROUP BY DATE(registered_date)
        ORDER BY date
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $weekly_stats = [];
}

try {
    $category_stats = $conn->query("
        SELECT category, COUNT(*) as count 
        FROM materials 
        GROUP BY category 
        ORDER BY count DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $category_stats = [];
}

// Get available materials for send outside form
try {
    $available_materials = $conn->query("
        SELECT m.*, c.fname, c.lname 
        FROM materials m 
        LEFT JOIN cadet c ON m.telephone = c.number 
        WHERE m.status = 'available' OR m.status IS NULL OR m.status = ''
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $available_materials = [];
    error_log("Error fetching available materials: " . $e->getMessage());
}

// Get vehicle statistics
try {
    $vehicle_stats = $conn->query("
        SELECT 
            (SELECT COUNT(*) FROM vehicles) as total_vehicles,
            (SELECT COUNT(*) FROM vehicles WHERE status = 'available') as available_vehicles,
            (SELECT COUNT(*) FROM vehicles WHERE status = 'outside') as outside_vehicles,
            (SELECT COUNT(*) FROM gate_passes WHERE status = 'outside') as active_passes,
            (SELECT COUNT(*) FROM gate_passes WHERE DATE(created_at) = CURDATE()) as today_passes
    ")->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $vehicle_stats = [
        'total_vehicles' => 0,
        'available_vehicles' => 0,
        'outside_vehicles' => 0,
        'active_passes' => 0,
        'today_passes' => 0
    ];
    error_log("Error fetching vehicle stats: " . $e->getMessage());
}

// Get gatekeeper statistics
try {
    $full_name = $_SESSION['full_name'] ?? '';
    $gatekeeper_stats = $conn->query("
        SELECT 
            (SELECT COUNT(*) FROM materials) as total_materials,
            (SELECT COUNT(*) FROM materials WHERE registered_by = '{$full_name}') as my_materials,
            (SELECT COUNT(*) FROM materials WHERE DATE(registered_date) = CURDATE()) as today_materials,
            (SELECT COUNT(*) FROM materials WHERE status = 'outside_institution') as outside_pending,
            (SELECT COUNT(*) FROM materials WHERE status = 'taken_outside') as outside_taken
    ")->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $gatekeeper_stats = [
        'total_materials' => 0,
        'my_materials' => 0,
        'today_materials' => 0,
        'outside_pending' => 0,
        'outside_taken' => 0
    ];
    error_log("Error fetching gatekeeper stats: " . $e->getMessage());
}

// Get recent gate scans
try {
    $user_id = $_SESSION['user_id'] ?? 0;
    $recent_scans = $conn->query("
        SELECT gs.*, gp.pass_number, v.plate_number, v.vehicle_type,
               TIME(gs.scan_time) as scan_time_only,
               DATE(gs.scan_time) as scan_date
        FROM gate_scans gs
        LEFT JOIN gate_passes gp ON gs.pass_id = gp.pass_id
        LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
        WHERE gs.scanned_by = '{$user_id}'
        ORDER BY gs.scan_time DESC
        LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $recent_scans = [];
    error_log("Error fetching recent scans: " . $e->getMessage());
}

// Get People Management Statistics
try {
    $people_stats = $conn->query("
        SELECT 
            -- Visitor stats
            (SELECT COUNT(*) FROM visitors) as total_visitors,
            (SELECT COUNT(*) FROM visitors WHERE status = 'inside') as visitors_inside,
            (SELECT COUNT(*) FROM visitors WHERE status = 'checked_out') as visitors_checked_out,
            (SELECT COUNT(*) FROM visitors WHERE DATE(entry_time) = CURDATE()) as today_visitors,
            
            -- Soldier stats
            (SELECT COUNT(*) FROM soldiers_out WHERE DATE(exit_time) = CURDATE()) as today_soldiers_out,
            (SELECT COUNT(*) FROM soldiers_out WHERE status = 'outside') as soldiers_outside,
            (SELECT COUNT(*) FROM soldiers_out WHERE status = 'returned' AND DATE(actual_return_time) = CURDATE()) as soldiers_returned_today
    ")->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $people_stats = [
        'total_visitors' => 0,
        'visitors_inside' => 0,
        'visitors_checked_out' => 0,
        'today_visitors' => 0,
        'today_soldiers_out' => 0,
        'soldiers_outside' => 0,
        'soldiers_returned_today' => 0
    ];
    error_log("Error fetching people stats: " . $e->getMessage());
}

// Get visitors for tables
// Get visitors for tables
try {
    $visitors = $conn->query("
        SELECT v.*, CONCAT(u.fname, ' ', u.lname) as gatekeeper_name
        FROM visitors v
        LEFT JOIN users u ON v.gatekeeper_id = u.userid
        ORDER BY v.entry_time DESC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $visitors = [];
    error_log("Error fetching visitors: " . $e->getMessage());
}

// Get soldiers out
// Get soldiers out
try {
    $soldiers_out = $conn->query("
        SELECT so.*, CONCAT(u.fname, ' ', u.lname) as gatekeeper_name
        FROM soldiers_out so
        LEFT JOIN users u ON so.return_gatekeeper_id = u.userid
        ORDER BY so.exit_time DESC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $soldiers_out = [];
    error_log("Error fetching soldiers out: " . $e->getMessage());
}
// Get active soldiers for dropdown
try {
    $soldiers = $conn->query("
        SELECT soldier_id, service_number, full_name, rank, unit 
        FROM soldiers 
        WHERE status = 'active' 
        ORDER BY full_name
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $soldiers = [];
    error_log("Error fetching soldiers: " . $e->getMessage());
}

// Get recent activity for timeline
// Get recent activity for timeline
try {
    $recent_activity = $conn->query("
        (SELECT 
            'visitor' as type,
            visitor_code as code,
            full_name,
            'Entered institution' as activity,
            entry_time as timestamp,
            CONCAT('Visitor ', full_name, ' entered to visit ', visiting_who) as description
        FROM visitors 
        ORDER BY entry_time DESC 
        LIMIT 5)
        
        UNION ALL
        
        (SELECT 
            'soldier' as type,
            '' as code,
            full_name,
            CASE WHEN status = 'outside' THEN 'Went outside' ELSE 'Returned' END as activity,
            CASE WHEN status = 'outside' THEN exit_time ELSE actual_return_time END as timestamp,
            CONCAT('Soldier ', full_name, ' ', 
                CASE WHEN status = 'outside' THEN 'went to ' ELSE 'returned from ' END, 
                destination) as description
        FROM soldiers_out 
        WHERE DATE(exit_time) = CURDATE()
        ORDER BY exit_time DESC 
        LIMIT 5)
        
        ORDER BY timestamp DESC 
        LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $recent_activity = [];
    error_log("Error fetching recent activity: " . $e->getMessage());
}

// Material categories
$material_categories = ['Electronics', 'Laboratory Equipment', 'Tools', 'Furniture', 'Sports Equipment', 'Books', 'Uniforms', 'Stationery', 'Medical Supplies', 'Other'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gatekeeper Dashboard - Military Institution</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
    <style>
        :root {
            --primary: #08458ba2;
            --secondary: #c0392b;
            --success: #27ae60;
            --warning: #f39c12;
            --danger: #e74c3c;
            --info: #3498db;
            --light: #ecf0f1;
            --dark: #2c3e50;
            --sidebar-width: 70px;
            --sidebar-expanded-width: 280px;
            --header-bg: #2c3e50;
            --sidebar-bg: #34495e;
            --sidebar-text: #ecf0f1;
            --content-bg: #f8f9fa;
            --card-bg: #ffffff;
            --text-color: #2c3e50;
            --border-color: #dee2e6;
            --base-font-size: 15px;
            --table-font-size: 0.9rem;
            --header-font-size: 1.4rem;
            --card-font-size: 0.95rem;
        }

        .dark-mode {
            --header-bg: #1a1a1a;
            --sidebar-bg: #252525;
            --sidebar-text: #f0f0f0;
            --content-bg: #1a1a1a;
            --card-bg: #2d2d2d;
            --text-color: #f0f0f0;
            --border-color: #444444;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        body {
            background-color: var(--content-bg);
            color: var(--text-color);
            line-height: 1.6;
            height: 100vh;
            overflow: hidden;
            font-size: var(--base-font-size);
        }
        
        /* Header Styles */
        .header {
            background: var(--header-bg);
            color: white;
            padding: 0.4rem 0;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            height: 55px;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            z-index: 1000;
        }
        
        .header-content {
            display: flex;
            justify-content: space-between;
            align-items: center;
            height: 100%;
            margin: 0 auto;
            padding: 0 15px;
        }
        
        .logo {
            font-size: 1.2rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        .logo i {
            font-size: 1.4rem;
            color: #f39c12;
        }
        
        .header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .user-role {
            background: var(--primary);
            padding: 0.3rem 0.7rem;
            border-radius: 15px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .theme-toggle {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            color: var(--text-color);
            padding: 0.4rem;
            border-radius: 5px;
            cursor: pointer;
            transition: all 0.3s;
            font-size: 0.9rem;
        }
        
        /* Main Layout */
        .main-container {
            display: flex;
            height: 100vh;
            padding-top: 55px;
        }
        
        /* Sidebar with Auto-hide */
        .sidebar {
            width: var(--sidebar-width);
            background: var(--sidebar-bg);
            color: var(--sidebar-text);
            position: fixed;
            top: 55px;
            left: 0;
            bottom: 0;
            overflow-y: auto;
            transition: all 0.3s ease;
            box-shadow: 3px 0 15px rgba(0,0,0,0.1);
            z-index: 999;
        }

        .sidebar:hover,
        .sidebar.expanded {
            width: var(--sidebar-expanded-width);
        }
        
        .sidebar-content {
            padding: 1rem 0.6rem;
        }

        .sidebar:hover .sidebar-content,
        .sidebar.expanded .sidebar-content {
            padding: 1rem 1.5rem;
        }
        
        .sidebar-menu {
            list-style: none;
        }
        
        .sidebar-menu li {
            margin-bottom: 0.3rem;
            position: relative;
        }
        
        .sidebar-menu a {
            color: var(--sidebar-text);
            text-decoration: none;
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0.8rem;
            border-radius: 8px;
            transition: all 0.3s;
            font-weight: 500;
            white-space: nowrap;
            overflow: hidden;
            font-size: 0.9rem;
        }

        .sidebar-menu a span {
            display: none;
        }

        .sidebar:hover .sidebar-menu a span,
        .sidebar.expanded .sidebar-menu a span {
            display: inline;
        }
        
        .sidebar-menu a:hover {
            background: rgba(255,255,255,0.15);
            transform: translateX(5px);
        }
        
        .sidebar-menu a.active {
            background: var(--primary);
            box-shadow: 0 2px 8px rgba(231, 76, 60, 0.3);
        }
        
        .sidebar-menu a i {
            font-size: 1.1rem;
            width: 20px;
            text-align: center;
            transition: transform 0.3s;
        }

        .sidebar-menu a:hover i {
            transform: scale(1.1);
        }

        .sidebar-toggle {
            background: var(--primary);
            color: white;
            border: none;
            padding: 0.6rem;
            border-radius: 8px;
            cursor: pointer;
            margin-bottom: 1rem;
            width: 100%;
            font-size: 0.85rem;
            transition: all 0.3s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }

        .sidebar-toggle:hover {
            background: var(--secondary);
            transform: translateY(-2px);
        }
        
        /* Dropdown Menu Styles */
        .dropdown-menu {
            list-style: none;
            max-height: 0;
            overflow: hidden;
            transition: max-height 0.4s ease;
            background: rgba(0,0,0,0.1);
            border-radius: 6px;
            margin-left: 10px;
        }

        .dropdown-menu.show {
            max-height: 500px;
        }

        .dropdown-menu a {
            padding: 0.6rem 0.6rem 0.6rem 2.5rem;
            font-size: 0.85rem;
            border-radius: 4px;
            margin: 0.1rem 0.3rem;
        }

        .dropdown-menu a:hover {
            background: rgba(255,255,255,0.1);
            transform: translateX(3px);
        }

        .dropdown-toggle {
            position: relative;
        }

        .dropdown-toggle::after {
            content: '\f107';
            font-family: 'Font Awesome 5 Free';
            font-weight: 900;
            position: absolute;
            right: 15px;
            transition: transform 0.3s;
            display: none;
        }

        .sidebar:hover .dropdown-toggle::after,
        .sidebar.expanded .dropdown-toggle::after {
            display: block;
        }

        .dropdown-toggle.active::after {
            transform: rotate(180deg);
        }

        /* Content Area */
        .content {
            flex: 1;
            margin-left: var(--sidebar-width);
            padding: 1.2rem;
            background: var(--content-bg);
            height: calc(100vh - 55px);
            transition: all 0.3s ease;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
        }

        .sidebar:hover + .content,
        .sidebar.expanded + .content {
            margin-left: var(--sidebar-expanded-width);
        }
        
        /* Page content */
        .page-content {
            display: none;
            flex: 1;
            flex-direction: column;
        }
        
        .page-content.active {
            display: flex;
            animation: fadeInUp 0.3s ease;
        }
        
        /* Page Header */
        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 1.2rem;
            padding-bottom: 0.8rem;
            border-bottom: 1px solid var(--border-color);
        }
        
        .page-title {
            color: var(--dark);
            font-size: var(--header-font-size);
            font-weight: 600;
        }
        
        .page-description {
            color: #666;
            font-size: 0.9rem;
            margin-top: 0.2rem;
        }
        
        /* Dashboard Cards */
        .dashboard-cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.2rem;
            margin-bottom: 1.5rem;
        }
        
        .stat-card {
            background: var(--card-bg);
            border-radius: 10px;
            padding: 1.2rem;
            box-shadow: 0 4px 15px rgba(0,0,0,0.08);
            transition: all 0.3s ease;
            text-align: center;
            border-left: 4px solid var(--primary);
            position: relative;
            overflow: hidden;
        }
        
        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, var(--primary), var(--secondary));
        }
        
        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 8px 25px rgba(0,0,0,0.15);
        }
        
        .stat {
            font-size: 2.2rem;
            font-weight: 700;
            color: var(--primary);
            line-height: 1;
            margin: 0.8rem 0;
            text-shadow: 1px 1px 2px rgba(0,0,0,0.1);
        }
        
        /* People Management Cards - FIXED EQUAL HEIGHTS */
.people-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 1.2rem;
    margin-bottom: 1.5rem;
    align-items: stretch; /* Make all cards stretch to same height */
}

.people-card {
    background: var(--card-bg);
    border-radius: 10px;
    padding: 1.5rem;
    box-shadow: 0 4px 15px rgba(0,0,0,0.08);
    text-align: center;
    border-left: 4px solid;
    transition: all 0.3s ease;
    cursor: pointer;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    height: 100%; /* Take full height of grid cell */
    min-height: 200px; /* Set minimum height for consistency */
}

.people-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 8px 25px rgba(0,0,0,0.15);
}

.people-card.visitors {
    border-left-color: var(--info);
}

.people-card.soldiers {
    border-left-color: var(--primary);
}

.people-card.inside {
    border-left-color: var(--success);
}

.people-card.outside {
    border-left-color: var(--warning);
}

.people-card .icon {
    font-size: 2.5rem;
    margin-bottom: 1rem;
    color: inherit;
    flex-shrink: 0; /* Prevent icon from shrinking */
}

.people-card .count {
    font-size: 2.8rem;
    font-weight: 700;
    margin: 0.5rem 0;
    color: inherit;
    flex: 1; /* Take available space to push label to bottom */
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 60px; /* Ensure consistent height for numbers */
}

.people-card .label {
    font-size: 1rem;
    color: var(--text-color);
    opacity: 0.8;
    flex-shrink: 0; /* Keep label at bottom */
    margin-top: auto; /* Push to bottom */
    padding-top: 0.5rem;
}

/* Vehicle Stats - FIXED EQUAL HEIGHTS */
.vehicle-stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 1.2rem;
    margin-bottom: 1.5rem;
    align-items: stretch;
}

/* Chart Container - IMPROVED */
.chart-container {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
    gap: 1.5rem;
    margin-bottom: 2rem;
}

.chart-card {
    background: var(--card-bg);
    border-radius: 10px;
    padding: 1.5rem;
    box-shadow: 0 4px 15px rgba(0,0,0,0.08);
    position: relative;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    min-height: 350px; /* Consistent chart height */
}

.chart-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3px;
    background: linear-gradient(90deg, var(--info), var(--primary));
}

.chart-card h3 {
    margin-bottom: 1rem;
    color: var(--dark);
    font-size: 1.1rem;
    font-weight: 600;
    flex-shrink: 0; /* Keep title at top */
}

.chart-wrapper {
    flex: 1; /* Take remaining space */
    position: relative;
    min-height: 250px;
}

/* Table Container - IMPROVED */
.table-container {
    background: var(--card-bg);
    border-radius: 10px;
    overflow: hidden;
    box-shadow: 0 4px 15px rgba(0,0,0,0.08);
    flex: 1;
    display: flex;
    flex-direction: column;
    margin-bottom: 0;
    width: 100%;
    min-height: 400px; /* Ensure minimum height for tables */
}

.table-wrapper {
    flex: 1;
    overflow: auto;
    width: 100%;
    max-height: 500px; /* Limit maximum height */
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 1000px;
}

th, td {
    padding: 0.8rem;
    text-align: left;
    border-bottom: 1px solid var(--border-color);
    font-size: var(--table-font-size);
    vertical-align: top;
}

th {
    background: var(--sidebar-bg);
    color: var(--sidebar-text);
    font-weight: 600;
    position: sticky;
    top: 0;
    z-index: 10;
    font-size: 0.85rem;
    white-space: nowrap;
}

tr:hover {
    background: rgba(52, 152, 219, 0.05);
}

/* Responsive improvements */
@media (max-width: 1024px) {
    .chart-container {
        grid-template-columns: 1fr;
    }
    
    .people-cards {
        grid-template-columns: repeat(2, 1fr); /* 2 columns on tablet */
    }
    
    .vehicle-stats {
        grid-template-columns: repeat(2, 1fr); /* 2 columns on tablet */
    }
}

@media (max-width: 768px) {
    .people-cards {
        grid-template-columns: 1fr; /* 1 column on mobile */
    }
    
    .vehicle-stats {
        grid-template-columns: 1fr; /* 1 column on mobile */
    }
    
    .chart-card {
        min-height: 300px; /* Smaller on mobile */
    }
    
    .table-wrapper {
        max-height: 400px; /* Smaller max height on mobile */
    }
}

/* Make all dashboard cards consistent */
.dashboard-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 1.2rem;
    margin-bottom: 1.5rem;
    align-items: stretch;
}

.stat-card {
    background: var(--card-bg);
    border-radius: 10px;
    padding: 1.5rem;
    box-shadow: 0 4px 15px rgba(0,0,0,0.08);
    transition: all 0.3s ease;
    text-align: center;
    border-left: 4px solid var(--primary);
    position: relative;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    height: 100%;
    min-height: 150px;
}

.stat-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3px;
    background: linear-gradient(90deg, var(--primary), var(--secondary));
}

.stat-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 8px 25px rgba(0,0,0,0.15);
}

.stat {
    font-size: 2.2rem;
    font-weight: 700;
    color: var(--primary);
    line-height: 1;
    margin: 0.8rem 0;
    text-shadow: 1px 1px 2px rgba(0,0,0,0.1);
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 50px;
}

/* Ensure all card text is consistent */
.stat-card p,
.people-card .label {
    font-size: 0.95rem;
    margin-top: 0.5rem;
    opacity: 0.9;
}
        
        /* Form Styles */
        .form-container {
            background: var(--card-bg);
            border-radius: 10px;
            padding: 1.5rem;
            box-shadow: 0 4px 15px rgba(0,0,0,0.08);
            margin-bottom: 1rem;
            font-size: var(--card-font-size);
            position: relative;
            overflow: hidden;
        }

        .form-container::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, var(--success), var(--info));
        }
        
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1rem;
        }
        
        .form-group {
            margin-bottom: 1rem;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 0.4rem;
            font-weight: 600;
            color: var(--dark);
            font-size: 0.9rem;
        }
        
        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 0.7rem;
            border: 1px solid var(--border-color);
            border-radius: 6px;
            background: var(--card-bg);
            color: var(--text-color);
            transition: all 0.3s;
            font-size: 0.9rem;
        }

        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(231, 76, 60, 0.1);
        }
        
        .btn {
            padding: 0.7rem 1.2rem;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.3s;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            font-size: 0.9rem;
            position: relative;
            overflow: hidden;
        }

        .btn::before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.2), transparent);
            transition: left 0.5s;
        }

        .btn:hover::before {
            left: 100%;
        }
        
        .btn-sm {
            padding: 0.5rem 0.9rem;
            font-size: 0.85rem;
        }
        
        .btn-primary { background: var(--primary); color: white; }
        .btn-primary:hover { background: var(--secondary); transform: translateY(-2px); }
        
        .btn-success { background: var(--success); color: white; }
        .btn-success:hover { background: #219653; transform: translateY(-2px); }
        
        .btn-warning { background: var(--warning); color: white; }
        .btn-warning:hover { background: #e67e22; transform: translateY(-2px); }
        
        .btn-info { background: var(--info); color: white; }
        .btn-info:hover { background: #2980b9; transform: translateY(-2px); }
        
        .btn-danger { background: var(--danger); color: white; }
        .btn-danger:hover { background: var(--secondary); transform: translateY(-2px); }
        
        /* Search Bar */
        .search-container {
            margin-bottom: 1rem;
        }
        
        .search-box {
            width: 100%;
            padding: 0.7rem;
            border: 1px solid var(--border-color);
            border-radius: 6px;
            font-size: 0.9rem;
            background: var(--card-bg);
            color: var(--text-color);
            transition: all 0.3s;
        }

        .search-box:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(231, 76, 60, 0.1);
        }
        
        /* Badges */
        .badge {
            padding: 0.3rem 0.6rem;
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 600;
            display: inline-block;
        }
        
        .badge-available { background: #27ae60; color: white; }
        .badge-checked-out { background: #f39c12; color: white; }
        .badge-outside { background: #3498db; color: white; }
        .badge-approved { background: #28a745; color: white; }
        .badge-outside { background: #ffc107; color: black; }
        .badge-returned { background: #17a2b8; color: white; }
        .badge-cancelled { background: #dc3545; color: white; }
        
        /* Status Indicators */
        .status-indicator {
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            padding: 0.3rem 0.6rem;
            border-radius: 15px;
            font-size: 0.8rem;
            font-weight: 600;
        }

        .status-indicator.inside {
            background: rgba(46, 204, 113, 0.1);
            color: var(--success);
        }

        .status-indicator.checked_out {
            background: rgba(52, 152, 219, 0.1);
            color: var(--info);
        }

        .status-indicator.outside {
            background: rgba(243, 156, 18, 0.1);
            color: var(--warning);
        }

        .status-indicator.returned {
            background: rgba(155, 89, 182, 0.1);
            color: #9b59b6;
        }
        
        /* Alerts */
        .alert {
            padding: 0.8rem;
            border-radius: 6px;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 0.6rem;
            font-size: 0.9rem;
            border-left: 4px solid;
        }

        .alert-success {
            background: #d4edda;
            color: #155724;
            border-left-color: #28a745;
        }

        .alert-danger {
            background: #f8d7da;
            color: #721c24;
            border-left-color: #dc3545;
        }
        
        /* Quick Actions */
        .quick-actions {
            display: flex;
            gap: 0.8rem;
            flex-wrap: wrap;
            margin-bottom: 1.5rem;
        }
        
        .quick-actions-row {
            display: flex;
            gap: 0.8rem;
            flex-wrap: wrap;
            margin-bottom: 1rem;
        }
        
        /* Recent Activities */
        .activities-list {
            background: var(--card-bg);
            border-radius: 10px;
            padding: 1.2rem;
            box-shadow: 0 4px 15px rgba(0,0,0,0.08);
            max-height: 350px;
            overflow-y: auto;
        }
        
        .activity-item {
            display: flex;
            align-items: center;
            gap: 0.8rem;
            padding: 0.8rem;
            border-bottom: 1px solid var(--border-color);
            transition: background 0.3s;
        }

        .activity-item:hover {
            background: rgba(52, 152, 219, 0.05);
        }
        
        .activity-item:last-child {
            border-bottom: none;
        }
        
        .activity-icon {
            width: 35px;
            height: 35px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 0.9rem;
        }
        
        .activity-checkout {
            background: var(--success);
        }
        
        .activity-return {
            background: var(--info);
        }
        
        .activity-details {
            flex: 1;
        }
        
        .activity-date {
            color: #666;
            font-size: 0.85rem;
        }

        /* Timeline View */
        .timeline-view {
            background: var(--card-bg);
            border-radius: 10px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 4px 15px rgba(0,0,0,0.08);
        }

        .timeline-item {
            display: flex;
            align-items: flex-start;
            padding: 1rem;
            border-bottom: 1px solid var(--border-color);
        }

        .timeline-item:last-child {
            border-bottom: none;
        }

        .timeline-marker {
            width: 12px;
            height: 12px;
            border-radius: 50%;
            background: var(--info);
            margin-top: 0.5rem;
            margin-right: 1rem;
            position: relative;
        }

        .timeline-marker::before {
            content: '';
            position: absolute;
            left: 50%;
            top: 12px;
            bottom: -12px;
            width: 2px;
            background: var(--border-color);
            transform: translateX(-50%);
        }

        .timeline-item:last-child .timeline-marker::before {
            display: none;
        }

        .timeline-content {
            flex: 1;
        }

        .timeline-time {
            font-size: 0.85rem;
            color: #666;
            margin-bottom: 0.3rem;
        }

        .timeline-title {
            font-weight: 600;
            margin-bottom: 0.3rem;
            color: var(--text-color);
        }

        .timeline-details {
            font-size: 0.9rem;
            color: #666;
        }

        /* Modal */
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 1000;
            align-items: center;
            justify-content: center;
            backdrop-filter: blur(5px);
        }
        
        .modal-content {
            background: var(--card-bg);
            border-radius: 10px;
            padding: 1.5rem;
            width: 95%;
            max-width: 500px;
            max-height: 90vh;
            overflow-y: auto;
            font-size: var(--card-font-size);
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            position: relative;
        }

        .modal-content::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, var(--primary), var(--warning));
        }
        
        .modal-close {
            background: none;
            border: none;
            font-size: 1.3rem;
            cursor: pointer;
            color: var(--danger);
            float: right;
            transition: transform 0.3s;
        }

        .modal-close:hover {
            transform: scale(1.1);
        }
        
        @keyframes fadeInUp {
            from {
                opacity: 0;
                transform: translateY(10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* Scan Container */
        .scan-container {
            background: var(--card-bg);
            border-radius: 10px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            text-align: center;
            box-shadow: 0 4px 15px rgba(0,0,0,0.08);
            position: relative;
            overflow: hidden;
        }

        .scan-container::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, var(--info), var(--success));
        }
        
        #qr-reader {
            width: 100%;
            max-width: 500px;
            margin: 0 auto;
            border: 2px dashed var(--border-color);
            border-radius: 10px;
            padding: 1rem;
            background: var(--card-bg);
        }
        
        #qr-reader video {
            border-radius: 8px;
            width: 100%;
        }
        
        .scan-result {
            margin-top: 1rem;
            padding: 1rem;
            border-radius: 6px;
            background: var(--light);
            text-align: left;
        }

        .scan-controls {
            display: flex;
            gap: 0.8rem;
            justify-content: center;
            margin-top: 1rem;
            flex-wrap: wrap;
        }

        .scan-type-selector {
            display: flex;
            gap: 0.5rem;
            margin-bottom: 1rem;
            justify-content: center;
        }

        .scan-type-btn {
            padding: 0.6rem 1.2rem;
            border: 2px solid var(--border-color);
            background: var(--card-bg);
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.3s;
            font-weight: 600;
        }

        .scan-type-btn.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }

        /* Scan Result Modal Styles */
        .pass-header {
            border-bottom: 2px solid var(--primary);
            padding-bottom: 1rem;
            margin-bottom: 1.5rem;
            text-align: center;
        }

        .info-box {
            background: var(--light);
            padding: 0.8rem;
            border-radius: 6px;
            border-left: 4px solid var(--primary);
            margin-top: 0.3rem;
        }

        .scan-confirm-actions {
            border-top: 1px solid var(--border-color);
            padding-top: 1.5rem;
            display: flex;
            gap: 1rem;
            justify-content: center;
        }

        /* Animation for scanning */
        @keyframes scanning {
            0% { border-color: var(--border-color); }
            50% { border-color: var(--primary); }
            100% { border-color: var(--border-color); }
        }

        .scanning-active #qr-reader {
            animation: scanning 2s infinite;
        }

        /* Success state */
        .scan-success {
            background: rgba(40, 167, 69, 0.1) !important;
            border-color: #28a745 !important;
        }

        .camera-error {
            background: #f8d7da;
            border: 1px solid #1b48ddce;
            border-radius: 6px;
            padding: 1rem;
            margin: 1rem 0;
            text-align: center;
        }

        .camera-error h4 {
            color: #721c24;
            margin-bottom: 0.5rem;
        }

        .camera-error p {
            color: #721c24;
            margin-bottom: 0.5rem;
        }

        /* Check In/Out Forms */
        .check-form {
            background: rgba(46, 204, 113, 0.05);
            border: 1px dashed var(--success);
            border-radius: 8px;
            padding: 1.5rem;
            margin-top: 1rem;
        }

        .check-out-form {
            background: rgba(231, 76, 60, 0.05);
            border: 1px dashed var(--danger);
        }

        /* Search and Filter Bar */
        .search-filter-bar {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr;
            gap: 1rem;
            margin-bottom: 1.5rem;
        }

        @media (max-width: 768px) {
            .search-filter-bar {
                grid-template-columns: 1fr;
            }
        }

        /* Quick Stats Bar */
        .quick-stats-bar {
            display: flex;
            justify-content: space-around;
            background: var(--card-bg);
            border-radius: 10px;
            padding: 1rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 2px 10px rgba(0,0,0,0.05);
        }

        .stat-item {
            text-align: center;
        }

        .stat-item .number {
            font-size: 1.8rem;
            font-weight: 700;
            color: var(--primary);
            display: block;
        }

        .stat-item .label {
            font-size: 0.85rem;
            color: #666;
        }

        /* Visitor/Soldier Details Modal */
        .details-modal .modal-content {
            max-width: 700px;
        }

        .details-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1rem;
            margin: 1rem 0;
        }

        .detail-item {
            padding: 0.8rem;
            background: var(--light);
            border-radius: 6px;
            border-left: 3px solid var(--primary);
        }

        .detail-label {
            font-size: 0.85rem;
            color: #666;
            margin-bottom: 0.3rem;
        }

        .detail-value {
            font-weight: 600;
            color: var(--text-color);
        }

        /* Time Display */
        .time-display {
            font-family: 'Courier New', monospace;
            font-weight: 600;
            color: var(--primary);
            background: var(--light);
            padding: 0.3rem 0.6rem;
            border-radius: 4px;
            display: inline-block;
        }

        /* Materials List in Forms */
        .materials-list {
            max-height: 150px;
            overflow-y: auto;
            border: 1px solid var(--border-color);
            border-radius: 6px;
            padding: 0.8rem;
            margin-top: 0.5rem;
        }

        .material-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.5rem;
            border-bottom: 1px solid var(--border-color);
        }

        .material-item:last-child {
            border-bottom: none;
        }

        .material-name {
            flex: 1;
        }

        .material-quantity {
            font-weight: 600;
            color: var(--primary);
            margin-left: 1rem;
        }

        .no-match { color: #999; font-style: italic; }
        .text-muted { color: #6c757d; }
        
        /* Success message styles */
        .success-message {
            position: fixed;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            background: white;
            padding: 2rem;
            border-radius: 10px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.3);
            text-align: center;
            z-index: 2000;
            border: 4px solid #28a745;
            max-width: 400px;
            width: 90%;
        }
        
        .success-message h3 {
            color: #28a745;
            margin-bottom: 1rem;
        }
        
        .success-message p {
            margin-bottom: 1.5rem;
            font-size: 1.1rem;
        }
        
        .success-icon {
            font-size: 3rem;
            color: #28a745;
            margin-bottom: 1rem;
        }

        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 3rem 1rem;
            color: #666;
        }

        .empty-state .icon {
            font-size: 3rem;
            margin-bottom: 1rem;
            color: var(--border-color);
        }

        /* Overdue Warning */
        .overdue-warning {
            background: rgba(231, 76, 60, 0.1);
            border: 1px solid var(--danger);
            border-left: 4px solid var(--danger);
            padding: 0.8rem;
            border-radius: 6px;
            margin: 0.5rem 0;
            animation: blink 1s infinite;
        }

        @keyframes blink {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.7; }
        }

        @media (max-width: 1024px) {
            .chart-container {
                grid-template-columns: 1fr;
            }
        }
        
        @media (max-width: 768px) {
            .content {
                padding: 1rem;
            }
            
            .sidebar {
                transform: translateX(-100%);
            }
            
            .sidebar.active {
                transform: translateX(0);
                width: 100%;
            }
            
            .content {
                margin-left: 0;
            }

            .quick-actions {
                justify-content: center;
            }

            .btn {
                flex: 1;
                min-width: 120px;
                justify-content: center;
            }

            .scan-confirm-actions {
                flex-direction: column;
            }
        }
    </style>
</head>
<body>
    <!-- Header -->
    <div class="header">
        <div class="header-content">
            <div style="display: flex; align-items: center; gap: 0.8rem;">
                <div class="logo">
                    <i class="fas fa-user-shield"></i>
                    <span>Gatekeeper Dashboard</span>
                </div>
            </div>
            <div class="header-actions">
                <button class="theme-toggle" id="themeToggle">
                    <i class="fas fa-moon"></i>
                </button>
                <span class="user-role">Gatekeeper</span>
                <span style="font-size: 0.9rem;"><?php echo htmlspecialchars($_SESSION['full_name'] ?? 'User'); ?></span>
                <a href="logout.php" class="btn btn-danger btn-sm">
                    <i class="fas fa-sign-out-alt"></i> Logout
                </a>
            </div>
        </div>
    </div>

    <div class="main-container">
        <!-- Sidebar -->
        <div class="sidebar">
            <div class="sidebar-content">
                <button class="sidebar-toggle" onclick="toggleSidebar()">
                    <i class="fas fa-bars"></i> <span>Menu</span>
                </button>
                <ul class="sidebar-menu">
                    <li><a href="#" class="nav-link active" data-page="dashboard"><i class="fas fa-tachometer-alt"></i> <span>Dashboard</span></a></li>
                    
                    <li class="dropdown-toggle">
                        <a href="#" class="nav-link dropdown-main">
                            <i class="fas fa-box"></i> <span>Materials Management</span>
                        </a>
                        <ul class="dropdown-menu">
                            <li><a href="#" class="nav-link" data-page="register-material"><i class="fas fa-plus-circle"></i> <span>Register Material</span></a></li>
                            <li><a href="#" class="nav-link" data-page="materials-list"><i class="fas fa-boxes"></i> <span>All Materials</span></a></li>
                            <li><a href="#" class="nav-link" data-page="outside-materials"><i class="fas fa-external-link-alt"></i> <span>Outside Materials</span></a></li>
                            <li><a href="#" class="nav-link" data-page="taken-materials"><i class="fas fa-check-circle"></i> <span>Taken Outside</span></a></li>
                        </ul>
                    </li>

                    <li class="dropdown-toggle">
                        <a href="#" class="nav-link dropdown-main">
                            <i class="fas fa-car"></i> <span>Vehicle System</span>
                        </a>
                        <ul class="dropdown-menu">
                            <li><a href="#" class="nav-link" data-page="gate-scan"><i class="fas fa-qrcode"></i> <span>Scan Gate Pass</span></a></li>
                            <li><a href="#" class="nav-link" data-page="vehicle-reports"><i class="fas fa-chart-bar"></i> <span>Vehicle Reports</span></a></li>
                        </ul>
                    </li>

                    <!-- People Management Menu -->
                    <li class="dropdown-toggle">
                        <a href="#" class="nav-link dropdown-main">
                            <i class="fas fa-users"></i> <span>People Management</span>
                        </a>
                        <ul class="dropdown-menu">
                            <li><a href="#" class="nav-link" data-page="visitors"><i class="fas fa-user-plus"></i> <span>Add Visitor</span></a></li>
                            <li><a href="#" class="nav-link" data-page="all-visitors"><i class="fas fa-users"></i> <span>All Visitors</span></a></li>
                            <li><a href="#" class="nav-link" data-page="inside-visitors"><i class="fas fa-building"></i> <span>Visitors Inside</span></a></li>
                            <li><a href="#" class="nav-link" data-page="soldiers-out"><i class="fas fa-user-shield"></i> <span>Soldiers Out</span></a></li>
                            <li><a href="#" class="nav-link" data-page="add-soldier-out"><i class="fas fa-sign-out-alt"></i> <span>Add Soldier Out</span></a></li>
                        </ul>
                    </li>
                </ul>
            </div>
        </div>

        <!-- Content Area -->
        <div class="content">
            <!-- Success/Error Messages -->
            <?php if ($success): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success); ?>
                </div>
            <?php endif; ?>
            
            <?php if ($error): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>

            <!-- Dashboard Page -->
            <div class="page-content active" id="dashboard">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">Gatekeeper Dashboard</h1>
                        <p class="page-description">Welcome, <?php echo htmlspecialchars($_SESSION['full_name'] ?? 'User'); ?>! Complete gate management overview.</p>
                    </div>
                    <div>
                        <div class="current-time" style="font-size: 1.2rem; font-weight: 600; color: var(--primary);"></div>
                        <div class="current-date" style="font-size: 0.9rem; color: #666;"></div>
                    </div>
                </div>
                
                <!-- People Management Quick Stats -->
                <div class="people-cards">
                    <div class="people-card visitors">
                        <div class="icon">
                            <i class="fas fa-users"></i>
                        </div>
                        <div class="count"><?php echo $people_stats['total_visitors'] ?? 0; ?></div>
                        <div class="label">Total Visitors</div>
                    </div>
                    
                    <div class="people-card inside">
                        <div class="icon">
                            <i class="fas fa-building"></i>
                        </div>
                        <div class="count"><?php echo $people_stats['visitors_inside'] ?? 0; ?></div>
                        <div class="label">Visitors Inside</div>
                    </div>
                    
                    <div class="people-card soldiers">
                        <div class="icon">
                            <i class="fas fa-user-shield"></i>
                        </div>
                        <div class="count"><?php echo $people_stats['today_soldiers_out'] ?? 0; ?></div>
                        <div class="label">Soldiers Out Today</div>
                    </div>
                    
                    <div class="people-card outside">
                        <div class="icon">
                            <i class="fas fa-sign-out-alt"></i>
                        </div>
                        <div class="count"><?php echo $people_stats['soldiers_outside'] ?? 0; ?></div>
                        <div class="label">Soldiers Outside</div>
                    </div>
                </div>

                <!-- Materials Quick Stats -->
                <div class="dashboard-cards">
                    <div class="stat-card">
                        <i class="fas fa-box fa-lg"></i>
                        <div class="stat"><?php echo $gatekeeper_stats['total_materials'] ?? 0; ?></div>
                        <p>Total Materials</p>
                    </div>
                    
                    <div class="stat-card">
                        <i class="fas fa-user-check fa-lg"></i>
                        <div class="stat"><?php echo $gatekeeper_stats['my_materials'] ?? 0; ?></div>
                        <p>My Registered Materials</p>
                    </div>
                    
                    <div class="stat-card">
                        <i class="fas fa-calendar-day fa-lg"></i>
                        <div class="stat"><?php echo $gatekeeper_stats['today_materials'] ?? 0; ?></div>
                        <p>Today's Materials</p>
                    </div>
                    
                    <div class="stat-card">
                        <i class="fas fa-car fa-lg"></i>
                        <div class="stat"><?php echo $vehicle_stats['total_vehicles'] ?? 0; ?></div>
                        <p>Total Vehicles</p>
                    </div>
                </div>

                <!-- Status Cards -->
                <div class="vehicle-stats">
                    <div class="stat-card">
                        <i class="fas fa-paper-plane fa-lg"></i>
                        <div class="stat"><?php echo $gatekeeper_stats['outside_pending'] ?? 0; ?></div>
                        <p>Pending Outside</p>
                    </div>
                    
                    <div class="stat-card">
                        <i class="fas fa-check-circle fa-lg"></i>
                        <div class="stat"><?php echo $gatekeeper_stats['outside_taken'] ?? 0; ?></div>
                        <p>Taken Outside</p>
                    </div>
                    
                    <div class="stat-card">
                        <i class="fas fa-passport fa-lg"></i>
                        <div class="stat"><?php echo $vehicle_stats['today_passes'] ?? 0; ?></div>
                        <p>Today's Gate Passes</p>
                    </div>
                    
                    <div class="stat-card">
                        <i class="fas fa-external-link-alt fa-lg"></i>
                        <div class="stat"><?php echo $vehicle_stats['outside_vehicles'] ?? 0; ?></div>
                        <p>Vehicles Outside</p>
                    </div>
                </div>

                <!-- Quick Actions -->
                <div class="quick-actions">
                    <button class="btn btn-primary" onclick="showPage('visitors')">
                        <i class="fas fa-user-plus"></i> Add Visitor
                    </button>
                    <button class="btn btn-info" onclick="showPage('gate-scan')">
                        <i class="fas fa-qrcode"></i> Scan Gate Pass
                    </button>
                    <button class="btn btn-warning" onclick="showPage('register-material')">
                        <i class="fas fa-box"></i> Register Material
                    </button>
                    <button class="btn btn-success" onclick="showPage('add-soldier-out')">
                        <i class="fas fa-user-shield"></i> Add Soldier Out
                    </button>
                </div>

                <!-- Recent Activity Timeline -->
                <div class="timeline-view">
                    <h3><i class="fas fa-history"></i> Recent Activity</h3>
                    <div id="activityTimeline">
                        <?php if (!empty($recent_activity)): ?>
                            <?php foreach ($recent_activity as $activity): ?>
                                <div class="timeline-item">
                                    <div class="timeline-marker"></div>
                                    <div class="timeline-content">
                                        <div class="timeline-time"><?php echo date('h:i A', strtotime($activity['timestamp'])); ?></div>
                                        <div class="timeline-title">
                                            <?php echo htmlspecialchars($activity['activity']); ?>
                                            <span class="badge badge-<?php echo $activity['type'] === 'visitor' ? 'info' : 'primary'; ?> ml-1">
                                                <?php echo $activity['type'] === 'visitor' ? 'Visitor' : 'Soldier'; ?>
                                            </span>
                                        </div>
                                        <div class="timeline-details"><?php echo htmlspecialchars($activity['description']); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-history"></i>
                                <h4>No Recent Activity</h4>
                                <p>No recent visitor or soldier activity.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Charts Section -->
                <div class="chart-container">
                    <div class="chart-card">
                        <h3>Materials Distribution</h3>
                        <div class="chart-wrapper">
                            <canvas id="statusChart"></canvas>
                        </div>
                    </div>
                    
                    <div class="chart-card">
                        <h3>Vehicle Status</h3>
                        <div class="chart-wrapper">
                            <canvas id="vehicleChart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Recent Scans -->
                <div class="card">
                    <div class="card-header">
                        <h2>Recent Scans</h2>
                    </div>
                    <div class="activities-list">
                        <?php if (!empty($recent_scans)): ?>
                            <?php foreach ($recent_scans as $scan): ?>
                                <div class="activity-item">
                                    <div class="activity-icon <?php echo $scan['scan_type'] === 'out' ? 'activity-checkout' : 'activity-return'; ?>">
                                        <i class="fas fa-<?php echo $scan['scan_type'] === 'out' ? 'sign-out-alt' : 'sign-in-alt'; ?>"></i>
                                    </div>
                                    <div class="activity-details">
                                        <strong><?php echo htmlspecialchars($scan['plate_number'] ?? 'N/A'); ?> - <?php echo strtoupper($scan['scan_type']); ?></strong>
                                        <div class="activity-date">
                                            <?php echo date('M j, Y g:i A', strtotime($scan['scan_time'])); ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p style="text-align: center; color: #666; padding: 2rem;">No recent scans found.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Register Material Page -->
            <div class="page-content" id="register-material">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">Register New Material</h1>
                        <p class="page-description">Add new materials to the institutional inventory system.</p>
                    </div>
                </div>
                
                <div class="form-container">
                    <form method="POST" action="" id="materialForm">
                        <input type="hidden" name="register_material" value="1">
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="name">Material Name *</label>
                                <input type="text" id="name" name="name" required placeholder="Enter material name">
                            </div>
                            
                            <div class="form-group">
                                <label for="category">Category *</label>
                                <select id="category" name="category" required>
                                    <option value="">Select category</option>
                                    <?php foreach ($material_categories as $category): ?>
                                        <option value="<?php echo htmlspecialchars($category); ?>"><?php echo htmlspecialchars($category); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="description">Description</label>
                            <textarea id="description" name="description" rows="3" placeholder="Detailed description of the material"></textarea>
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="size">Size/Dimensions</label>
                                <input type="text" id="size" name="size" placeholder="e.g., 10x20x30 cm">
                            </div>
                            
                            <div class="form-group">
                                <label for="quantity">Quantity *</label>
                                <input type="number" id="quantity" name="quantity" min="1" value="1" required>
                            </div>
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="barcode">Barcode/Serial Number (Optional)</label>
                                <input type="text" id="barcode" name="barcode" placeholder="Scan or enter barcode">
                                <small>Leave empty if product doesn't have barcode</small>
                            </div>
                            
                            <div class="form-group">
                                <label for="telephone">Receiver Telephone *</label>
                                <input type="text" id="telephone" name="telephone" required placeholder="+255XXXXXXXXX">
                                <small>Will automatically match with cadet records</small>
                            </div>
                        </div>
                        
                        <h3>Supplier Information</h3>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="supplier_name">Supplier Name *</label>
                                <input type="text" id="supplier_name" name="supplier_name" required placeholder="Company or individual name">
                            </div>
                            
                            <div class="form-group">
                                <label for="supplier_contact">Supplier Contact *</label>
                                <input type="text" id="supplier_contact" name="supplier_contact" required placeholder="Phone number">
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="supplier_email">Supplier Email</label>
                            <input type="email" id="supplier_email" name="supplier_email" placeholder="email@supplier.com">
                        </div>
                        
                        <div class="form-group">
                            <label for="notes">Additional Notes</label>
                            <textarea id="notes" name="notes" rows="3" placeholder="Any special instructions or notes"></textarea>
                        </div>
                        
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-save"></i> Register Material
                        </button>
                        <button type="reset" class="btn btn-secondary">
                            <i class="fas fa-undo"></i> Clear Form
                        </button>
                    </form>
                </div>
            </div>

            <!-- Materials List Page -->
            <div class="page-content" id="materials-list">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">All Materials</h1>
                        <p class="page-description">Complete list of all materials in the system with cadet assignments.</p>
                    </div>
                    <button class="btn btn-primary" onclick="showPage('register-material')">
                        <i class="fas fa-plus"></i> Add New Material
                    </button>
                </div>
                
                <div class="table-container">
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th>Code</th>
                                    <th>Name</th>
                                    <th>Category</th>
                                    <th>Quantity</th>
                                    <th>Barcode</th>
                                    <th>Receiver Cadet</th>
                                    <th>Telephone</th>
                                    <th>Date Added</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($materials)): ?>
                                    <?php foreach ($materials as $material): ?>
                                        <tr>
    <td><strong><?php echo htmlspecialchars($material['material_code'] ?? ''); ?></strong></td>
    <td><?php echo htmlspecialchars($material['name'] ?? ''); ?></td>
    <td><?php echo htmlspecialchars($material['category'] ?? ''); ?></td>
    <td><?php echo htmlspecialchars($material['quantity'] ?? ''); ?></td>
    <td><code><?php echo htmlspecialchars($material['barcode'] ?? 'N/A'); ?></code></td>
    <td>
        <?php if (!empty($material['fname'])): ?>
            <strong><?php echo htmlspecialchars(($material['fname'] ?? '') . ' ' . ($material['lname'] ?? '')); ?></strong>
            <br><small>Roll: <?php echo htmlspecialchars($material['rollno'] ?? ''); ?></small>
        <?php else: ?>
            <span class="no-match">No cadet match</span>
        <?php endif; ?>
    </td>
    <td><?php echo htmlspecialchars($material['telephone'] ?? ''); ?></td>
    <td><?php echo !empty($material['registered_date']) ? date('M j, Y g:i A', strtotime($material['registered_date'])) : 'N/A'; ?></td>
    <td>
        <?php 
        $status = $material['status'] ?? '';
        if ($status == 'available' || $status == null || $status == ''): ?>
            <span class="badge badge-available">Available</span>
        <?php elseif ($status == 'outside_institution'): ?>
            <span class="badge badge-warning">Outside</span>
        <?php elseif ($status == 'taken_outside'): ?>
            <span class="badge badge-success">Taken</span>
        <?php else: ?>
            <span class="badge badge-info"><?php echo ucfirst($status); ?></span>
        <?php endif; ?>
    </td>
    <td>
        <button class="btn btn-warning btn-sm" onclick="editMaterial(<?php echo $material['material_id'] ?? 0; ?>)">
            <i class="fas fa-edit"></i> Edit
        </button>
        <?php 
        $status = $material['status'] ?? '';
        if ($status == 'available' || $status == null || $status == ''): ?>
            <button class="btn btn-primary btn-sm" onclick="sendOutside(<?php echo $material['material_id'] ?? 0; ?>)">
                <i class="fas fa-paper-plane"></i> Send Out
            </button>
        <?php endif; ?>
    </td>
</tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="10" style="text-align: center; padding: 2rem;">
                                            <p>No materials found in the system.</p>
                                            <button class="btn btn-primary" onclick="showPage('register-material')">
                                                <i class="fas fa-plus"></i> Register First Material
                                            </button>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Outside Materials Page -->
            <div class="page-content" id="outside-materials">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">Materials Outside Institution</h1>
                        <p class="page-description">Manage materials sent outside the institution. Track pending and confirmed taken items.</p>
                    </div>
                    <button class="btn btn-primary" onclick="showSendOutsideForm()">
                        <i class="fas fa-paper-plane"></i> Send Material Outside
                    </button>
                </div>

                <div class="table-container">
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th>Cadet Name</th>
                                    <th>Roll No</th>
                                    <th>Phone</th>
                                    <th>Material</th>
                                    <th>Sent To</th>
                                    <th>Contact</th>
                                    <th>Reason</th>
                                    <th>Sent Date</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($outside_materials)): ?>
                                    <?php foreach ($outside_materials as $material): ?>
                                        <tr>
                                            <td>
                                                <?php if ($material['fname']): ?>
                                                    <strong><?php echo htmlspecialchars($material['fname'] . ' ' . $material['lname']); ?></strong>
                                                <?php else: ?>
                                                    <span class="no-match">Not assigned</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($material['rollno'] ?? 'N/A'); ?></td>
                                            <td><?php echo htmlspecialchars($material['telephone']); ?></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($material['name']); ?></strong><br>
                                                <small>Code: <?php echo htmlspecialchars($material['material_code']); ?></small>
                                            </td>
                                            <td><?php echo htmlspecialchars($material['sent_to_person'] ?? 'N/A'); ?></td>
                                            <td><?php echo htmlspecialchars($material['sent_to_contact'] ?? 'N/A'); ?></td>
                                            <td><?php echo htmlspecialchars($material['reason'] ?? 'N/A'); ?></td>
                                            <td><?php echo $material['sent_date'] ? date('M j, Y', strtotime($material['sent_date'])) : 'N/A'; ?></td>
                                            <td>
                                                <?php if ($material['status'] == 'outside_institution'): ?>
                                                    <span class="badge badge-warning">At Institution</span>
                                                <?php else: ?>
                                                    <span class="badge badge-success">Taken Out</span>
                                                    <?php if (isset($material['taken_date']) && $material['taken_date']): ?>
                                                        <br>
                                                        <small><?php echo date('M j, Y', strtotime($material['taken_date'])); ?></small>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($material['status'] == 'outside_institution'): ?>
                                                    <button class="btn btn-success btn-sm" onclick="markAsTaken(<?php echo $material['material_id']; ?>)">
                                                        <i class="fas fa-check"></i> Mark as Taken
                                                    </button>
                                                <?php else: ?>
                                                    <span class="text-muted">Completed</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="10" style="text-align: center; padding: 2rem;">
                                            <p>No materials sent outside institution yet.</p>
                                            <button class="btn btn-primary" onclick="showSendOutsideForm()">
                                                <i class="fas fa-paper-plane"></i> Send First Material Outside
                                            </button>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Taken Outside Materials Page -->
            <div class="page-content" id="taken-materials">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">Materials Taken Outside</h1>
                        <p class="page-description">All materials confirmed as taken outside the institution with complete details.</p>
                    </div>
                </div>

                <div class="table-container">
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th>Cadet Name</th>
                                    <th>Roll No</th>
                                    <th>Phone</th>
                                    <th>Material</th>
                                    <th>Sent To</th>
                                    <th>Contact</th>
                                    <th>Reason</th>
                                    <th>Sent Date</th>
                                    <th>Taken Date</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                try {
                                    $taken_materials = $conn->query("
                                        SELECT m.*, c.fname, c.lname, c.rollno, c.number as cadet_phone
                                        FROM materials m 
                                        LEFT JOIN cadet c ON m.telephone = c.number 
                                        WHERE m.status = 'taken_outside'
                                        ORDER BY m.taken_date DESC, m.sent_date DESC
                                    ")->fetchAll(PDO::FETCH_ASSOC);
                                } catch (PDOException $e) {
                                    $taken_materials = [];
                                }
                                
                                if (!empty($taken_materials)): 
                                    foreach ($taken_materials as $material): 
                                ?>
                                    <tr>
                                        <td>
                                            <?php if ($material['fname']): ?>
                                                <strong><?php echo htmlspecialchars($material['fname'] . ' ' . $material['lname']); ?></strong>
                                            <?php else: ?>
                                                <span class="no-match">Not assigned</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo htmlspecialchars($material['rollno'] ?? 'N/A'); ?></td>
                                        <td><?php echo htmlspecialchars($material['telephone']); ?></td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($material['name']); ?></strong><br>
                                            <small>Code: <?php echo htmlspecialchars($material['material_code']); ?></small>
                                        </td>
                                        <td><?php echo htmlspecialchars($material['sent_to_person'] ?? 'N/A'); ?></td>
                                        <td><?php echo htmlspecialchars($material['sent_to_contact'] ?? 'N/A'); ?></td>
                                        <td><?php echo htmlspecialchars($material['reason'] ?? 'N/A'); ?></td>
                                        <td><?php echo $material['sent_date'] ? date('M j, Y', strtotime($material['sent_date'])) : 'N/A'; ?></td>
                                        <td>
                                            <?php if (isset($material['taken_date']) && $material['taken_date']): ?>
                                                <?php echo date('M j, Y g:i A', strtotime($material['taken_date'])); ?>
                                            <?php else: ?>
                                                <span class="text-muted">Not recorded</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge badge-success">Taken Outside</span>
                                        </td>
                                    </tr>
                                <?php 
                                    endforeach; 
                                else: 
                                ?>
                                    <tr>
                                        <td colspan="10" style="text-align: center; padding: 2rem;">
                                            <p>No materials confirmed as taken outside yet.</p>
                                            <a href="#" class="btn btn-primary nav-link" data-page="outside-materials">
                                                <i class="fas fa-external-link-alt"></i> View Materials Ready for Confirmation
                                            </a>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Gate Scan Page -->
            <div class="page-content" id="gate-scan">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">Gate Pass QR Scanner</h1>
                        <p class="page-description">Scan vehicle gate passes to record entries and exits.</p>
                    </div>
                </div>
                
                <div class="scan-container">
                    <h3><i class="fas fa-qrcode"></i> Scan Gate Pass QR Code</h3>
                    <p>Select scan type and use camera to scan QR code:</p>
                    
                    <div class="scan-type-selector">
                        <button class="scan-type-btn active" data-type="out" onclick="setScanType('out')">
                            <i class="fas fa-sign-out-alt"></i> Vehicle Exit (Out)
                        </button>
                        <button class="scan-type-btn" data-type="in" onclick="setScanType('in')">
                            <i class="fas fa-sign-in-alt"></i> Vehicle Return (In)
                        </button>
                    </div>
                    
                    <div id="scanInstructions" class="alert alert-info">
                        <i class="fas fa-car-side"></i>
                        <strong>Scan Vehicle Exit:</strong> Scan QR code when vehicle leaves the institution. The gate pass can only be scanned OUT once.
                    </div>

                    <!-- Mobile Instructions -->
                    <div id="mobileInstructions" style="display: none; margin-bottom: 1rem;"></div>

                    <!-- Camera Selection -->
                    <div class="form-group" style="max-width: 500px; margin: 0 auto 1rem auto;">
                        <label for="cameraSelect"><i class="fas fa-camera"></i> Select Camera</label>
                        <select id="cameraSelect" class="form-control" onchange="changeCamera(this.value)">
                            <option value="">Loading cameras...</option>
                        </select>
                        <small>Select your preferred camera</small>
                    </div>
                    
                    <div id="qr-reader"></div>

                    <!-- Camera Error Display -->
                    <div id="cameraError" class="camera-error" style="display: none;">
                        <h4><i class="fas fa-video-slash"></i> Camera Access Required</h4>
                        <p>To use the QR scanner, please allow camera access in your browser.</p>
                        <p><strong>For external cameras:</strong> Make sure your camera is connected and selected as the default camera.</p>
                        <div class="scan-controls">
                            <button class="btn btn-primary" onclick="retryCamera()">
                                <i class="fas fa-redo"></i> Retry Camera
                            </button>
                            <button class="btn btn-info" onclick="showCameraSettings()">
                                <i class="fas fa-cog"></i> Camera Settings
                            </button>
                            <button class="btn btn-warning" onclick="testMobileCamera()">
                                <i class="fas fa-bug"></i> Test Camera
                            </button>
                        </div>
                    </div>
                    
                    <div class="scan-controls">
                        <button id="startScannerBtn" class="btn btn-primary" onclick="startScanner()">
                            <i class="fas fa-camera"></i> Start Camera Scanner
                        </button>
                        <button id="stopScannerBtn" class="btn btn-secondary" style="display: none;" onclick="stopScanner()">
                            <i class="fas fa-stop"></i> Stop Camera
                        </button>
                    </div>
                </div>

                <!-- Quick Gate Pass Entry -->
                <div class="form-container">
                    <h3><i class="fas fa-keyboard"></i> Quick Gate Pass Entry</h3>
                    <p>Enter gate pass number to record vehicle movement:</p>
                    
                    <form method="POST" action="" id="quickScanForm">
                        <input type="hidden" name="process_manual_qr" value="1">
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="gatePassNumber">Gate Pass Number *</label>
                                <input type="text" id="gatePassNumber" name="qr_data" required 
                                       placeholder="Example: GP20251112123722169"
                                       style="font-family: monospace; font-size: 1.2rem; text-align: center; padding: 12px;">
                                <small>Enter the gate pass number exactly as shown on the pass</small>
                            </div>
                            
                            <div class="form-group">
                                <label for="scanType">Action Type *</label>
                                <select id="scanType" name="scan_type" required class="form-control">
                                    <option value="out">🚗 Vehicle Exit (Out)</option>
                                    <option value="in">🏠 Vehicle Return (In)</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="scan-controls">
                            <button type="submit" class="btn btn-primary btn-lg" style="padding: 12px 24px; font-size: 1.1rem;">
                                <i class="fas fa-check-circle"></i> Process Gate Pass
                            </button>
                            
                            <button type="button" class="btn btn-outline-info" onclick="fillExample()">
                                <i class="fas fa-bolt"></i> Fill Example
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Recent Scans -->
                <div class="table-container">
                    <div class="page-header">
                        <h3>Recent Scans</h3>
                    </div>
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th>Pass Number</th>
                                    <th>Vehicle</th>
                                    <th>Scan Type</th>
                                    <th>Scan Time</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent_scans as $scan): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($scan['pass_number'] ?? 'N/A'); ?></strong></td>
                                    <td>
                                        <?php echo htmlspecialchars($scan['plate_number'] ?? 'N/A'); ?>
                                        <br><small><?php echo htmlspecialchars($scan['vehicle_type'] ?? 'N/A'); ?></small>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?php echo $scan['scan_type'] == 'out' ? 'warning' : 'success'; ?>">
                                            <?php echo strtoupper($scan['scan_type']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php echo date('M j, Y', strtotime($scan['scan_date'])); ?>
                                        <br><small><?php echo $scan['scan_time_only']; ?></small>
                                    </td>
                                    <td>
                                        <span class="badge badge-success">Recorded</span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Vehicle Reports Page -->
            <div class="page-content" id="vehicle-reports">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">Vehicle Scan Reports</h1>
                        <p class="page-description">View vehicles scanned out and scanned in with exact timestamps.</p>
                    </div>
                    <button class="btn btn-info" onclick="refreshReports()">
                        <i class="fas fa-sync-alt"></i> Refresh
                    </button>
                </div>
                
                <!-- Quick Stats -->
                <div class="dashboard-cards">
                    <div class="stat-card">
                        <i class="fas fa-sign-out-alt fa-lg" style="color: #e74c3c;"></i>
                        <div class="stat"><?php
                            try {
                                $scanned_out = $conn->query("
                                    SELECT COUNT(DISTINCT gp.pass_id) as count 
                                    FROM gate_scans gs
                                    JOIN gate_passes gp ON gs.pass_id = gp.pass_id
                                    WHERE gs.scan_type = 'out'
                                    AND DATE(gs.scan_time) = CURDATE()
                                ")->fetch()['count'];
                                echo $scanned_out;
                            } catch (PDOException $e) {
                                echo '0';
                            }
                        ?></div>
                        <p>Scanned Out Today</p>
                    </div>
                    
                    <div class="stat-card">
                        <i class="fas fa-sign-in-alt fa-lg" style="color: #27ae60;"></i>
                        <div class="stat"><?php
                            try {
                                $scanned_in = $conn->query("
                                    SELECT COUNT(DISTINCT gp.pass_id) as count 
                                    FROM gate_scans gs
                                    JOIN gate_passes gp ON gs.pass_id = gp.pass_id
                                    WHERE gs.scan_type = 'in'
                                    AND DATE(gs.scan_time) = CURDATE()
                                ")->fetch()['count'];
                                echo $scanned_in;
                            } catch (PDOException $e) {
                                echo '0';
                            }
                        ?></div>
                        <p>Scanned In Today</p>
                    </div>
                    
                    <div class="stat-card">
                        <i class="fas fa-exchange-alt fa-lg" style="color: #3498db;"></i>
                        <div class="stat"><?php
                            try {
                                $completed_trips = $conn->query("
                                    SELECT COUNT(DISTINCT gp.pass_id) as count 
                                    FROM gate_scans gs_out
                                    JOIN gate_scans gs_in ON gs_out.pass_id = gs_in.pass_id
                                    JOIN gate_passes gp ON gs_out.pass_id = gp.pass_id
                                    WHERE gs_out.scan_type = 'out'
                                    AND gs_in.scan_type = 'in'
                                    AND DATE(gs_out.scan_time) = CURDATE()
                                ")->fetch()['count'];
                                echo $completed_trips;
                            } catch (PDOException $e) {
                                echo '0';
                            }
                        ?></div>
                        <p>Completed Trips Today</p>
                    </div>
                    
                    <div class="stat-card">
                        <i class="fas fa-car-side fa-lg" style="color: #f39c12;"></i>
                        <div class="stat"><?php
                            try {
                                $still_out = $conn->query("
                                    SELECT COUNT(DISTINCT gp.pass_id) as count 
                                    FROM gate_scans gs_out
                                    JOIN gate_passes gp ON gs_out.pass_id = gp.pass_id
                                    LEFT JOIN gate_scans gs_in ON gs_out.pass_id = gs_in.pass_id AND gs_in.scan_type = 'in'
                                    WHERE gs_out.scan_type = 'out'
                                    AND gs_in.scan_id IS NULL
                                    AND gp.status = 'outside'
                                ")->fetch()['count'];
                                echo $still_out;
                            } catch (PDOException $e) {
                                echo '0';
                            }
                        ?></div>
                        <p>Still Outside</p>
                    </div>
                </div>
                
                <!-- Filter Section -->
                <div class="form-container" style="margin-bottom: 1rem;">
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="scanDate">Scan Date</label>
                            <input type="date" id="scanDate" class="form-control" value="<?php echo date('Y-m-d'); ?>" onchange="filterByDate()">
                        </div>
                        
                        <div class="form-group">
                            <label for="scanTypeFilter">Scan Type</label>
                            <select id="scanTypeFilter" class="form-control" onchange="filterByScanType()">
                                <option value="all">All Scans</option>
                                <option value="out">Out Scans Only</option>
                                <option value="in">In Scans Only</option>
                                <option value="completed">Completed Trips</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="searchPlate">Search Plate</label>
                            <input type="text" id="searchPlate" class="form-control" placeholder="Enter plate number..." onkeyup="searchByPlate()">
                        </div>
                    </div>
                </div>
                
                <!-- Scan Reports Table -->
                <div class="table-container">
                    <div class="table-wrapper">
                        <table id="scanReportsTable">
                            <thead>
                                <tr>
                                    <th>Scan Time</th>
                                    <th>Vehicle</th>
                                    <th>Scan Type</th>
                                    <th>Pass Number</th>
                                    <th>Destination</th>
                                    <th>Driver</th>
                                    <th>Scan Notes</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody id="scanReportsBody">
                                <?php
                                try {
                                    // Get all scans with vehicle and pass details
                                    $scans = $conn->query("
                                        SELECT 
                                            gs.scan_id,
                                            gs.scan_time,
                                            gs.scan_type,
                                            gs.notes as scan_notes,
                                            gp.pass_number,
                                            gp.destination,
                                            gp.description as mission,
                                            v.plate_number,
                                            v.vehicle_type,
                                            v.model,
                                            d.fname as driver_fname,
                                            d.lname as driver_lname,
                                            gp.status,
                                            CASE 
                                                WHEN gs.scan_type = 'out' THEN 'Scanned Out'
                                                WHEN gs.scan_type = 'in' THEN 'Scanned In'
                                                ELSE gs.scan_type
                                            END as scan_action
                                        FROM gate_scans gs
                                        JOIN gate_passes gp ON gs.pass_id = gp.pass_id
                                        LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
                                        LEFT JOIN workers d ON gp.driver_id = d.worker_id
                                        ORDER BY gs.scan_time DESC
                                        LIMIT 100
                                    ")->fetchAll(PDO::FETCH_ASSOC);
                                    
                                    if (!empty($scans)) {
                                        foreach ($scans as $scan) {
                                            // Format scan time
                                            $scan_time = date('h:i:s A', strtotime($scan['scan_time']));
                                            $scan_date = date('M j, Y', strtotime($scan['scan_time']));
                                            
                                            // Determine status and styling
                                            $status_class = '';
                                            $status_text = $scan['status'];
                                            
                                            switch($scan['status']) {
                                                case 'outside':
                                                    $status_class = 'badge-warning';
                                                    $status_text = 'Outside';
                                                    break;
                                                case 'returned':
                                                    $status_class = 'badge-success';
                                                    $status_text = 'Returned';
                                                    break;
                                                case 'approved':
                                                    $status_class = 'badge-info';
                                                    $status_text = 'Approved';
                                                    break;
                                                default:
                                                    $status_class = 'badge-secondary';
                                            }
                                            
                                            // Scan type styling
                                            $scan_class = $scan['scan_type'] == 'out' ? 'badge-danger' : 'badge-success';
                                            $scan_icon = $scan['scan_type'] == 'out' ? 'fa-sign-out-alt' : 'fa-sign-in-alt';
                                            
                                            echo '<tr data-scan-date="' . date('Y-m-d', strtotime($scan['scan_time'])) . '"
                                                    data-scan-type="' . $scan['scan_type'] . '"
                                                    data-plate="' . strtolower($scan['plate_number']) . '">';
                                            
                                            // Scan Time
                                            echo '<td>';
                                            echo '<strong>' . $scan_time . '</strong><br>';
                                            echo '<small>' . $scan_date . '</small>';
                                            echo '</td>';
                                            
                                            // Vehicle
                                            echo '<td>';
                                            echo '<strong>' . htmlspecialchars($scan['plate_number']) . '</strong><br>';
                                            echo '<small>' . htmlspecialchars($scan['vehicle_type']) . ' • ' . htmlspecialchars($scan['model']) . '</small>';
                                            echo '</td>';
                                            
                                            // Scan Type
                                            echo '<td>';
                                            echo '<span class="badge ' . $scan_class . '">';
                                            echo '<i class="fas ' . $scan_icon . '"></i> ' . $scan['scan_action'];
                                            echo '</span>';
                                            echo '</td>';
                                            
                                            // Pass Number
                                            echo '<td><code>' . htmlspecialchars($scan['pass_number']) . '</code></td>';
                                            
                                            // Destination
                                            echo '<td>' . htmlspecialchars($scan['destination']) . '</td>';
                                            
                                            // Driver
                                            echo '<td>';
                                            if ($scan['driver_fname']) {
                                                echo htmlspecialchars($scan['driver_fname'] . ' ' . $scan['driver_lname']);
                                            } else {
                                                echo '<span class="text-muted">No driver</span>';
                                            }
                                            echo '</td>';
                                            
                                            // Scan Notes
                                            echo '<td>';
                                            if ($scan['scan_notes']) {
                                                echo htmlspecialchars($scan['scan_notes']);
                                            } else {
                                                echo '<span class="text-muted">No notes</span>';
                                            }
                                            echo '</td>';
                                            
                                            // Status
                                            echo '<td><span class="badge ' . $status_class . '">' . $status_text . '</span></td>';
                                            
                                            echo '</tr>';
                                        }
                                    } else {
                                        echo '<tr><td colspan="8" style="text-align: center; padding: 2rem;">';
                                        echo '<div style="color: #666; margin-bottom: 1rem;">';
                                        echo '<i class="fas fa-qrcode fa-3x" style="margin-bottom: 1rem;"></i>';
                                        echo '<h3>No Scan Records Found</h3>';
                                        echo '<p>No vehicles have been scanned yet.</p>';
                                        echo '<p>Scan records will appear here after scanning gate passes at the gate.</p>';
                                        echo '</div>';
                                        echo '<div class="scan-controls">';
                                        echo '<button class="btn btn-primary" onclick="showPage(\'gate-scan\')">';
                                        echo '<i class="fas fa-qrcode"></i> Go to Gate Scanner';
                                        echo '</button>';
                                        echo '</div>';
                                        echo '</td></tr>';
                                    }
                                    
                                } catch (PDOException $e) {
                                    echo '<tr><td colspan="8" style="text-align: center; padding: 2rem; color: #e74c3c;">';
                                    echo '<h3>Database Error</h3>';
                                    echo '<p>Error loading scan reports: ' . htmlspecialchars($e->getMessage()) . '</p>';
                                    echo '</td></tr>';
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                
                <!-- Today's Scan Summary -->
                <div class="form-container" style="margin-top: 1.5rem;">
                    <h3><i class="fas fa-calendar-day"></i> Today's Scan Activity</h3>
                    <div class="form-grid">
                        <div class="form-group">
                            <div class="info-box">
                                <h4>Recent Out Scans</h4>
                                <div style="max-height: 150px; overflow-y: auto;">
                                    <?php
                                    try {
                                        $today_out_scans = $conn->query("
                                            SELECT v.plate_number, gs.scan_time, gp.destination
                                            FROM gate_scans gs
                                            JOIN gate_passes gp ON gs.pass_id = gp.pass_id
                                            LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
                                            WHERE gs.scan_type = 'out'
                                            AND DATE(gs.scan_time) = CURDATE()
                                            ORDER BY gs.scan_time DESC
                                            LIMIT 10
                                        ")->fetchAll(PDO::FETCH_ASSOC);
                                        
                                        if (!empty($today_out_scans)) {
                                            echo '<table style="width: 100%; font-size: 0.9rem;">';
                                            foreach ($today_out_scans as $scan) {
                                                $time = date('h:i A', strtotime($scan['scan_time']));
                                                echo '<tr>';
                                                echo '<td><strong>' . htmlspecialchars($scan['plate_number']) . '</strong></td>';
                                                echo '<td>' . $time . '</td>';
                                                echo '<td>' . htmlspecialchars($scan['destination']) . '</td>';
                                                echo '</tr>';
                                            }
                                            echo '</table>';
                                        } else {
                                            echo '<p style="color: #666; margin: 0;">No out scans today</p>';
                                        }
                                    } catch (PDOException $e) {
                                        echo '<p style="color: #e74c3c;">Error loading data</p>';
                                    }
                                    ?>
                                </div>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <div class="info-box">
                                <h4>Recent In Scans</h4>
                                <div style="max-height: 150px; overflow-y: auto;">
                                    <?php
                                    try {
                                        $today_in_scans = $conn->query("
                                            SELECT v.plate_number, gs.scan_time, gp.destination
                                            FROM gate_scans gs
                                            JOIN gate_passes gp ON gs.pass_id = gp.pass_id
                                            LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
                                            WHERE gs.scan_type = 'in'
                                            AND DATE(gs.scan_time) = CURDATE()
                                            ORDER BY gs.scan_time DESC
                                            LIMIT 10
                                        ")->fetchAll(PDO::FETCH_ASSOC);
                                        
                                        if (!empty($today_in_scans)) {
                                            echo '<table style="width: 100%; font-size: 0.9rem;">';
                                            foreach ($today_in_scans as $scan) {
                                                $time = date('h:i A', strtotime($scan['scan_time']));
                                                echo '<tr>';
                                                echo '<td><strong>' . htmlspecialchars($scan['plate_number']) . '</strong></td>';
                                                echo '<td>' . $time . '</td>';
                                                echo '<td>' . htmlspecialchars($scan['destination']) . '</td>';
                                                echo '</tr>';
                                            }
                                            echo '</table>';
                                        } else {
                                            echo '<p style="color: #666; margin: 0;">No in scans today</p>';
                                        }
                                    } catch (PDOException $e) {
                                        echo '<p style="color: #e74c3c;">Error loading data</p>';
                                    }
                                    ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ================= PEOPLE MANAGEMENT PAGES ================= -->

            <!-- Add Visitor Page -->
            <div class="page-content" id="visitors">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">Register New Visitor</h1>
                        <p class="page-description">Register visitors entering the institution with expected exit time.</p>
                    </div>
                    <div>
                        <div class="current-time" style="font-size: 1.2rem; font-weight: 600; color: var(--primary);"></div>
                        <div class="current-date" style="font-size: 0.9rem; color: #666;"></div>
                    </div>
                </div>
                
                <!-- Quick Stats -->
                <div class="quick-stats-bar">
                    <div class="stat-item">
                        <span class="number"><?php echo $people_stats['today_visitors'] ?? 0; ?></span>
                        <span class="label">Today's Visitors</span>
                    </div>
                    <div class="stat-item">
                        <span class="number"><?php echo $people_stats['visitors_inside'] ?? 0; ?></span>
                        <span class="label">Currently Inside</span>
                    </div>
                    <div class="stat-item">
                        <span class="number"><?php echo $people_stats['visitors_checked_out'] ?? 0; ?></span>
                        <span class="label">Checked Out</span>
                    </div>
                </div>
                
                <!-- Visitor Registration Form -->
                <div class="form-container">
                    <form method="POST" action="" id="visitorForm">
                        <input type="hidden" name="add_visitor" value="1">
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="full_name">Full Name *</label>
                                <input type="text" id="full_name" name="full_name" required placeholder="Enter full name">
                            </div>
                            
                            <div class="form-group">
                                <label for="identification_type">Identification Type *</label>
                                <select id="identification_type" name="identification_type" required>
                                    <option value="">Select type</option>
                                    <option value="NIDA">NIDA</option>
                                    <option value="Passport">Passport</option>
                                    <option value="Driver License">Driver License</option>
                                    <option value="Voter ID">Voter ID</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="identification_number">Identification Number *</label>
                                <input type="text" id="identification_number" name="identification_number" required 
                                       placeholder="Enter ID number">
                            </div>
                            
                            <div class="form-group">
                                <label for="telephone">Telephone Number</label>
                                <input type="tel" id="telephone" name="telephone" placeholder="+255XXXXXXXXX">
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="email">Email Address (Optional)</label>
                            <input type="email" id="email" name="email" placeholder="visitor@example.com">
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="visiting_who">Visiting (Person/Department) *</label>
                                <input type="text" id="visiting_who" name="visiting_who" required 
                                       placeholder="Name of person or department">
                            </div>
                            
                            <div class="form-group">
                                <label for="department">Department (Optional)</label>
                                <input type="text" id="department" name="department" 
                                       placeholder="Department name">
                            </div>
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="expected_exit_time">Expected Exit Time *</label>
                                <input type="time" id="expected_exit_time" name="expected_exit_time" required 
                                       min="<?php echo date('H:i'); ?>" value="<?php echo date('H:i', strtotime('+2 hours')); ?>">
                                <small>Visitor must exit by this time</small>
                            </div>
                            
                            <div class="form-group">
                                <label for="purpose">Purpose of Visit *</label>
                                <input type="text" id="purpose" name="purpose" required 
                                       placeholder="Reason for visit">
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="materials_entered">Materials Being Entered</label>
                            <textarea id="materials_entered" name="materials_entered" rows="2" 
                                      placeholder="List any materials being brought in (e.g., laptop, tools, packages)"></textarea>
                            <small>Separate items with commas</small>
                        </div>
                        
                        <div class="form-group">
                            <label for="vehicle_details">Vehicle Details (If applicable)</label>
                            <input type="text" id="vehicle_details" name="vehicle_details" 
                                   placeholder="Vehicle plate, model, color">
                        </div>
                        
                        <div class="form-group">
                            <label for="notes">Additional Notes</label>
                            <textarea id="notes" name="notes" rows="2" 
                                      placeholder="Any special instructions or notes"></textarea>
                        </div>
                        
                        <div class="quick-actions-row">
                            <button type="submit" class="btn btn-success">
                                <i class="fas fa-user-plus"></i> Register Visitor
                            </button>
                            <button type="reset" class="btn btn-secondary">
                                <i class="fas fa-redo"></i> Clear Form
                            </button>
                            <a href="#" class="btn btn-info nav-link" data-page="all-visitors">
                                <i class="fas fa-list"></i> View All Visitors
                            </a>
                        </div>
                    </form>
                </div>
                
                <!-- Recent Activity Timeline -->
                <div class="timeline-view">
                    <h3><i class="fas fa-history"></i> Recent Visitor Activity</h3>
                    <div id="visitorActivityTimeline">
                        <?php if (!empty($recent_activity) && array_filter($recent_activity, fn($a) => $a['type'] === 'visitor')): ?>
                            <?php foreach (array_filter($recent_activity, fn($a) => $a['type'] === 'visitor') as $activity): ?>
                                <div class="timeline-item">
                                    <div class="timeline-marker"></div>
                                    <div class="timeline-content">
                                        <div class="timeline-time"><?php echo date('h:i A', strtotime($activity['timestamp'])); ?></div>
                                        <div class="timeline-title">
                                            <?php echo htmlspecialchars($activity['activity']); ?>
                                            <span class="badge badge-info ml-1">Visitor</span>
                                        </div>
                                        <div class="timeline-details"><?php echo htmlspecialchars($activity['description']); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="fas fa-history"></i>
                                <h4>No Recent Visitor Activity</h4>
                                <p>No recent visitor activity recorded.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- All Visitors Page -->
            <div class="page-content" id="all-visitors">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">All Visitors</h1>
                        <p class="page-description">View and manage all visitors registered in the system.</p>
                    </div>
                    <div class="header-actions">
                        <button class="btn btn-primary" onclick="showPage('visitors')">
                            <i class="fas fa-user-plus"></i> Add New Visitor
                        </button>
                        <button class="btn btn-info" onclick="location.reload()">
                            <i class="fas fa-sync-alt"></i> Refresh
                        </button>
                    </div>
                </div>
                
                <!-- Search and Filter -->
                <div class="search-filter-bar">
                    <div class="form-group">
                        <input type="text" id="visitorSearch" class="search-box" 
                               placeholder="Search visitors by name, ID, or code...">
                    </div>
                    <div class="form-group">
                        <select id="visitorStatusFilter" class="form-control" onchange="filterVisitors(this.value)">
                            <option value="all">All Status</option>
                            <option value="inside">Inside Only</option>
                            <option value="checked_out">Checked Out</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <input type="date" id="visitorDateFilter" class="form-control" 
                               value="<?php echo date('Y-m-d'); ?>" 
                               onchange="filterVisitorsByDate()">
                    </div>
                </div>
                
                <!-- Visitors Table -->
                <div class="table-container">
                    <div class="table-wrapper">
                        <table id="visitorsTable">
                            <thead>
                                <tr>
                                    <th>Visitor Code & Time</th>
                                    <th>Name</th>
                                    <th>Identification</th>
                                    <th>Visiting</th>
                                    <th>Expected Exit</th>
                                    <th>Materials</th>
                                    <th>Status</th>
                                    <th>Actual Exit</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody id="visitorsTableBody">
                                <?php if (!empty($visitors)): ?>
                                    <?php foreach ($visitors as $visitor): ?>
                                        <?php
                                        $isOverdue = false;
                                        if ($visitor['status'] === 'inside' && $visitor['expected_exit_time']) {
                                            $expectedDateTime = new DateTime($visitor['expected_exit_time']);
                                            $currentTime = new DateTime();
                                            $isOverdue = $currentTime > $expectedDateTime;
                                        }
                                        ?>
                                        <tr data-visitor-id="<?php echo $visitor['visitor_id']; ?>" 
                                            data-status="<?php echo $visitor['status']; ?>"
                                            data-visitor-date="<?php echo date('Y-m-d', strtotime($visitor['entry_time'])); ?>">
                                            <td>
                                                <strong><?php echo htmlspecialchars($visitor['visitor_code']); ?></strong><br>
                                                <small><?php echo date('h:i A', strtotime($visitor['entry_time'])); ?></small>
                                            </td>
                                            <td><?php echo htmlspecialchars($visitor['full_name']); ?></td>
                                            <td>
                                                <?php echo htmlspecialchars($visitor['identification_type']); ?><br>
                                                <small><?php echo htmlspecialchars($visitor['identification_number']); ?></small>
                                            </td>
                                            <td>
                                                <?php echo htmlspecialchars($visitor['visiting_who']); ?><br>
                                                <small><?php echo htmlspecialchars($visitor['department'] ?? 'N/A'); ?></small>
                                            </td>
                                            <td>
                                                <span class="time-display"><?php echo $visitor['expected_exit_time']; ?></span>
                                                <?php if ($isOverdue): ?>
                                                    <span class="badge badge-danger ml-1">Overdue</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($visitor['materials_entered']): ?>
                                                    <small><?php echo strlen($visitor['materials_entered']) > 50 ? substr(htmlspecialchars($visitor['materials_entered']), 0, 50) . '...' : htmlspecialchars($visitor['materials_entered']); ?></small>
                                                <?php else: ?>
                                                    <span class="text-muted">None</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="status-indicator <?php echo $visitor['status']; ?>">
                                                    <?php echo $visitor['status'] === 'inside' ? 'Inside' : 'Checked Out'; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php echo $visitor['actual_exit_time'] ? date('h:i A', strtotime($visitor['actual_exit_time'])) : 'Not yet'; ?>
                                            </td>
                                            <td>
                                                <div class="btn-group btn-group-sm">
                                                    <button class="btn btn-info btn-sm" onclick="viewVisitorDetails(<?php echo $visitor['visitor_id']; ?>)">
                                                        <i class="fas fa-eye"></i>
                                                    </button>
                                                    <?php if ($visitor['status'] === 'inside'): ?>
                                                        <button class="btn btn-warning btn-sm quick-check-out" 
                                                                data-visitor-id="<?php echo $visitor['visitor_id']; ?>"
                                                                onclick="showCheckOutModal(<?php echo $visitor['visitor_id']; ?>, '<?php echo htmlspecialchars($visitor['full_name']); ?>', '<?php echo $visitor['expected_exit_time']; ?>')">
                                                            <i class="fas fa-sign-out-alt"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="9" style="text-align: center; padding: 2rem;">
                                            <div class="empty-state">
                                                <i class="fas fa-users"></i>
                                                <h4>No Visitors Found</h4>
                                                <p>No visitors have been registered yet.</p>
                                                <button class="btn btn-primary" onclick="showPage('visitors')">
                                                    <i class="fas fa-user-plus"></i> Register First Visitor
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Visitors Inside Page -->
            <div class="page-content" id="inside-visitors">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">Visitors Currently Inside</h1>
                        <p class="page-description">Visitors who are currently inside the institution.</p>
                    </div>
                    <div class="header-actions">
                        <span class="badge badge-warning"><?php echo $people_stats['visitors_inside'] ?? 0; ?> visitors inside</span>
                    </div>
                </div>
                
                <!-- Visitors Inside Cards -->
                <div class="dashboard-cards" id="insideVisitorsContainer">
                    <?php 
                    $inside_visitors = array_filter($visitors, fn($v) => $v['status'] === 'inside');
                    if (!empty($inside_visitors)): 
                        foreach ($inside_visitors as $visitor): 
                            $isOverdue = false;
                            if ($visitor['expected_exit_time']) {
                                $expectedDateTime = new DateTime($visitor['expected_exit_time']);
                                $currentTime = new DateTime();
                                $isOverdue = $currentTime > $expectedDateTime;
                            }
                    ?>
                        <div class="stat-card">
                            <div style="display: flex; justify-content: space-between; align-items: start;">
                                <div>
                                    <h4><?php echo htmlspecialchars($visitor['full_name']); ?></h4>
                                    <p style="font-size: 0.9rem; color: #666; margin-bottom: 0.5rem;">
                                        <i class="fas fa-user-tag"></i> <?php echo htmlspecialchars($visitor['visiting_who']); ?>
                                    </p>
                                </div>
                                <span class="status-indicator inside">Inside</span>
                            </div>
                            
                            <div style="margin: 1rem 0;">
                                <p style="font-size: 0.85rem; margin-bottom: 0.3rem;">
                                    <i class="fas fa-id-card"></i> 
                                    <?php echo htmlspecialchars($visitor['identification_type']); ?>: 
                                    <?php echo htmlspecialchars($visitor['identification_number']); ?>
                                </p>
                                <p style="font-size: 0.85rem; margin-bottom: 0.3rem;">
                                    <i class="fas fa-clock"></i> Entry: 
                                    <?php echo date('h:i A', strtotime($visitor['entry_time'])); ?>
                                </p>
                                <p style="font-size: 0.85rem; margin-bottom: 0.3rem;">
                                    <i class="fas fa-sign-out-alt"></i> Expected Exit: 
                                    <span class="time-display"><?php echo $visitor['expected_exit_time']; ?></span>
                                </p>
                            </div>
                            
                            <?php if ($visitor['materials_entered']): ?>
                                <div style="margin: 0.8rem 0; padding: 0.5rem; background: rgba(52, 152, 219, 0.1); border-radius: 4px;">
                                    <p style="font-size: 0.8rem; margin: 0;">
                                        <i class="fas fa-box"></i> 
                                        <strong>Materials:</strong> 
                                        <?php echo strlen($visitor['materials_entered']) > 40 ? substr(htmlspecialchars($visitor['materials_entered']), 0, 40) . '...' : htmlspecialchars($visitor['materials_entered']); ?>
                                    </p>
                                </div>
                            <?php endif; ?>
                            
                            <?php if ($isOverdue): ?>
                                <div class="overdue-warning">
                                    <i class="fas fa-exclamation-triangle"></i>
                                    <strong>Overdue!</strong> Visitor should have exited by <?php echo $visitor['expected_exit_time']; ?>
                                </div>
                            <?php endif; ?>
                            
                            <div style="display: flex; gap: 0.5rem; margin-top: 1rem;">
                                <button class="btn btn-warning btn-sm" 
                                        style="flex: 1;"
                                        onclick="showCheckOutModal(<?php echo $visitor['visitor_id']; ?>, '<?php echo htmlspecialchars($visitor['full_name']); ?>', '<?php echo $visitor['expected_exit_time']; ?>')">
                                    <i class="fas fa-sign-out-alt"></i> Check Out
                                </button>
                                <button class="btn btn-info btn-sm" 
                                        style="flex: 1;"
                                        onclick="viewVisitorDetails(<?php echo $visitor['visitor_id']; ?>)">
                                    <i class="fas fa-eye"></i> Details
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php else: ?>
                        <div style="grid-column: 1 / -1; text-align: center; padding: 3rem;">
                            <div class="empty-state">
                                <i class="fas fa-building fa-3x"></i>
                                <h3>No Visitors Inside</h3>
                                <p>There are currently no visitors inside the institution.</p>
                                <button class="btn btn-primary" onclick="showPage('visitors')">
                                    <i class="fas fa-user-plus"></i> Register Visitor
                                </button>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Add Soldier Out Page -->
            <div class="page-content" id="add-soldier-out">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">Log Soldier Out</h1>
                        <p class="page-description">Record when a soldier leaves the institution.</p>
                    </div>
                    <div>
                        <div class="current-time" style="font-size: 1.2rem; font-weight: 600; color: var(--primary);"></div>
                        <div class="current-date" style="font-size: 0.9rem; color: #666;"></div>
                    </div>
                </div>
                
                <!-- Soldier Out Form -->
                <div class="form-container">
                    <form method="POST" action="" id="soldierOutForm">
                        <input type="hidden" name="add_soldier_out" value="1">
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="soldier_id">Soldier *</label>
                                <select id="soldier_id" name="soldier_id" required onchange="updateSoldierDetails()">
    <option value="">Select soldier...</option>
    <?php if (!empty($soldiers)): ?>
        <?php foreach ($soldiers as $soldier): ?>
            <option value="<?php echo $soldier['soldier_id']; ?>" 
                    data-fullname="<?php echo htmlspecialchars($soldier['full_name']); ?>"
                    data-rank="<?php echo htmlspecialchars($soldier['rank']); ?>"
                    data-unit="<?php echo htmlspecialchars($soldier['unit']); ?>">
                <?php echo htmlspecialchars($soldier['full_name'] . ' (' . $soldier['service_number'] . ') - ' . $soldier['rank']); ?>
            </option>
        <?php endforeach; ?>
    <?php else: ?>
        <option value="">No soldiers found in database</option>
    <?php endif; ?>
</select>
                            </div>
                            
                            <div class="form-group">
                                <label for="full_name">Full Name *</label>
                                <input type="text" id="full_name" name="full_name" required 
                                       placeholder="Will auto-fill from selection" readonly>
                            </div>
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="rank">Rank</label>
                                <input type="text" id="rank" name="rank" 
                                       placeholder="Soldier's rank" readonly>
                            </div>
                            
                            <div class="form-group">
                                <label for="unit">Unit</label>
                                <input type="text" id="unit" name="unit" 
                                       placeholder="Unit/Department" readonly>
                            </div>
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="purpose">Purpose *</label>
                                <select id="purpose" name="purpose" required>
                                    <option value="">Select purpose</option>
                                    <option value="Official Duty">Official Duty</option>
                                    <option value="Personal">Personal</option>
                                    <option value="Training">Training</option>
                                    <option value="Medical">Medical</option>
                                    <option value="Leave">Leave</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>
                            
                            <div class="form-group">
                                <label for="expected_return_time">Expected Return Time *</label>
                                <input type="time" id="expected_return_time" name="expected_return_time" required 
                                       min="<?php echo date('H:i'); ?>" value="<?php echo date('H:i', strtotime('+4 hours')); ?>">
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="destination">Destination *</label>
                            <input type="text" id="destination" name="destination" required 
                                   placeholder="Where is the soldier going?">
                        </div>
                        
                        <div class="form-group">
                            <label for="materials_taken">Materials Taken</label>
                            <textarea id="materials_taken" name="materials_taken" rows="2" 
                                      placeholder="List any materials taken out (e.g., weapons, equipment, documents)"></textarea>
                            <small>Separate items with commas</small>
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="vehicle_used">Vehicle Used</label>
                                <input type="text" id="vehicle_used" name="vehicle_used" 
                                       placeholder="Vehicle details if applicable">
                            </div>
                            
                            <div class="form-group">
                                <label for="approval_officer">Approval Officer</label>
                                <input type="text" id="approval_officer" name="approval_officer" 
                                       placeholder="Name of approving officer">
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="notes">Additional Notes</label>
                            <textarea id="notes" name="notes" rows="2" 
                                      placeholder="Any special instructions or notes"></textarea>
                        </div>
                        
                        <div class="quick-actions-row">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-sign-out-alt"></i> Log Soldier Out
                            </button>
                            <button type="reset" class="btn btn-secondary">
                                <i class="fas fa-redo"></i> Clear Form
                            </button>
                            <a href="#" class="btn btn-info nav-link" data-page="soldiers-out">
                                <i class="fas fa-list"></i> View Soldiers Out
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Soldiers Out Page -->
            <div class="page-content" id="soldiers-out">
                <div class="page-header">
                    <div>
                        <h1 class="page-title">Soldiers Currently Out</h1>
                        <p class="page-description">View and manage soldiers who are outside the institution.</p>
                    </div>
                    <div class="header-actions">
                        <button class="btn btn-primary" onclick="showPage('add-soldier-out')">
                            <i class="fas fa-user-plus"></i> Add Soldier Out
                        </button>
                        <button class="btn btn-info" onclick="location.reload()">
                            <i class="fas fa-sync-alt"></i> Refresh
                        </button>
                    </div>
                </div>
                
                <!-- Quick Stats -->
                <div class="people-cards">
                    <div class="people-card soldiers">
                        <div class="icon">
                            <i class="fas fa-user-shield"></i>
                        </div>
                        <div class="count"><?php echo $people_stats['today_soldiers_out'] ?? 0; ?></div>
                        <div class="label">Total Out Today</div>
                    </div>
                    
                    <div class="people-card outside">
                        <div class="icon">
                            <i class="fas fa-sign-out-alt"></i>
                        </div>
                        <div class="count"><?php echo $people_stats['soldiers_outside'] ?? 0; ?></div>
                        <div class="label">Currently Outside</div>
                    </div>
                    
                    <div class="people-card returned">
                        <div class="icon">
                            <i class="fas fa-sign-in-alt"></i>
                        </div>
                        <div class="count"><?php echo $people_stats['soldiers_returned_today'] ?? 0; ?></div>
                        <div class="label">Returned Today</div>
                    </div>
                </div>
                
                <!-- Search and Filter -->
                <div class="search-filter-bar">
                    <div class="form-group">
                        <input type="text" id="soldierSearch" class="search-box" 
                               placeholder="Search soldiers by name, rank, or destination...">
                    </div>
                    <div class="form-group">
                        <select id="soldierStatusFilter" class="form-control" onchange="filterSoldiers(this.value)">
                            <option value="all">All Status</option>
                            <option value="outside">Outside Only</option>
                            <option value="returned">Returned</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <input type="date" id="soldierDateFilter" class="form-control" 
                               value="<?php echo date('Y-m-d'); ?>" 
                               onchange="filterSoldiersByDate()">
                    </div>
                </div>
                
                <!-- Soldiers Table -->
                <div class="table-container">
                    <div class="table-wrapper">
                        <table id="soldiersTable">
                            <thead>
                                <tr>
                                    <th>Soldier Details</th>
                                    <th>Unit</th>
                                    <th>Destination & Purpose</th>
                                    <th>Exit Time</th>
                                    <th>Expected Return</th>
                                    <th>Materials Taken</th>
                                    <th>Vehicle</th>
                                    <th>Status</th>
                                    <th>Actual Return</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody id="soldiersTableBody">
                                <?php if (!empty($soldiers_out)): ?>
                                    <?php foreach ($soldiers_out as $soldier): ?>
                                        <?php
                                        $isOverdue = false;
                                        if ($soldier['status'] === 'outside' && $soldier['expected_return_time'] && $soldier['exit_time']) {
                                            $expectedDateTime = new DateTime($soldier['expected_return_time']);
                                            $currentTime = new DateTime();
                                            $isOverdue = $currentTime > $expectedDateTime;
                                        }
                                        ?>
                                        <tr data-soldier-id="<?php echo $soldier['soldier_out_id']; ?>" 
                                            data-status="<?php echo $soldier['status']; ?>"
                                            data-soldier-date="<?php echo date('Y-m-d', strtotime($soldier['exit_time'])); ?>">
                                            <td>
                                                <strong><?php echo htmlspecialchars($soldier['full_name']); ?></strong><br>
                                                <small><?php echo htmlspecialchars($soldier['rank'] ?? ''); ?></small>
                                            </td>
                                            <td><?php echo htmlspecialchars($soldier['unit'] ?? 'N/A'); ?></td>
                                            <td>
                                                <?php echo htmlspecialchars($soldier['destination']); ?><br>
                                                <small><?php echo htmlspecialchars($soldier['purpose']); ?></small>
                                            </td>
                                            <td>
                                                <?php echo date('h:i A', strtotime($soldier['exit_time'])); ?><br>
                                                <small>By: <?php echo htmlspecialchars($soldier['gatekeeper_name'] ?? 'System'); ?></small>
                                            </td>
                                            <td>
                                                <span class="time-display"><?php echo $soldier['expected_return_time']; ?></span>
                                                <?php if ($isOverdue): ?>
                                                    <span class="badge badge-danger ml-1">Overdue</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($soldier['materials_taken']): ?>
                                                    <small><?php echo strlen($soldier['materials_taken']) > 50 ? substr(htmlspecialchars($soldier['materials_taken']), 0, 50) . '...' : htmlspecialchars($soldier['materials_taken']); ?></small>
                                                <?php else: ?>
                                                    <span class="text-muted">None</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($soldier['vehicle_used'] ?? 'N/A'); ?></td>
                                            <td>
                                                <span class="status-indicator <?php echo $soldier['status']; ?>">
                                                    <?php echo $soldier['status'] === 'outside' ? 'Outside' : 'Returned'; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php echo $soldier['actual_return_time'] ? date('h:i A', strtotime($soldier['actual_return_time'])) : 'Not yet'; ?>
                                            </td>
                                            <td>
                                                <div class="btn-group btn-group-sm">
                                                    <button class="btn btn-info btn-sm" onclick="viewSoldierDetails(<?php echo $soldier['soldier_out_id']; ?>)">
                                                        <i class="fas fa-eye"></i>
                                                    </button>
                                                    <?php if ($soldier['status'] === 'outside'): ?>
                                                        <button class="btn btn-success btn-sm quick-check-in" 
                                                                data-soldier-id="<?php echo $soldier['soldier_out_id']; ?>"
                                                                onclick="showCheckInModal(<?php echo $soldier['soldier_out_id']; ?>, '<?php echo htmlspecialchars($soldier['full_name']); ?>', '<?php echo $soldier['expected_return_time']; ?>')">
                                                            <i class="fas fa-sign-in-alt"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="10" style="text-align: center; padding: 2rem;">
                                            <div class="empty-state">
                                                <i class="fas fa-user-shield"></i>
                                                <h4>No Soldiers Out</h4>
                                                <p>No soldiers are currently logged out.</p>
                                                <button class="btn btn-primary" onclick="showPage('add-soldier-out')">
                                                    <i class="fas fa-sign-out-alt"></i> Log Soldier Out
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ================= MODALS ================= -->

            <!-- Send Outside Modal -->
            <div class="modal" id="sendOutsideModal">
                <div class="modal-content">
                    <button class="modal-close" onclick="closeModal('sendOutsideModal')">&times;</button>
                    <h2>Send Material Outside Institution</h2>
                    <form method="POST" action="">
                        <input type="hidden" name="send_outside" value="1">
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="material_id">Select Material *</label>
                                <select id="material_id" name="material_id" required>
                                    <option value="">Select material...</option>
                                    <?php foreach ($available_materials as $material): ?>
                                        <option value="<?php echo $material['material_id']; ?>">
                                            <?php echo htmlspecialchars($material['material_code'] . ' - ' . $material['name']); ?>
                                            <?php if ($material['fname']): ?>
                                                (<?php echo htmlspecialchars($material['fname'] . ' ' . $material['lname']); ?>)
                                            <?php endif; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="form-group">
                                <label for="sent_to_person">Sent To Person/Company *</label>
                                <input type="text" id="sent_to_person" name="sent_to_person" required placeholder="Name of person or company">
                            </div>
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="sent_to_contact">Contact Number *</label>
                                <input type="text" id="sent_to_contact" name="sent_to_contact" required placeholder="Contact number">
                            </div>
                            
                            <div class="form-group">
                                <label for="reason">Reason *</label>
                                <select id="reason" name="reason" required>
                                    <option value="">Select reason...</option>
                                    <option value="repair">Repair</option>
                                    <option value="modification">Modification</option>
                                    <option value="external_use">External Use</option>
                                    <option value="calibration">Calibration</option>
                                    <option value="other">Other</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="external_notes">Additional Notes</label>
                            <textarea id="external_notes" name="external_notes" rows="3" placeholder="Details about why the material is being sent out..."></textarea>
                        </div>
                        
                        <button type="submit" class="btn btn-warning">
                            <i class="fas fa-paper-plane"></i> Send Outside
                        </button>
                        <button type="button" class="btn btn-secondary" onclick="closeModal('sendOutsideModal')">
                            Cancel
                        </button>
                    </form>
                </div>
            </div>

            <!-- Mark as Taken Modal -->
            <div class="modal" id="markTakenModal">
                <div class="modal-content">
                    <button class="modal-close" onclick="closeModal('markTakenModal')">&times;</button>
                    <h2>Confirm Material Taken</h2>
                    <p>Are you sure you want to mark this material as taken from the institution?</p>
                    <form method="POST" action="">
                        <input type="hidden" name="mark_taken" value="1">
                        <input type="hidden" id="taken_material_id" name="material_id">
                        
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-check"></i> Confirm Taken
                        </button>
                        <button type="button" class="btn btn-secondary" onclick="closeModal('markTakenModal')">
                            Cancel
                        </button>
                    </form>
                </div>
            </div>

            <!-- Edit Material Modal -->
            <div class="modal" id="editMaterialModal">
                <div class="modal-content">
                    <button class="modal-close" onclick="closeModal('editMaterialModal')">&times;</button>
                    <h2>Edit Material</h2>
                    <form method="POST" action="">
                        <input type="hidden" name="update_material" value="1">
                        <input type="hidden" name="material_id" id="editMaterialId">
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="editName">Material Name *</label>
                                <input type="text" id="editName" name="name" required>
                            </div>
                            
                            <div class="form-group">
                                <label for="editCategory">Category *</label>
                                <select id="editCategory" name="category" required>
                                    <option value="">Select category</option>
                                    <?php foreach ($material_categories as $category): ?>
                                        <option value="<?php echo htmlspecialchars($category); ?>"><?php echo htmlspecialchars($category); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="editDescription">Description</label>
                            <textarea id="editDescription" name="description" rows="3"></textarea>
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="editSize">Size/Dimensions</label>
                                <input type="text" id="editSize" name="size">
                            </div>
                            
                            <div class="form-group">
                                <label for="editQuantity">Quantity *</label>
                                <input type="number" id="editQuantity" name="quantity" min="1" required>
                            </div>
                        </div>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="editBarcode">Barcode/Serial Number (Optional)</label>
                                <input type="text" id="editBarcode" name="barcode">
                            </div>
                            
                            <div class="form-group">
                                <label for="editTelephone">Receiver Telephone *</label>
                                <input type="text" id="editTelephone" name="telephone" required>
                            </div>
                        </div>
                        
                        <h3>Supplier Information</h3>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="editSupplierName">Supplier Name *</label>
                                <input type="text" id="editSupplierName" name="supplier_name" required>
                            </div>
                            
                            <div class="form-group">
                                <label for="editSupplierContact">Supplier Contact *</label>
                                <input type="text" id="editSupplierContact" name="supplier_contact" required>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="editSupplierEmail">Supplier Email</label>
                            <input type="email" id="editSupplierEmail" name="supplier_email">
                        </div>
                        
                        <div class="form-group">
                            <label for="editNotes">Additional Notes</label>
                            <textarea id="editNotes" name="notes" rows="3"></textarea>
                        </div>
                        
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-save"></i> Update Material
                        </button>
                        <button type="button" class="btn btn-secondary" onclick="closeModal('editMaterialModal')">
                            Cancel
                        </button>
                    </form>
                </div>
            </div>

            <!-- Scan Result Modal -->
            <div class="modal" id="scanResultModal">
                <div class="modal-content">
                    <button class="modal-close" onclick="closeModal('scanResultModal')">&times;</button>
                    <div class="pass-header">
                        <h2 id="modalTitle">Gate Pass Details</h2>
                        <span id="scanTypeBadge" class="badge badge-warning">VEHICLE EXIT</span>
                    </div>
                    
                    <div id="passDetails" style="display: none;">
                        <div class="info-box">
                            <strong>Pass Number:</strong> <span id="passNumber">-</span>
                        </div>
                        <div class="info-box">
                            <strong>Vehicle:</strong> <span id="vehiclePlate">-</span> | <span id="vehicleModel">-</span>
                        </div>
                        <div class="info-box">
                            <strong>Driver:</strong> <span id="driverName">-</span> (<span id="driverRank">-</span>)
                        </div>
                        <div class="info-box">
                            <strong>Officer:</strong> <span id="officerName">-</span> <span id="officerRank">-</span>
                        </div>
                        <div class="info-box">
                            <strong>Destination:</strong> <span id="destination">-</span>
                        </div>
                        <div class="info-box">
                            <strong>Mission Description:</strong> <span id="missionDescription">-</span>
                        </div>
                        <div class="info-box">
                            <strong>Time Out:</strong> <span id="timeOut">-</span>
                        </div>
                        <div class="info-box">
                            <strong>Expected Return:</strong> <span id="expectedReturn">-</span>
                        </div>
                        
                        <div id="scanWarning" class="alert alert-warning" style="display: none; margin-top: 1rem;">
                            <i class="fas fa-exclamation-triangle"></i>
                            <span id="warningText">Scan restriction warning</span>
                        </div>
                        
                        <div class="scan-confirm-actions">
                            <button id="confirmScanBtn" class="btn btn-success" onclick="confirmScan()">
                                <i class="fas fa-check-circle"></i> Confirm Scan
                            </button>
                            <button class="btn btn-secondary" onclick="closeModal('scanResultModal')">
                                <i class="fas fa-times"></i> Cancel
                            </button>
                        </div>
                    </div>
                    
                    <div id="scanError" style="display: none; text-align: center; padding: 2rem;">
                        <i class="fas fa-exclamation-triangle fa-3x" style="color: #e74c3c; margin-bottom: 1rem;"></i>
                        <h3>Scan Error</h3>
                        <p id="errorText">Error message will appear here</p>
                        <button class="btn btn-primary" onclick="closeModal('scanResultModal')" style="margin-top: 1rem;">
                            <i class="fas fa-redo"></i> Try Again
                        </button>
                    </div>
                </div>
            </div>

            <!-- Check Out Visitor Modal -->
            <div class="modal" id="checkOutModal">
                <div class="modal-content">
                    <button class="modal-close" onclick="closeModal('checkOutModal')">&times;</button>
                    <h2>Check Out Visitor</h2>
                    <form method="POST" action="" id="checkOutVisitorForm">
                        <input type="hidden" name="check_out_visitor" value="1">
                        <input type="hidden" id="checkOutVisitorId" name="visitor_id">
                        
                        <div class="form-group">
                            <label>Visitor Name</label>
                            <div class="info-box" id="checkOutVisitorName"></div>
                        </div>
                        
                        <div class="form-group">
                            <label>Expected Exit Time</label>
                            <div class="info-box" id="checkOutExpectedTime"></div>
                        </div>
                        
                        <div class="form-group">
                            <label for="checkOutNotes">Check Out Notes (Optional)</label>
                            <textarea id="checkOutNotes" name="notes" rows="3" 
                                      placeholder="Any notes about the check out..."></textarea>
                        </div>
                        
                        <div class="check-form check-out-form">
                            <h4><i class="fas fa-sign-out-alt"></i> Confirm Check Out</h4>
                            <p>Current time: <span class="current-time"></span></p>
                            
                            <div class="form-group">
                                <label>
                                    <input type="checkbox" required>
                                    I confirm this visitor is leaving the institution
                                </label>
                            </div>
                        </div>
                        
                        <button type="submit" class="btn btn-warning">
                            <i class="fas fa-sign-out-alt"></i> Check Out Visitor
                        </button>
                        <button type="button" class="btn btn-secondary" onclick="closeModal('checkOutModal')">
                            Cancel
                        </button>
                    </form>
                </div>
            </div>

            <!-- Check In Soldier Modal -->
            <div class="modal" id="checkInModal">
                <div class="modal-content">
                    <button class="modal-close" onclick="closeModal('checkInModal')">&times;</button>
                    <h2>Check In Soldier</h2>
                    <form method="POST" action="" id="checkInSoldierForm">
                        <input type="hidden" name="check_in_soldier" value="1">
                        <input type="hidden" id="checkInSoldierId" name="soldier_out_id">
                        
                        <div class="form-group">
                            <label>Soldier Name</label>
                            <div class="info-box" id="checkInSoldierName"></div>
                        </div>
                        
                        <div class="form-group">
                            <label>Expected Return Time</label>
                            <div class="info-box" id="checkInExpectedTime"></div>
                        </div>
                        
                        <div class="form-group">
                            <label for="checkInNotes">Check In Notes (Optional)</label>
                            <textarea id="checkInNotes" name="notes" rows="3" 
                                      placeholder="Any notes about the return..."></textarea>
                        </div>
                        
                        <div class="check-form">
                            <h4><i class="fas fa-sign-in-alt"></i> Confirm Check In</h4>
                            <p>Current time: <span class="current-time"></span></p>
                            
                            <div class="form-group">
                                <label>
                                    <input type="checkbox" required>
                                    I confirm this soldier has returned to the institution
                                </label>
                            </div>
                        </div>
                        
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-sign-in-alt"></i> Check In Soldier
                        </button>
                        <button type="button" class="btn btn-secondary" onclick="closeModal('checkInModal')">
                            Cancel
                        </button>
                    </form>
                </div>
            </div>

            <!-- Visitor Details Modal -->
            <div class="modal details-modal" id="visitorDetailsModal">
                <div class="modal-content">
                    <button class="modal-close" onclick="closeModal('visitorDetailsModal')">&times;</button>
                    <h2>Visitor Details</h2>
                    <div id="visitorDetailsContent">
                        <!-- Visitor details will be loaded here -->
                    </div>
                </div>
            </div>

            <!-- Soldier Details Modal -->
            <div class="modal details-modal" id="soldierDetailsModal">
                <div class="modal-content">
                    <button class="modal-close" onclick="closeModal('soldierDetailsModal')">&times;</button>
                    <h2>Soldier Details</h2>
                    <div id="soldierDetailsContent">
                        <!-- Soldier details will be loaded here -->
                    </div>
                </div>
            </div>

            <!-- Success Message Modal -->
            <div id="successModal" class="success-message" style="display: none;">
                <div class="success-icon">
                    <i class="fas fa-check-circle"></i>
                </div>
                <h3>Success!</h3>
                <p id="successMessageText">Operation completed successfully.</p>
                <button class="btn btn-success" onclick="closeSuccessModal()">
                    <i class="fas fa-check"></i> OK
                </button>
            </div>

        </div>
    </div>

<script>
    let html5QrCode = null;
    let isScanning = false;
    let currentScanType = 'out';
    let currentScanData = null;
    let hasCameraPermission = false;

    document.addEventListener('DOMContentLoaded', function() {
        console.log('DOM Content Loaded - Initializing Gatekeeper Dashboard');
        
        // Initialize navigation
        initializeNavigation();
        
        // Initialize theme toggle
        initializeTheme();
        
        // Initialize dropdown menus
        initializeDropdowns();
        
        // Initialize scan type
        setScanType('out');
        
        // Check camera permissions when on scan page
        if (document.getElementById('gate-scan')) {
            checkCameraPermissions();
        }

        // Setup mobile manual entry
        setupMobileManualEntry();
        
        // Initialize charts
        initializeCharts();
        
        // Update clocks
        updateClocks();
        setInterval(updateClocks, 60000);
        
        // Auto-close alerts after 5 seconds
        setTimeout(() => {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                if (!alert.classList.contains('scan-alert')) {
                    alert.style.transition = 'opacity 0.5s ease';
                    alert.style.opacity = '0';
                    setTimeout(() => alert.remove(), 500);
                }
            });
        }, 5000);
    });

    function initializeNavigation() {
        const navLinks = document.querySelectorAll('.nav-link');
        const pageContents = document.querySelectorAll('.page-content');
        
        navLinks.forEach(link => {
            link.addEventListener('click', function(e) {
                e.preventDefault();
                console.log('Navigation clicked:', this.getAttribute('data-page'));
                
                const pageId = this.getAttribute('data-page');
                
                // Remove active class from all nav links
                navLinks.forEach(nav => nav.classList.remove('active'));
                // Add active class to clicked nav link
                this.classList.add('active');
                
                // Hide all page contents
                pageContents.forEach(page => page.classList.remove('active'));
                // Show selected page content
                const targetPage = document.getElementById(pageId);
                if (targetPage) {
                    targetPage.classList.add('active');
                    console.log('Switched to page:', pageId);
                    
                    // If switching to gate-scan page, check camera
                    if (pageId === 'gate-scan') {
                        setTimeout(() => checkCameraPermissions(), 500);
                    }
                    
                    // If leaving gate-scan page, stop scanner
                    if (pageId !== 'gate-scan') {
                        stopScanner();
                    }
                } else {
                    console.error('Page not found:', pageId);
                }
            });
        });
        
        // Make sure dashboard is active by default
        if (!document.querySelector('.page-content.active')) {
            document.getElementById('dashboard').classList.add('active');
        }
    }

    function initializeTheme() {
        const themeToggle = document.getElementById('themeToggle');
        const themeIcon = themeToggle.querySelector('i');
        
        const savedTheme = localStorage.getItem('theme') || 'light';
        if (savedTheme === 'dark') {
            document.body.classList.add('dark-mode');
            themeIcon.classList.remove('fa-moon');
            themeIcon.classList.add('fa-sun');
        }
        
        themeToggle.addEventListener('click', function() {
            if (document.body.classList.contains('dark-mode')) {
                document.body.classList.remove('dark-mode');
                localStorage.setItem('theme', 'light');
                themeIcon.classList.remove('fa-sun');
                themeIcon.classList.add('fa-moon');
            } else {
                document.body.classList.add('dark-mode');
                localStorage.setItem('theme', 'dark');
                themeIcon.classList.remove('fa-moon');
                themeIcon.classList.add('fa-sun');
            }
        });
    }

    function initializeDropdowns() {
        const dropdownToggles = document.querySelectorAll('.dropdown-toggle');
        
        dropdownToggles.forEach(toggle => {
            const dropdownMenu = toggle.querySelector('.dropdown-menu');
            const mainLink = toggle.querySelector('.dropdown-main');
            
            if (mainLink && dropdownMenu) {
                mainLink.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    
                    // Close other dropdowns
                    dropdownToggles.forEach(otherToggle => {
                        if (otherToggle !== toggle) {
                            otherToggle.classList.remove('active');
                            const otherMenu = otherToggle.querySelector('.dropdown-menu');
                            if (otherMenu) otherMenu.classList.remove('show');
                        }
                    });
                    
                    // Toggle current dropdown
                    toggle.classList.toggle('active');
                    dropdownMenu.classList.toggle('show');
                });
            }
        });
        
        // Close dropdowns when clicking outside
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.dropdown-toggle')) {
                dropdownToggles.forEach(toggle => {
                    toggle.classList.remove('active');
                    const menu = toggle.querySelector('.dropdown-menu');
                    if (menu) menu.classList.remove('show');
                });
            }
        });
    }

    function initializeCharts() {
        // Materials Distribution Chart
        const statusCtx = document.getElementById('statusChart');
        if (statusCtx) {
            try {
                const statusChart = new Chart(statusCtx, {
                    type: 'bar',
                    data: {
                        labels: ['Total Materials', 'My Materials', 'Today\'s Materials', 'Outside Pending', 'Taken Outside'],
                        datasets: [{
                            label: 'Materials Count',
                            data: [
                                <?php echo $gatekeeper_stats['total_materials'] ?? 0; ?>,
                                <?php echo $gatekeeper_stats['my_materials'] ?? 0; ?>,
                                <?php echo $gatekeeper_stats['today_materials'] ?? 0; ?>,
                                <?php echo $gatekeeper_stats['outside_pending'] ?? 0; ?>,
                                <?php echo $gatekeeper_stats['outside_taken'] ?? 0; ?>
                            ],
                            backgroundColor: [
                                'rgba(231, 76, 60, 0.8)',
                                'rgba(52, 152, 219, 0.8)',
                                'rgba(46, 204, 113, 0.8)',
                                'rgba(243, 156, 18, 0.8)',
                                'rgba(155, 89, 182, 0.8)'
                            ],
                            borderColor: [
                                'rgba(231, 76, 60, 1)',
                                'rgba(52, 152, 219, 1)',
                                'rgba(46, 204, 113, 1)',
                                'rgba(243, 156, 18, 1)',
                                'rgba(155, 89, 182, 1)'
                            ],
                            borderWidth: 1
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        scales: {
                            y: {
                                beginAtZero: true,
                                ticks: {
                                    stepSize: 1
                                }
                            }
                        }
                    }
                });
            } catch (error) {
                console.error('Error creating status chart:', error);
            }
        }
        
        // Vehicle Status Chart
        const vehicleCtx = document.getElementById('vehicleChart');
        if (vehicleCtx) {
            try {
                const vehicleChart = new Chart(vehicleCtx, {
                    type: 'doughnut',
                    data: {
                        labels: ['Available', 'Outside', 'In Use'],
                        datasets: [{
                            data: [
                                <?php echo $vehicle_stats['available_vehicles'] ?? 0; ?>,
                                <?php echo $vehicle_stats['outside_vehicles'] ?? 0; ?>,
                                <?php echo ($vehicle_stats['total_vehicles'] ?? 0) - ($vehicle_stats['available_vehicles'] ?? 0) - ($vehicle_stats['outside_vehicles'] ?? 0); ?>
                            ],
                            backgroundColor: [
                                'rgba(46, 204, 113, 0.8)',
                                'rgba(243, 156, 18, 0.8)',
                                'rgba(52, 152, 219, 0.8)'
                            ],
                            borderColor: [
                                'rgba(46, 204, 113, 1)',
                                'rgba(243, 156, 18, 1)',
                                'rgba(52, 152, 219, 1)'
                            ],
                            borderWidth: 1
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: {
                                position: 'bottom'
                            }
                        }
                    }
                });
            } catch (error) {
                console.error('Error creating vehicle chart:', error);
            }
        }
    }

    // Navigation function
    function showPage(pageId) {
        console.log('showPage called for:', pageId);
        
        const navLinks = document.querySelectorAll('.nav-link');
        const pageContents = document.querySelectorAll('.page-content');
        
        // Remove active class from all
        navLinks.forEach(nav => nav.classList.remove('active'));
        pageContents.forEach(page => page.classList.remove('active'));
        
        // Add active to clicked
        const targetLink = document.querySelector(`[data-page="${pageId}"]`);
        if (targetLink) {
            targetLink.classList.add('active');
        }
        
        // Show selected page
        const targetPage = document.getElementById(pageId);
        if (targetPage) {
            targetPage.classList.add('active');
            console.log('Showing page:', pageId);
            
            // If switching to gate-scan page, check camera
            if (pageId === 'gate-scan') {
                setTimeout(() => checkCameraPermissions(), 500);
            }
            
            // If leaving gate-scan page, stop scanner
            if (pageId !== 'gate-scan') {
                stopScanner();
            }
        } else {
            console.error('Page not found:', pageId);
        }
    }
    
    function toggleSidebar() {
        const sidebar = document.querySelector('.sidebar');
        sidebar.classList.toggle('expanded');
    }

    // Camera and QR Scanner Functions
    async function checkCameraPermissions() {
        try {
            // Test camera access
            const stream = await navigator.mediaDevices.getUserMedia({ video: true });
            hasCameraPermission = true;
            stream.getTracks().forEach(track => track.stop());
            
            // Initialize camera selector if permission is granted
            initializeCameraSelector();
            
        } catch (error) {
            console.log('Camera permission not granted:', error);
            hasCameraPermission = false;
            showMobilePermissionInstructions();
        }
    }

    async function initializeCameraSelector() {
        try {
            const cameraSelect = document.getElementById('cameraSelect');
            if (!cameraSelect) return;
            
            const cameras = await Html5Qrcode.getCameras();
            
            if (cameras && cameras.length > 0) {
                cameraSelect.innerHTML = '';
                
                // Add environment camera (back camera) first for mobile
                const backCamera = cameras.find(cam => 
                    cam.label.toLowerCase().includes('back') || 
                    cam.label.toLowerCase().includes('rear') ||
                    cam.label.toLowerCase().includes('environment')
                );
                
                if (backCamera) {
                    cameraSelect.innerHTML += `<option value="${backCamera.id}">📷 Back Camera</option>`;
                }
                
                // Add user camera (front camera)
                const frontCamera = cameras.find(cam => 
                    cam.label.toLowerCase().includes('front') || 
                    cam.label.toLowerCase().includes('user') ||
                    cam.label.toLowerCase().includes('selfie')
                );
                
                if (frontCamera) {
                    cameraSelect.innerHTML += `<option value="${frontCamera.id}">🤳 Front Camera</option>`;
                }
                
                // Add other cameras
                cameras.forEach(camera => {
                    if (camera !== backCamera && camera !== frontCamera) {
                        cameraSelect.innerHTML += `<option value="${camera.id}">📹 ${camera.label}</option>`;
                    }
                });
                
                // Auto-select back camera for mobile devices
                if (backCamera && isMobileDevice()) {
                    cameraSelect.value = backCamera.id;
                } else if (cameras.length > 0) {
                    cameraSelect.value = cameras[0].id;
                }
            } else {
                cameraSelect.innerHTML = '<option value="">No cameras found</option>';
            }
        } catch (error) {
            console.error('Error initializing camera selector:', error);
        }
    }

    function showMobilePermissionInstructions() {
        const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent);
        const isAndroid = /Android/.test(navigator.userAgent);
        
        let instructions = '';
        
        if (isIOS) {
            instructions = `
                <div class="alert alert-warning">
                    <h4><i class="fas fa-mobile-alt"></i> iOS Camera Setup</h4>
                    <ol>
                        <li>Open <strong>Settings</strong> app</li>
                        <li>Scroll down and tap <strong>Safari</strong> (or your browser)</li>
                        <li>Tap <strong>Camera</strong></li>
                        <li>Select <strong>Allow</strong> or <strong>Ask</strong></li>
                        <li>Return to this page and try again</li>
                    </ol>
                    <p><strong>Alternative:</strong> Use the manual entry option below</p>
                </div>
            `;
        } else if (isAndroid) {
            instructions = `
                <div class="alert alert-warning">
                    <h4><i class="fas fa-mobile-alt"></i> Android Camera Setup</h4>
                    <ol>
                        <li>Tap the <strong>Settings</strong> icon in your browser</li>
                        <li>Go to <strong>Site Settings</strong> or <strong>Permissions</strong></li>
                        <li>Enable <strong>Camera</strong> access</li>
                        <li>Refresh this page and try again</li>
                    </ol>
                    <p><strong>Tip:</strong> Use Chrome browser for best results</p>
                </div>
            `;
        }
        
        const mobileInstructions = document.getElementById('mobileInstructions');
        if (mobileInstructions) {
            mobileInstructions.innerHTML = instructions;
            mobileInstructions.style.display = 'block';
        }
    }

    async function startScanner() {
        try {
            document.getElementById('cameraError').style.display = 'none';
            const mobileInstructions = document.getElementById('mobileInstructions');
            if (mobileInstructions) {
                mobileInstructions.style.display = 'none';
            }
            
            if (html5QrCode && isScanning) {
                await stopScanner();
            }

            html5QrCode = new Html5Qrcode("qr-reader");
            
            const config = {
                fps: 10,
                qrbox: { width: 250, height: 250 },
                aspectRatio: 1.0,
                focusMode: "continuous"
            };

            const cameraId = document.getElementById('cameraSelect').value;
            
            await html5QrCode.start(
                cameraId || { facingMode: "environment" },
                config,
                (decodedText, decodedResult) => {
                    console.log('QR Code scanned:', decodedText);
                    onScanSuccess(decodedText);
                },
                (errorMessage) => {
                    // Ignore common errors
                    if (errorMessage && !errorMessage.includes('NotFoundException')) {
                        console.log('Scan error:', errorMessage);
                    }
                }
            );

            isScanning = true;
            document.getElementById('startScannerBtn').style.display = 'none';
            document.getElementById('stopScannerBtn').style.display = 'inline-block';
            
            showMessage('Camera started successfully! Point camera at QR code.', 'success');
            
        } catch (error) {
            console.error('Camera start error:', error);
            showCameraError('Failed to start camera: ' + error.message);
        }
    }

    async function stopScanner() {
        if (html5QrCode && isScanning) {
            try {
                await html5QrCode.stop();
                html5QrCode.clear();
                html5QrCode = null;
                isScanning = false;
                
                document.getElementById('startScannerBtn').style.display = 'inline-block';
                document.getElementById('stopScannerBtn').style.display = 'none';
                
                showMessage('Camera stopped.', 'info');
            } catch (error) {
                console.error('Error stopping camera:', error);
            }
        }
    }

    function setScanType(type) {
        currentScanType = type;
        document.querySelectorAll('.scan-type-btn').forEach(btn => {
            btn.classList.remove('active');
        });
        
        const activeBtn = document.querySelector(`.scan-type-btn[data-type="${type}"]`);
        if (activeBtn) {
            activeBtn.classList.add('active');
        }
        
        const scanTypeSelect = document.getElementById('scanType');
        if (scanTypeSelect) {
            scanTypeSelect.value = type;
        }
        updateScanInstructions(type);
    }

    function updateScanInstructions(type) {
        const instructions = document.getElementById('scanInstructions');
        if (!instructions) return;

        if (type === 'out') {
            instructions.innerHTML = `
                <div class="alert alert-info">
                    <i class="fas fa-car-side"></i>
                    <strong>Scan Vehicle Exit:</strong> Scan QR code when vehicle leaves the institution. The gate pass can only be scanned OUT once.
                </div>
            `;
        } else {
            instructions.innerHTML = `
                <div class="alert alert-success">
                    <i class="fas fa-home"></i>
                    <strong>Scan Vehicle Return:</strong> Scan QR code when vehicle returns to institution. The gate pass can only be scanned IN once after being scanned OUT.
                </div>
            `;
        }
    }

    function onScanSuccess(decodedText) {
        console.log('QR scan successful:', decodedText);
        stopScanner();
        
        try {
            const qrParts = decodedText.split(':');
            
            if (qrParts.length >= 4 && qrParts[0] === 'GATEPASS') {
                const passNumber = qrParts[1];
                const passId = qrParts[2];
                const vehicleId = qrParts[3];
                
                showMessage('Valid gate pass QR code detected! Processing...', 'success');
                
                // Submit form directly
                processQRCodeScan(passId, passNumber, vehicleId);
            } else {
                showScanError('Invalid QR code format. Expected: GATEPASS:PASS_NUMBER:PASS_ID:VEHICLE_ID');
            }
        } catch (error) {
            console.error('Error processing QR code:', error);
            showScanError('Error reading QR code: ' + error.message);
        }
    }

    function processQRCodeScan(passId, passNumber, vehicleId) {
        try {
            // Create a hidden form and submit it directly
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = '';
            form.style.display = 'none';
            
            const scanTypeInput = document.createElement('input');
            scanTypeInput.type = 'hidden';
            scanTypeInput.name = 'scan_type';
            scanTypeInput.value = currentScanType;
            form.appendChild(scanTypeInput);
            
            const qrDataInput = document.createElement('input');
            qrDataInput.type = 'hidden';
            qrDataInput.name = 'qr_data';
            qrDataInput.value = `GATEPASS:${passNumber}:${passId}:${vehicleId}`;
            form.appendChild(qrDataInput);
            
            const actionInput = document.createElement('input');
            actionInput.type = 'hidden';
            actionInput.name = 'process_manual_qr';
            actionInput.value = '1';
            form.appendChild(actionInput);
            
            document.body.appendChild(form);
            
            showMessage('Processing gate pass...', 'info');
            
            setTimeout(() => {
                form.submit();
            }, 1000);
            
        } catch (error) {
            console.error('Error processing QR code:', error);
            showScanError('Error processing scan. Please try again.');
            setTimeout(() => startScanner(), 3000);
        }
    }

    function setupMobileManualEntry() {
        const gatePassInput = document.getElementById('gatePassNumber');
        if (gatePassInput && isMobileDevice()) {
            gatePassInput.setAttribute('inputmode', 'numeric');
            gatePassInput.setAttribute('pattern', '[0-9]*');
            gatePassInput.style.fontSize = '16px';
        }
    }

    function fillExample() {
        const gatePassInput = document.getElementById('gatePassNumber');
        if (gatePassInput) {
            gatePassInput.value = 'GP20251114102908845';
        }
        showMessage('Example filled. Now click "Process Gate Pass"', 'info');
    }

    function showCameraError(message) {
        const cameraError = document.getElementById('cameraError');
        if (cameraError) {
            cameraError.innerHTML = `
                <h4><i class="fas fa-video-slash"></i> Camera Access Required</h4>
                <p>${message}</p>
                <div class="scan-controls">
                    <button class="btn btn-primary" onclick="retryCamera()">
                        <i class="fas fa-redo"></i> Retry Camera
                    </button>
                    <button class="btn btn-info" onclick="showCameraSettings()">
                        <i class="fas fa-cog"></i> Camera Settings
                    </button>
                </div>
            `;
            cameraError.style.display = 'block';
        }
    }

    function retryCamera() {
        const cameraError = document.getElementById('cameraError');
        if (cameraError) {
            cameraError.style.display = 'none';
        }
        startScanner();
    }

    function showCameraSettings() {
        if (isIOS()) {
            alert('Go to Settings > Safari > Camera and enable access');
        } else if (isAndroid()) {
            alert('Tap the settings icon in your browser and enable camera permissions');
        } else {
            alert('Check your browser settings and allow camera access for this site');
        }
    }

    function isMobileDevice() {
        return /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent);
    }

    function isIOS() {
        return /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
    }

    function isAndroid() {
        return /Android/.test(navigator.userAgent);
    }

    function showMessage(message, type) {
        // Remove existing messages
        const existingAlerts = document.querySelectorAll('.scan-alert');
        existingAlerts.forEach(alert => alert.remove());

        // Create new alert
        const alert = document.createElement('div');
        alert.className = `alert alert-${type} scan-alert`;
        alert.innerHTML = `
            <i class="fas fa-${getIconForType(type)}"></i>
            ${message}
        `;

        // Insert after scan container
        const scanContainer = document.querySelector('.scan-container');
        if (scanContainer) {
            scanContainer.parentNode.insertBefore(alert, scanContainer.nextSibling);
        }

        // Auto remove after 5 seconds
        setTimeout(() => {
            if (alert.parentNode) {
                alert.remove();
            }
        }, 5000);
    }

    function getIconForType(type) {
        switch(type) {
            case 'success': return 'check-circle';
            case 'error': return 'exclamation-circle';
            case 'warning': return 'exclamation-triangle';
            case 'info': return 'info-circle';
            default: return 'info-circle';
        }
    }

    // Material management functions
    function showSendOutsideForm() {
        document.getElementById('sendOutsideModal').style.display = 'flex';
    }

    function sendOutside(materialId) {
        document.getElementById('material_id').value = materialId;
        showSendOutsideForm();
    }

    function markAsTaken(materialId) {
        document.getElementById('taken_material_id').value = materialId;
        document.getElementById('markTakenModal').style.display = 'flex';
    }

    function closeModal(modalId) {
        const modal = document.getElementById(modalId);
        if (modal) {
            modal.style.display = 'none';
        }
        
        // Restart scanner if we're on the scan page
        if (modalId === 'scanResultModal' && document.getElementById('gate-scan').classList.contains('active')) {
            setTimeout(() => startScanner(), 1000);
        }
    }

    // Close modals when clicking outside
    window.addEventListener('click', function(event) {
        if (event.target.classList.contains('modal')) {
            event.target.style.display = 'none';
        }
    });

    function editMaterial(materialId) {
        // This would fetch material data via AJAX and populate the edit modal
        alert('Edit functionality for material ID: ' + materialId + ' would be implemented here.');
        // For now, just show the edit modal
        document.getElementById('editMaterialModal').style.display = 'flex';
    }

    // Vehicle Reports Filtering
    function filterVehicleReports() {
        const filterValue = document.getElementById('statusFilter').value;
        const rows = document.querySelectorAll('#vehicleReportsTable tbody tr');
        
        rows.forEach(row => {
            if (filterValue === 'all') {
                row.style.display = '';
            } else {
                const rowStatus = row.getAttribute('data-status');
                if (rowStatus === filterValue) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            }
        });
        
        // Update statistics based on filter
        updateVehicleStatistics(filterValue);
    }

    function updateVehicleStatistics(filter) {
        const stats = {
            'all': 'All Vehicles',
            'returned': 'Completed Trips',
            'outside': 'Vehicles Outside',
            'approved': 'Approved Passes'
        };
        
        const descriptionElement = document.querySelector('#vehicle-reports .page-description');
        if (descriptionElement) {
            descriptionElement.textContent = `Viewing: ${stats[filter] || 'All Vehicles'}`;
        }
    }

    // Vehicle Scan Reports Functions
    function refreshReports() {
        const btn = event.target.closest('button');
        const icon = btn.querySelector('i');
        
        // Add loading animation
        icon.classList.add('fa-spin');
        btn.disabled = true;
        
        // Reload the page
        setTimeout(() => {
            location.reload();
        }, 1000);
    }

    function filterByDate() {
        const dateInput = document.getElementById('scanDate');
        const selectedDate = dateInput.value;
        const rows = document.querySelectorAll('#scanReportsBody tr');
        
        rows.forEach(row => {
            const scanDate = row.getAttribute('data-scan-date');
            
            if (!selectedDate || selectedDate === '' || scanDate === selectedDate) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });
    }

    function filterByScanType() {
        const filter = document.getElementById('scanTypeFilter').value;
        const rows = document.querySelectorAll('#scanReportsBody tr');
        
        rows.forEach(row => {
            const scanType = row.getAttribute('data-scan-type');
            const hasInScan = row.hasAttribute('data-has-in-scan');
            
            let shouldShow = true;
            
            switch(filter) {
                case 'out':
                    shouldShow = scanType === 'out';
                    break;
                case 'in':
                    shouldShow = scanType === 'in';
                    break;
                case 'completed':
                    // Show only if both out and in scans exist for the pass
                    shouldShow = scanType === 'in'; // Only show in scans for completed trips
                    break;
                case 'all':
                default:
                    shouldShow = true;
            }
            
            row.style.display = shouldShow ? '' : 'none';
        });
    }

    function searchByPlate() {
        const searchTerm = document.getElementById('searchPlate').value.toLowerCase();
        const rows = document.querySelectorAll('#scanReportsBody tr');
        
        rows.forEach(row => {
            const plate = row.getAttribute('data-plate');
            
            if (searchTerm === '' || (plate && plate.includes(searchTerm))) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });
    }

    // Initialize date filter with today's date
    document.addEventListener('DOMContentLoaded', function() {
        const dateInput = document.getElementById('scanDate');
        if (dateInput) {
            dateInput.value = new Date().toISOString().split('T')[0];
        }
    });

    function loadAllVehicles() {
        document.getElementById('statusFilter').value = 'all';
        filterVehicleReports();
        showMessage('Loading all vehicle records...', 'info');
    }

    // ================= PEOPLE MANAGEMENT FUNCTIONS =================

    function updateSoldierDetails() {
        const soldierSelect = document.getElementById('soldier_id');
        const selectedOption = soldierSelect.options[soldierSelect.selectedIndex];
        
        if (selectedOption.value) {
            document.getElementById('full_name').value = selectedOption.getAttribute('data-fullname') || '';
            document.getElementById('rank').value = selectedOption.getAttribute('data-rank') || '';
            document.getElementById('unit').value = selectedOption.getAttribute('data-unit') || '';
        } else {
            document.getElementById('full_name').value = '';
            document.getElementById('rank').value = '';
            document.getElementById('unit').value = '';
        }
    }

    function showCheckOutModal(visitorId, visitorName, expectedTime) {
        document.getElementById('checkOutVisitorId').value = visitorId;
        document.getElementById('checkOutVisitorName').textContent = visitorName;
        document.getElementById('checkOutExpectedTime').textContent = expectedTime;
        document.getElementById('checkOutModal').style.display = 'flex';
    }

    function showCheckInModal(soldierId, soldierName, expectedTime) {
        document.getElementById('checkInSoldierId').value = soldierId;
        document.getElementById('checkInSoldierName').textContent = soldierName;
        document.getElementById('checkInExpectedTime').textContent = expectedTime;
        document.getElementById('checkInModal').style.display = 'flex';
    }

    function filterVisitors(status) {
        const rows = document.querySelectorAll('#visitorsTableBody tr');
        rows.forEach(row => {
            const rowStatus = row.getAttribute('data-status');
            row.style.display = (status === 'all' || rowStatus === status) ? '' : 'none';
        });
    }

    function filterVisitorsByDate() {
        const dateInput = document.getElementById('visitorDateFilter');
        const selectedDate = dateInput.value;
        const rows = document.querySelectorAll('#visitorsTableBody tr');
        
        rows.forEach(row => {
            const visitorDate = row.getAttribute('data-visitor-date');
            
            if (!selectedDate || selectedDate === '' || visitorDate === selectedDate) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });
    }

    function filterSoldiers(status) {
        const rows = document.querySelectorAll('#soldiersTableBody tr');
        rows.forEach(row => {
            const rowStatus = row.getAttribute('data-status');
            row.style.display = (status === 'all' || rowStatus === status) ? '' : 'none';
        });
    }

    function filterSoldiersByDate() {
        const dateInput = document.getElementById('soldierDateFilter');
        const selectedDate = dateInput.value;
        const rows = document.querySelectorAll('#soldiersTableBody tr');
        
        rows.forEach(row => {
            const soldierDate = row.getAttribute('data-soldier-date');
            
            if (!selectedDate || selectedDate === '' || soldierDate === selectedDate) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });
    }

    function viewVisitorDetails(visitorId) {
        // In a real implementation, this would fetch visitor details via AJAX
        // For now, we'll show a simple alert
        alert('Visitor details for ID: ' + visitorId + '\n\nThis would show detailed information about the visitor including:\n- Full details\n- Entry/Exit times\n- Materials brought in\n- Check in/out history\n- Photos if available');
        
        // Example of what the AJAX call would look like:
        /*
        fetch('get_visitor_details.php?id=' + visitorId)
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Populate and show the visitor details modal
                    showVisitorDetailsModal(data.visitor);
                }
            });
        */
    }

    function viewSoldierDetails(soldierId) {
        // In a real implementation, this would fetch soldier details via AJAX
        alert('Soldier details for ID: ' + soldierId + '\n\nThis would show detailed information about the soldier including:\n- Full profile\n- Current mission details\n- Materials taken\n- Exit and return times\n- Approval documents');
    }
    function updateSoldierDetails() {
    const soldierSelect = document.getElementById('soldier_id');
    const selectedOption = soldierSelect.options[soldierSelect.selectedIndex];
    
    if (selectedOption.value) {
        document.getElementById('full_name').value = selectedOption.getAttribute('data-fullname') || '';
        document.getElementById('rank').value = selectedOption.getAttribute('data-rank') || '';
        document.getElementById('unit').value = selectedOption.getAttribute('data-unit') || '';
    } else {
        document.getElementById('full_name').value = '';
        document.getElementById('rank').value = '';
        document.getElementById('unit').value = '';
    }
}

    function updateClocks() {
        const now = new Date();
        const timeString = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        const dateString = now.toLocaleDateString([], { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
        
        document.querySelectorAll('.current-time').forEach(el => {
            el.textContent = timeString;
        });
        
        document.querySelectorAll('.current-date').forEach(el => {
            el.textContent = dateString;
        });
    }

    function closeSuccessModal() {
        document.getElementById('successModal').style.display = 'none';
    }

    // Initialize search functionality
    document.addEventListener('DOMContentLoaded', function() {
        const visitorSearch = document.getElementById('visitorSearch');
        if (visitorSearch) {
            visitorSearch.addEventListener('input', function() {
                const searchTerm = this.value.toLowerCase();
                const rows = document.querySelectorAll('#visitorsTableBody tr');
                
                rows.forEach(row => {
                    const text = row.textContent.toLowerCase();
                    row.style.display = text.includes(searchTerm) ? '' : 'none';
                });
            });
        }
        
        const soldierSearch = document.getElementById('soldierSearch');
        if (soldierSearch) {
            soldierSearch.addEventListener('input', function() {
                const searchTerm = this.value.toLowerCase();
                const rows = document.querySelectorAll('#soldiersTableBody tr');
                
                rows.forEach(row => {
                    const text = row.textContent.toLowerCase();
                    row.style.display = text.includes(searchTerm) ? '' : 'none';
                });
            });
        }
    });

    // Error handling
    window.onerror = function(msg, url, lineNo, columnNo, error) {
        console.error('JavaScript Error:', msg, 'at', url, ':', lineNo);
        return false;
    };
</script>
</body>
</html>