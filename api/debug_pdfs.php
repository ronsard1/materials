<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

$response = array(
    'success' => false,
    'message' => '',
    'pdf_files' => array(),
    'directory_structure' => array()
);

// Get the absolute path
$base_dir = realpath(__DIR__ . '/..');
$pdf_dir = $base_dir . DIRECTORY_SEPARATOR . 'gate_pass_pdfs';

$response['base_dir'] = $base_dir;
$response['pdf_dir'] = $pdf_dir;
$response['pdf_dir_exists'] = is_dir($pdf_dir);

if (is_dir($pdf_dir)) {
    // List all PDF files
    $files = scandir($pdf_dir);
    $pdf_files = array();
    
    foreach ($files as $file) {
        if (pathinfo($file, PATHINFO_EXTENSION) == 'pdf') {
            $pdf_files[] = array(
                'filename' => $file,
                'full_path' => $pdf_dir . DIRECTORY_SEPARATOR . $file,
                'size' => filesize($pdf_dir . DIRECTORY_SEPARATOR . $file),
                'modified' => date('Y-m-d H:i:s', filemtime($pdf_dir . DIRECTORY_SEPARATOR . $file))
            );
        }
    }
    
    $response['pdf_files'] = $pdf_files;
    $response['pdf_count'] = count($pdf_files);
    $response['success'] = true;
} else {
    $response['message'] = "PDF directory does not exist";
    
    // Try to create it
    if (mkdir($pdf_dir, 0777, true)) {
        $response['message'] = "PDF directory created successfully";
        $response['pdf_dir_exists'] = true;
    }
}

echo json_encode($response, JSON_PRETTY_PRINT);
?>