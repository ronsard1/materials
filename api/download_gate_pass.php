<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

require_once "../config/database.php";

// Include QR code library
require_once "../phpqrcode/qrlib.php";

$response = array('success' => false, 'message' => '', 'pdf_data' => null, 'filename' => '');

if (isset($_GET['pass_id'])) {
    $pass_id = intval($_GET['pass_id']);
    
    try {
        $database = new Database();
        $conn = $database->getConnection();
        
        // Get gate pass details with all necessary information
        $query = "
            SELECT gp.*, 
                   v.plate_number, v.vehicle_type, v.model,
                   d.fname as driver_fname, d.lname as driver_lname, d.rank as driver_rank,
                   o.fname as officer_fname, o.lname as officer_lname, o.rank as officer_rank,
                   u.fname as approver_fname, u.lname as approver_lname
            FROM gate_passes gp
            LEFT JOIN vehicles v ON gp.vehicle_id = v.vehicle_id
            LEFT JOIN workers d ON gp.driver_id = d.worker_id
            LEFT JOIN workers o ON gp.officer_id = o.worker_id
            LEFT JOIN users u ON gp.approved_by = u.userid
            WHERE gp.pass_id = ?
        ";
        
        $stmt = $conn->prepare($query);
        $stmt->execute([$pass_id]);
        $gate_pass = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($gate_pass) {
            $pass_number = $gate_pass['pass_number'];
            
            // Define paths
            $pdf_dir = __DIR__ . '/../gate_pass_pdfs/';
            $qr_dir = __DIR__ . '/../qrcodes/';
            $pdf_filename = 'gate_pass_' . $pass_number . '.pdf';
            $pdf_path = $pdf_dir . $pdf_filename;
            
            // Create directories if they don't exist
            if (!file_exists($pdf_dir)) {
                mkdir($pdf_dir, 0777, true);
            }
            if (!file_exists($qr_dir)) {
                mkdir($qr_dir, 0777, true);
            }
            
            // Generate QR code data
            $qr_data = "GATEPASS:" . $pass_number . ":" . $pass_id . ":" . $gate_pass['vehicle_id'];
            $qr_filename = $qr_dir . 'qr_' . $pass_number . '.png';
            
            // Generate QR code if it doesn't exist
            if (!file_exists($qr_filename)) {
                QRcode::png($qr_data, $qr_filename, QR_ECLEVEL_H, 8, 2);
                error_log("QR code generated at: " . $qr_filename);
            }
            
            // Check if PDF already exists
            if (!file_exists($pdf_path)) {
                // Include TCPDF library
                require_once('../tcpdf/tcpdf.php');
                
                // Create new PDF document
                $pdf = new TCPDF('P', 'mm', array(80, 120), true, 'UTF-8', false);
                
                // Set document information
                $pdf->SetCreator('RMA Gako');
                $pdf->SetAuthor('IO Department');
                $pdf->SetTitle('Gate Pass - ' . $pass_number);
                $pdf->SetSubject('Official Gate Pass');
                
                // Remove default header/footer
                $pdf->setPrintHeader(false);
                $pdf->setPrintFooter(false);
                
                // Set margins
                $pdf->SetMargins(3, 3, 3);
                $pdf->SetAutoPageBreak(false);
                
                // Add a page
                $pdf->AddPage();
                
                // Colors
                $rdf_blue = array(0, 51, 153);
                $rdf_green = array(0, 102, 0);
                $rdf_red = array(204, 0, 0);
                $rdf_gold = array(255, 204, 0);
                
                // Header
                $pdf->SetFillColorArray($rdf_green);
                $pdf->SetTextColor(255, 255, 255);
                $pdf->SetFont('helvetica', 'B', 10);
                $pdf->Cell(0, 6, 'RMA GAKO - IO DEPARTMENT', 0, 1, 'C', true);
                
                // Gate Pass Title
                $pdf->SetFillColorArray($rdf_red);
                $pdf->SetFont('helvetica', 'B', 12);
                $pdf->Cell(0, 6, 'GATE PASS', 0, 1, 'C', true);
                
                // Pass Number
                $pdf->SetFillColorArray($rdf_blue);
                $pdf->SetFont('helvetica', 'B', 9);
                $pdf->Cell(0, 5, $pass_number, 0, 1, 'C', true);
                
                $pdf->SetTextColor(0, 0, 0);
                $pdf->Ln(1);
                
                // Separator
                $pdf->SetDrawColorArray($rdf_gold);
                $pdf->SetLineWidth(0.2);
                $pdf->Cell(0, 0, '', 'T', 1);
                $pdf->Ln(1);
                
                // Vehicle Information
                $pdf->SetFont('helvetica', 'B', 7);
                $pdf->SetTextColorArray($rdf_blue);
                $pdf->Cell(18, 3, 'VEHICLE:', 0, 0);
                $pdf->SetFont('helvetica', '', 8);
                $pdf->SetTextColor(0, 0, 0);
                $pdf->Cell(0, 3, $gate_pass['plate_number'] ?: 'N/A', 0, 1);
                
                // Driver/Officer
                if ($gate_pass['driver_fname'] || $gate_pass['officer_fname']) {
                    $pdf->SetFont('helvetica', 'B', 7);
                    $pdf->SetTextColorArray($rdf_blue);
                    
                    if ($gate_pass['officer_fname']) {
                        $pdf->Cell(18, 3, 'OFFICER:', 0, 0);
                        $name = $gate_pass['officer_rank'] . ' ' . $gate_pass['officer_fname'] . ' ' . $gate_pass['officer_lname'];
                    } else {
                        $pdf->Cell(18, 3, 'DRIVER:', 0, 0);
                        $name = $gate_pass['driver_rank'] . ' ' . $gate_pass['driver_fname'] . ' ' . $gate_pass['driver_lname'];
                    }
                    
                    $pdf->SetFont('helvetica', '', 7);
                    $pdf->SetTextColor(0, 0, 0);
                    $pdf->Cell(0, 3, substr($name, 0, 30), 0, 1);
                }
                
                // Destination
                $pdf->SetFont('helvetica', 'B', 7);
                $pdf->SetTextColorArray($rdf_blue);
                $pdf->Cell(18, 3, 'TO:', 0, 0);
                $pdf->SetFont('helvetica', '', 7);
                $pdf->SetTextColor(0, 0, 0);
                $pdf->Cell(0, 3, $gate_pass['destination'] ?: 'N/A', 0, 1);
                
                // Purpose
                $pdf->SetFont('helvetica', 'B', 7);
                $pdf->SetTextColorArray($rdf_blue);
                $pdf->Cell(18, 3, 'PURPOSE:', 0, 0);
                $pdf->SetFont('helvetica', '', 7);
                $pdf->SetTextColor(0, 0, 0);
                $pdf->Cell(0, 3, ucwords(str_replace('_', ' ', $gate_pass['purpose'] ?: 'N/A')), 0, 1);
                
                // Time Out
                $pdf->SetFont('helvetica', 'B', 7);
                $pdf->SetTextColorArray($rdf_blue);
                $pdf->Cell(18, 3, 'TIME OUT:', 0, 0);
                $pdf->SetFont('helvetica', '', 7);
                $pdf->SetTextColor(0, 0, 0);
                $time_out = $gate_pass['time_out'] ? date('d/m H:i', strtotime($gate_pass['time_out'])) : 'N/A';
                $pdf->Cell(0, 3, $time_out, 0, 1);
                
                $pdf->Ln(1);
                
                // Green separator
                $pdf->SetDrawColorArray($rdf_green);
                $pdf->SetLineWidth(0.2);
                $pdf->Cell(0, 0, '', 'T', 1);
                $pdf->Ln(1);
                
                // QR CODE SECTION - IMPORTANT PART
                $current_y = $pdf->GetY();
                
                // Check if QR code exists
                if (file_exists($qr_filename)) {
                    // Draw border around QR code
                    $pdf->SetDrawColorArray($rdf_blue);
                    $pdf->SetLineWidth(0.3);
                    $pdf->Rect(15, $current_y, 50, 50);
                    
                    // Add QR code image
                    $pdf->Image($qr_filename, 17, $current_y + 2, 46, 46, 'PNG');
                    
                    // Add scan instruction
                    $pdf->SetY($current_y + 52);
                    $pdf->SetFont('helvetica', 'B', 6);
                    $pdf->SetTextColorArray($rdf_red);
                    $pdf->Cell(0, 2, 'SCAN QR AT GATE', 0, 1, 'C');
                    $pdf->SetY($current_y + 56);
                } else {
                    // Fallback if QR doesn't exist
                    $pdf->SetFont('helvetica', 'B', 8);
                    $pdf->SetTextColorArray($rdf_red);
                    $pdf->Cell(0, 3, 'QR: ' . substr($qr_data, 0, 30) . '...', 0, 1, 'C');
                    $pdf->Ln(2);
                }
                
                // Approval Section
                $pdf->SetFont('helvetica', 'B', 7);
                $pdf->SetTextColorArray($rdf_blue);
                $pdf->Cell(0, 2, 'APPROVED BY:', 0, 1, 'C');
                
                if (!empty($gate_pass['approver_fname'])) {
                    $pdf->SetFont('helvetica', 'B', 8);
                    $pdf->SetTextColor(0, 0, 0);
                    $approver_name = $gate_pass['approver_fname'] . ' ' . $gate_pass['approver_lname'];
                    $pdf->Cell(0, 3, substr($approver_name, 0, 25), 0, 1, 'C');
                }
                
                // Signature line
                $pdf->Ln(1);
                $pdf->SetDrawColorArray($rdf_blue);
                $pdf->SetLineWidth(0.3);
                $pdf->Cell(50, 0, '', 'T', 0, 'C');
                
                // Footer
                $pdf->SetY(-8);
                $pdf->SetFont('helvetica', 'I', 5);
                $pdf->SetTextColor(100, 100, 100);
                $pdf->Cell(0, 1, 'Issued: ' . date('d/m/Y H:i'), 0, 1, 'C');
                
                // Save PDF
                $pdf->Output($pdf_path, 'F');
                error_log("PDF generated at: " . $pdf_path);
            }
            
            // Serve the PDF
            if (file_exists($pdf_path)) {
                $pdf_content = file_get_contents($pdf_path);
                $base64_pdf = base64_encode($pdf_content);
                
                $response['success'] = true;
                $response['pdf_data'] = $base64_pdf;
                $response['filename'] = $pdf_filename;
                $response['message'] = 'PDF downloaded successfully';
            } else {
                $response['message'] = "Failed to generate PDF";
            }
            
        } else {
            $response['message'] = "Gate pass not found";
        }
    } catch (Exception $e) {
        $response['message'] = "Error: " . $e->getMessage();
        error_log("PDF generation error: " . $e->getMessage());
    }
} else {
    $response['message'] = "Pass ID required";
}

echo json_encode($response);
?>