<?php
// ✅ FIX CORS FOR FLUTTER WEB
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

$response = array('success' => false, 'message' => '', 'user' => null);

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    $raw_input = file_get_contents("php://input");
    $data = json_decode($raw_input);
    
    if (!empty($data->email) && !empty($data->password)) {
        
        try {
            $database = new Database();
            $conn = $database->getConnection();
            
            $email = trim($data->email);
            $password = $data->password;
            
            $query = "SELECT * FROM users WHERE email = :email AND role = 'gatekeeper'";
            $stmt = $conn->prepare($query);
            $stmt->bindParam(":email", $email);
            $stmt->execute();
            
            if ($stmt->rowCount() == 1) {
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($password === $user['password']) {
                    
                    // Generate token for mobile app (but don't save to database)
                    $token = bin2hex(random_bytes(32));
                    
                    // ❌ REMOVED the database update that was causing the error
                    
                    $full_name = trim($user['fname'] . ' ' . $user['lname']);
                    
                    $response['success'] = true;
                    $response['message'] = "Login successful";
                    $response['user'] = array(
                        'userid' => $user['userid'],
                        'email' => $user['email'],
                        'full_name' => $full_name,
                        'fname' => $user['fname'],
                        'lname' => $user['lname'],
                        'role' => $user['role']
                    );
                    $response['token'] = $token; // Send token even though not stored
                    
                } else {
                    $response['message'] = "Invalid password";
                }
            } else {
                $response['message'] = "Gatekeeper account not found";
            }
            
        } catch (PDOException $e) {
            $response['message'] = "Database error: " . $e->getMessage();
        }
        
    } else {
        $response['message'] = "Email and password are required";
    }
    
} else {
    $response['message'] = "Method not allowed. Use POST";
    http_response_code(405);
}

echo json_encode($response);
?>