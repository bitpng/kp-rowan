<?php
require_once '../includes/config.php';
require_admin();

// Get filter period (default to 12 months)
$period = isset($_GET['period']) ? intval($_GET['period']) : 12;
if (!in_array($period, [1, 3, 6, 12])) {
    $period = 12;
}

// Fetch report data
try {
    // Revenue data (filtered by period)
    $revenue_data = $pdo->query("
        SELECT 
            DATE_FORMAT(PaymentDate, '%Y-%m') as month,
            SUM(Amount) as revenue
        FROM payments 
        WHERE Status = 'completed' AND PaymentDate >= DATE_SUB(CURDATE(), INTERVAL $period MONTH)
        GROUP BY DATE_FORMAT(PaymentDate, '%Y-%m')
        ORDER BY month ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Popular classes
    $popular_activities = $pdo->query("
        SELECT a.ClassName, COUNT(r.ReservationID) as booking_count 
        FROM activities a 
        JOIN sessions s ON a.ClassID = s.ClassID 
        JOIN reservations r ON s.SessionID = r.SessionID 
        GROUP BY a.ClassID 
        ORDER BY booking_count DESC LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Membership distribution
    $membership_dist = $pdo->query("
        SELECT m.PlanName, COUNT(u.UserID) as member_count 
        FROM users u
        JOIN membership m ON u.MembershipID = m.MembershipID
        WHERE u.Role = 'client' AND u.IsActive = TRUE
        GROUP BY u.MembershipID
    ")->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    die('Error fetching data: ' . $e->getMessage());
}

// Simple PDF generation using FPDF
// If FPDF is not available, we'll create a simple HTML version
if (file_exists('../fpdf/fpdf.php')) {
    require_once('../fpdf/fpdf.php');
    
    class PDF extends FPDF {
        function Header() {
            $this->SetFont('Arial', 'B', 16);
            $this->Cell(0, 10, 'KP Fitness - Reports & Analytics', 0, 1, 'C');
            $this->SetFont('Arial', '', 10);
            $this->Cell(0, 5, 'Generated: ' . date('Y-m-d H:i:s'), 0, 1, 'C');
            $this->Ln(10);
        }
        
        function Footer() {
            $this->SetY(-15);
            $this->SetFont('Arial', 'I', 8);
            $this->Cell(0, 10, 'Page ' . $this->PageNo(), 0, 0, 'C');
        }
        
        function DrawBarChart($data, $title, $x, $y, $width, $height) {
            if (empty($data)) return;
            
            $this->SetXY($x, $y);
            $this->SetFont('Arial', 'B', 12);
            $this->Cell($width, 10, $title, 0, 1);
            
            $maxValue = max(array_column($data, 'revenue'));
            $barWidth = ($width - 20) / count($data);
            $chartHeight = $height - 30;
            
            $this->SetFont('Arial', '', 8);
            $startX = $x + 10;
            $startY = $y + 20;
            
            foreach ($data as $index => $row) {
                $barHeight = ($row['revenue'] / $maxValue) * $chartHeight;
                $barX = $startX + ($index * $barWidth);
                $barY = $startY + $chartHeight - $barHeight;
                
                // Draw bar
                $this->SetFillColor(13, 110, 253);
                $this->Rect($barX, $barY, $barWidth - 2, $barHeight, 'F');
                
                // Label
                $this->SetXY($barX, $startY + $chartHeight + 2);
                $this->Cell($barWidth - 2, 5, substr($row['month'], 5), 0, 0, 'C');
            }
        }
    }
    
    $pdf = new PDF();
    $pdf->AddPage();
    
    // Revenue Chart
    if (!empty($revenue_data)) {
        $pdf->DrawBarChart($revenue_data, 'Monthly Revenue (Last ' . $period . ' Month' . ($period > 1 ? 's' : '') . ')', 10, 30, 190, 80);
        $pdf->Ln(90);
    }
    
    // Popular Activities
    $pdf->SetFont('Arial', 'B', 12);
    $pdf->Cell(0, 10, 'Most Popular Activities', 0, 1);
    $pdf->SetFont('Arial', '', 10);
    foreach ($popular_activities as $activity) {
        $pdf->Cell(0, 8, $activity['ClassName'] . ': ' . $activity['booking_count'] . ' bookings', 0, 1);
    }
    $pdf->Ln(5);
    
    // Membership Distribution
    $pdf->SetFont('Arial', 'B', 12);
    $pdf->Cell(0, 10, 'Active Membership Distribution', 0, 1);
    $pdf->SetFont('Arial', '', 10);
    foreach ($membership_dist as $mem) {
        $pdf->Cell(0, 8, $mem['PlanName'] . ': ' . $mem['member_count'] . ' members', 0, 1);
    }
    
    $pdf->Output('D', 'reports_' . date('Y-m-d_His') . '.pdf');
    
} else {
    // Fallback: HTML version that can be printed as PDF
    header('Content-Type: text/html; charset=utf-8');
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <title>KP Fitness - Reports & Analytics</title>
        <style>
            body { font-family: Arial, sans-serif; margin: 20px; }
            h1 { text-align: center; color: #333; }
            .chart-container { margin: 30px 0; page-break-inside: avoid; }
            table { width: 100%; border-collapse: collapse; margin: 20px 0; }
            th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
            th { background-color: #ff6b00; color: white; }
            @media print {
                body { margin: 0; }
                .no-print { display: none; }
            }
        </style>
    </head>
    <body>
        <h1>KP Fitness - Reports & Analytics</h1>
        <p style="text-align: center;">Generated: <?php echo date('Y-m-d H:i:s'); ?></p>
        
        <div class="chart-container">
            <h2>Monthly Revenue (Last <?php echo $period; ?> Month<?php echo $period > 1 ? 's' : ''; ?>)</h2>
            <table>
                <tr><th>Month</th><th>Revenue (RM)</th></tr>
                <?php foreach ($revenue_data as $row): ?>
                    <tr><td><?php echo $row['month']; ?></td><td><?php echo number_format($row['revenue'], 2); ?></td></tr>
                <?php endforeach; ?>
            </table>
        </div>
        
        <div class="chart-container">
            <h2>Most Popular Activities</h2>
            <table>
                <tr><th>Activity</th><th>Bookings</th></tr>
                <?php foreach ($popular_activities as $activity): ?>
                    <tr><td><?php echo htmlspecialchars($activity['ClassName']); ?></td><td><?php echo $activity['booking_count']; ?></td></tr>
                <?php endforeach; ?>
            </table>
        </div>
        
        <div class="chart-container">
            <h2>Active Membership Distribution</h2>
            <table>
                <tr><th>Plan Name</th><th>Members</th></tr>
                <?php foreach ($membership_dist as $mem): ?>
                    <tr><td><?php echo htmlspecialchars($mem['PlanName']); ?></td><td><?php echo $mem['member_count']; ?></td></tr>
                <?php endforeach; ?>
            </table>
        </div>
        
        <div class="no-print" style="text-align: center; margin-top: 30px;">
            <button onclick="window.print()">Print / Save as PDF</button>
        </div>
    </body>
    </html>
    <?php
}
exit;

