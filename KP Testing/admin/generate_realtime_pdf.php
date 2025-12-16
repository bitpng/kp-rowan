<?php
require_once '../includes/config.php';
require_admin();

// Fetch the same data as realtime_activity.php
$last24Hours = date('Y-m-d H:i:s', strtotime('-24 hours'));

try {
    // New user registrations
    $stmt = $pdo->prepare("
        SELECT DATE_FORMAT(CreatedAt, '%H:00') as hour, COUNT(*) as count
        FROM users 
        WHERE CreatedAt >= ? AND Role != 'admin'
        GROUP BY DATE_FORMAT(CreatedAt, '%H:00')
        ORDER BY hour ASC
    ");
    $stmt->execute([$last24Hours]);
    $registrations_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Membership purchases
    $stmt = $pdo->prepare("
        SELECT m.PlanName, COUNT(p.PaymentID) as count
        FROM payments p
        JOIN membership m ON p.MembershipID = m.MembershipID
        WHERE p.PaymentDate >= ? AND p.Status = 'completed'
        GROUP BY m.MembershipID
    ");
    $stmt->execute([$last24Hours]);
    $memberships_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Bookings
    $stmt = $pdo->prepare("
        SELECT DATE_FORMAT(BookingDate, '%H:00') as hour, COUNT(*) as count
        FROM reservations 
        WHERE BookingDate >= ?
        GROUP BY DATE_FORMAT(BookingDate, '%H:00')
        ORDER BY hour ASC
    ");
    $stmt->execute([$last24Hours]);
    $bookings_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Sessions completed
    $columnCheck = $pdo->query("SHOW COLUMNS FROM sessions LIKE 'StartTime'");
    $hasStartTime = $columnCheck->rowCount() > 0;
    
    $stmt = $pdo->prepare("
        SELECT DATE_FORMAT(s.SessionDate, '%H:00') as hour, COUNT(*) as count
        FROM sessions s
        WHERE s.Status = 'completed' AND s.SessionDate >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        GROUP BY DATE_FORMAT(s.SessionDate, '%H:00')
        ORDER BY hour ASC
    ");
    $stmt->execute();
    $sessions_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Summary counts
    $total_registrations = $pdo->query("SELECT COUNT(*) FROM users WHERE CreatedAt >= '$last24Hours' AND Role != 'admin'")->fetchColumn();
    $total_memberships = $pdo->query("SELECT COUNT(*) FROM payments WHERE PaymentDate >= '$last24Hours' AND Status = 'completed'")->fetchColumn();
    $total_bookings = $pdo->query("SELECT COUNT(*) FROM reservations WHERE BookingDate >= '$last24Hours'")->fetchColumn();
    $total_sessions = $pdo->query("SELECT COUNT(*) FROM sessions WHERE Status = 'completed' AND SessionDate >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
    
} catch (PDOException $e) {
    die('Error fetching data: ' . $e->getMessage());
}

// Simple PDF generation - HTML version that can be printed as PDF
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html>
<head>
    <title>KP Fitness - Real-Time Activity Report</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        body { 
            font-family: Arial, sans-serif; 
            margin: 20px; 
            background: white;
        }
        h1 { 
            text-align: center; 
            color: #333; 
            margin-bottom: 10px;
        }
        .subtitle {
            text-align: center;
            color: #666;
            margin-bottom: 30px;
        }
        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
            margin: 30px 0;
        }
        .summary-card {
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            border-radius: 8px;
            padding: 15px;
            text-align: center;
        }
        .summary-card h3 {
            margin: 0;
            font-size: 24px;
            color: #ff6b00;
        }
        .summary-card p {
            margin: 5px 0 0 0;
            color: #666;
        }
        .chart-container { 
            margin: 30px 0; 
            page-break-inside: avoid;
            background: white;
            padding: 20px;
            border: 1px solid #dee2e6;
            border-radius: 8px;
        }
        .chart-container h2 {
            margin-top: 0;
            color: #333;
            border-bottom: 2px solid #ff6b00;
            padding-bottom: 10px;
        }
        canvas {
            max-height: 300px;
        }
        table { 
            width: 100%; 
            border-collapse: collapse; 
            margin: 20px 0; 
        }
        th, td { 
            border: 1px solid #ddd; 
            padding: 8px; 
            text-align: left; 
        }
        th { 
            background-color: #ff6b00; 
            color: white; 
        }
        @media print {
            body { margin: 0; padding: 10px; }
            .no-print { display: none; }
            .chart-container { page-break-inside: avoid; }
        }
        @page {
            margin: 1cm;
        }
    </style>
</head>
<body>
    <h1>KP Fitness - Real-Time Activity Report</h1>
    <p class="subtitle">Last 24 Hours - Generated: <?php echo date('Y-m-d H:i:s'); ?></p>
    
    <div class="summary-grid">
        <div class="summary-card">
            <h3><?php echo $total_registrations; ?></h3>
            <p>New Registrations</p>
        </div>
        <div class="summary-card">
            <h3><?php echo $total_memberships; ?></h3>
            <p>Memberships Purchased</p>
        </div>
        <div class="summary-card">
            <h3><?php echo $total_bookings; ?></h3>
            <p>New Bookings</p>
        </div>
        <div class="summary-card">
            <h3><?php echo $total_sessions; ?></h3>
            <p>Sessions Completed</p>
        </div>
    </div>
    
    <div class="chart-container">
        <h2>New User Registrations by Hour</h2>
        <canvas id="registrationsChart"></canvas>
    </div>
    
    <div class="chart-container">
        <h2>Membership Types Purchased</h2>
        <canvas id="membershipsChart"></canvas>
    </div>
    
    <div class="chart-container">
        <h2>New Bookings by Hour</h2>
        <canvas id="bookingsChart"></canvas>
    </div>
    
    <div class="chart-container">
        <h2>Sessions Completed by Hour</h2>
        <canvas id="sessionsChart"></canvas>
    </div>
    
    <div class="no-print" style="text-align: center; margin-top: 30px;">
        <button onclick="window.print()" style="padding: 10px 20px; font-size: 16px; background: #ff6b00; color: white; border: none; border-radius: 5px; cursor: pointer;">
            Print / Save as PDF
        </button>
    </div>
    
    <script>
    Chart.defaults.font.family = 'Arial';
    Chart.defaults.color = '#333';
    
    // Registrations Chart
    new Chart(document.getElementById('registrationsChart'), {
        type: 'line',
        data: {
            labels: <?php echo json_encode(array_column($registrations_data, 'hour')); ?>,
            datasets: [{
                label: 'Registrations',
                data: <?php echo json_encode(array_column($registrations_data, 'count')); ?>,
                borderColor: '#0d6efd',
                backgroundColor: 'rgba(13, 110, 253, 0.1)',
                borderWidth: 2,
                fill: true,
                tension: 0.4
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: true,
            scales: { y: { beginAtZero: true } },
            plugins: { legend: { display: false } }
        }
    });
    
    // Memberships Chart
    new Chart(document.getElementById('membershipsChart'), {
        type: 'doughnut',
        data: {
            labels: <?php echo json_encode(array_column($memberships_data, 'PlanName')); ?>,
            datasets: [{
                data: <?php echo json_encode(array_column($memberships_data, 'count')); ?>,
                backgroundColor: ['#0d6efd', '#17a2b8', '#ffc107', '#fd7e14', '#dc3545']
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: true,
            plugins: { legend: { position: 'bottom' } }
        }
    });
    
    // Bookings Chart
    new Chart(document.getElementById('bookingsChart'), {
        type: 'bar',
        data: {
            labels: <?php echo json_encode(array_column($bookings_data, 'hour')); ?>,
            datasets: [{
                label: 'Bookings',
                data: <?php echo json_encode(array_column($bookings_data, 'count')); ?>,
                backgroundColor: '#17a2b8'
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: true,
            scales: { y: { beginAtZero: true } },
            plugins: { legend: { display: false } }
        }
    });
    
    // Sessions Chart
    new Chart(document.getElementById('sessionsChart'), {
        type: 'line',
        data: {
            labels: <?php echo json_encode(array_column($sessions_data, 'hour')); ?>,
            datasets: [{
                label: 'Sessions',
                data: <?php echo json_encode(array_column($sessions_data, 'count')); ?>,
                borderColor: '#28a745',
                backgroundColor: 'rgba(40, 167, 69, 0.1)',
                borderWidth: 2,
                fill: true,
                tension: 0.4
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: true,
            scales: { y: { beginAtZero: true } },
            plugins: { legend: { display: false } }
        }
    });
    </script>
</body>
</html>
<?php
exit;

