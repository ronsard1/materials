<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type");

require_once "../config/database.php";

$response = array('success' => false, 'message' => '', 'user' => null);

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $data = json_decode(file_get_contents("php://input"));
    
    if (!empty($data->email) && !empty($data->password)) {
        try {
            $database = new Database();
            $conn = $database->getConnection();
            
            $email = trim($data->email);
            $password = $data->password;
            
            $query = "SELECT userid, email, fname, lname, role FROM users WHERE email = :email AND role = 'admin' AND password = :password";
            $stmt = $conn->prepare($query);
            $stmt->bindParam(":email", $email);
            $stmt->bindParam(":password", $password);
            $stmt->execute();
            
            if ($stmt->rowCount() == 1) {
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                $token = bin2hex(random_bytes(32));
                
                $response['success'] = true;
                $response['message'] = "Login successful";
                $response['user'] = array(
                    'userid' => $user['userid'],
                    'email' => $user['email'],
                    'full_name' => $user['fname'] . ' ' . $user['lname'],
                    'fname' => $user['fname'],
                    'lname' => $user['lname'],
                    'role' => $user['role']
                );
                $response['token'] = $token;
            } else {
                $response['message'] = "Invalid admin credentials";
            }
        } catch (PDOException $e) {
            $response['message'] = "Database error: " . $e->getMessage();
        }
    } else {
        $response['message'] = "Email and password required";
    }
} else {
    $response['message'] = "Method not allowed";
}

echo json_encode($response);
?>