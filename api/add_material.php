<?php
// ✅ FIX CORS HEADERS - Place at VERY TOP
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

$response = array('success' => false, 'message' => '', 'data' => null);

// ✅ Allow only POST method
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // Get JSON input
    $raw_input = file_get_contents("php://input");
    $data = json_decode($raw_input);
    
    // Check if JSON is valid
    if (json_last_error() !== JSON_ERROR_NONE) {
        $response['message'] = "Invalid JSON format";
        echo json_encode($response);
        exit;
    }
    
    // Validate required fields
    if (empty($data->name)) {
        $response['message'] = "Material name is required";
        echo json_encode($response);
        exit;
    }
    
    if (empty($data->category)) {
        $response['message'] = "Category is required";
        echo json_encode($response);
        exit;
    }
    
    if (empty($data->telephone)) {
        $response['message'] = "Receiver telephone is required";
        echo json_encode($response);
        exit;
    }
    
    if (empty($data->supplier_name)) {
        $response['message'] = "Supplier name is required";
        echo json_encode($response);
        exit;
    }
    
    if (empty($data->supplier_contact)) {
        $response['message'] = "Supplier contact is required";
        echo json_encode($response);
        exit;
    }
    
    try {
        $database = new Database();
        $conn = $database->getConnection();
        
        // Generate material code
        $material_count = $conn->query("SELECT COUNT(*) as count FROM materials")->fetch()['count'];
        $material_code = 'MAT-' . str_pad($material_count + 1, 6, '0', STR_PAD_LEFT);
        
        // Set default values
        $quantity = isset($data->quantity) ? intval($data->quantity) : 1;
        $registered_by = isset($data->registered_by) ? $data->registered_by : 'Gatekeeper';
        $status = 'available';
        
        // Insert material
        $query = "INSERT INTO materials (
            material_code, name, description, size, quantity, barcode,
            supplier_name, supplier_contact, supplier_email, telephone,
            category, notes, registered_by, status, registered_date
        ) VALUES (
            :code, :name, :description, :size, :quantity, :barcode,
            :supplier_name, :supplier_contact, :supplier_email, :telephone,
            :category, :notes, :registered_by, :status, NOW()
        )";
        
        $stmt = $conn->prepare($query);
        $stmt->execute([
            ':code' => $material_code,
            ':name' => $data->name,
            ':description' => $data->description ?? null,
            ':size' => $data->size ?? null,
            ':quantity' => $quantity,
            ':barcode' => $data->barcode ?? null,
            ':supplier_name' => $data->supplier_name,
            ':supplier_contact' => $data->supplier_contact,
            ':supplier_email' => $data->supplier_email ?? null,
            ':telephone' => $data->telephone,
            ':category' => $data->category,
            ':notes' => $data->notes ?? null,
            ':registered_by' => $registered_by,
            ':status' => $status
        ]);
        
        $material_id = $conn->lastInsertId();
        
        // Check if telephone matches any cadet
        $cadet_check = $conn->prepare("SELECT cadetid, fname, lname FROM cadet WHERE number = :tel");
        $cadet_check->execute([':tel' => $data->telephone]);
        $cadet_match = $cadet_check->fetch(PDO::FETCH_ASSOC);
        
        $assignment = null;
        if ($cadet_match) {
            // Check if material_assignments table exists
            try {
                $log_notes = "Material automatically assigned to cadet (telephone match)";
                
                $assign_query = "INSERT INTO material_assignments 
                                (material_id, cadet_id, assigned_by, notes, assignment_date) 
                                VALUES (:mid, :cid, :assigned_by, :notes, NOW())";
                $assign_stmt = $conn->prepare($assign_query);
                $assign_stmt->execute([
                    ':mid' => $material_id,
                    ':cid' => $cadet_match['cadetid'],
                    ':assigned_by' => $registered_by,
                    ':notes' => $log_notes
                ]);
                
                $assignment = [
                    'cadet_id' => $cadet_match['cadetid'],
                    'cadet_name' => $cadet_match['fname'] . ' ' . $cadet_match['lname']
                ];
            } catch (PDOException $e) {
                // Table might not exist, just log the error
                error_log("Material assignment table error: " . $e->getMessage());
            }
        }
        
        $response['success'] = true;
        $response['message'] = "Material registered successfully! Code: $material_code";
        $response['data'] = [
            'material_id' => $material_id,
            'material_code' => $material_code,
            'assignment' => $assignment
        ];
        
    } catch (PDOException $e) {
        $response['message'] = "Database error: " . $e->getMessage();
        error_log("Add material API error: " . $e->getMessage());
    }
    
} else {
    $response['message'] = "Method not allowed. Use POST";
    http_response_code(405);
}

echo json_encode($response);
?>