<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

$categories = [
    'Electronics',
    'Laboratory Equipment',
    'Tools',
    'Furniture',
    'Sports Equipment',
    'Books',
    'Uniforms',
    'Stationery',
    'Medical Supplies',
    'Other'
];

$response = [
    'success' => true,
    'data' => $categories
];

echo json_encode($response);
?>