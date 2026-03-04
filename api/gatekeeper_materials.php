<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'data' => null);

// For now, skip authentication for testing
$database = new Database();
$conn = $database->getConnection();

// GET: Fetch materials
if ($_SERVER["REQUEST_METHOD"] == "GET") {
    try {
        $materials = $conn->query("
            SELECT m.*, c.fname, c.lname, c.rollno 
            FROM materials m 
            LEFT JOIN cadet c ON m.telephone = c.number 
            ORDER BY m.registered_date DESC
            LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);
        
        $response['success'] = true;
        $response['data'] = $materials;
    } catch (PDOException $e) {
        $response['message'] = "Error fetching materials: " . $e->getMessage();
    }
}

// POST: Register new material
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $data = json_decode(file_get_contents("php://input"), true);
    
    try {
        // Generate material code
        $material_count = $conn->query("SELECT COUNT(*) as count FROM materials")->fetch()['count'];
        $material_code = 'MAT-' . str_pad($material_count + 1, 6, '0', STR_PAD_LEFT);
        
        $query = "INSERT INTO materials (material_code, name, description, size, quantity, barcode, supplier_name, supplier_contact, supplier_email, telephone, category, notes, registered_by, status) 
                  VALUES (:code, :name, :desc, :size, :qty, :barcode, :supplier_name, :supplier_contact, :supplier_email, :telephone, :category, :notes, :registered_by, 'available')";
        $stmt = $conn->prepare($query);
        
        $stmt->execute([
            ':code' => $material_code,
            ':name' => $data['name'],
            ':desc' => $data['description'],
            ':size' => $data['size'],
            ':qty' => $data['quantity'],
            ':barcode' => $data['barcode'],
            ':supplier_name' => $data['supplier_name'],
            ':supplier_contact' => $data['supplier_contact'],
            ':supplier_email' => $data['supplier_email'],
            ':telephone' => $data['telephone'],
            ':category' => $data['category'],
            ':notes' => $data['notes'],
            ':registered_by' => $data['registered_by']
        ]);
        
        $material_id = $conn->lastInsertId();
        
        // Check if telephone matches any cadet
        $cadet_stmt = $conn->prepare("SELECT cadetid, fname, lname FROM cadet WHERE number = :tel");
        $cadet_stmt->execute([':tel' => $data['telephone']]);
        $cadet_match = $cadet_stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($cadet_match) {
            $log_notes = "Material automatically assigned to cadet (telephone match)";
            $assignment_query = "INSERT INTO material_assignments (material_id, cadet_id, assigned_by, notes) VALUES (:mid, :cid, :assigned_by, :notes)";
            $assignment_stmt = $conn->prepare($assignment_query);
            $assignment_stmt->execute([
                ':mid' => $material_id,
                ':cid' => $cadet_match['cadetid'],
                ':assigned_by' => $data['registered_by'],
                ':notes' => $log_notes
            ]);
        }
        
        $response['success'] = true;
        $response['message'] = "Material registered successfully! Code: $material_code";
        $response['data'] = array('material_code' => $material_code, 'material_id' => $material_id);
        
    } catch (PDOException $e) {
        $response['message'] = "Error registering material: " . $e->getMessage();
    }
}

echo json_encode($response);
?>