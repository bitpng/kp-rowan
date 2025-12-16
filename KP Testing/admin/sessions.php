<?php
define('PAGE_TITLE', 'Session Scheduling');
require_once '../includes/config.php';
require_admin();

$feedback = [];
$edit_session = null;

// --- Auto-update session status based on time ---
try {
    // Check if StartTime column exists
    $columnCheck = $pdo->query("SHOW COLUMNS FROM sessions LIKE 'StartTime'");
    $hasStartTime = $columnCheck->rowCount() > 0;
    
    if ($hasStartTime) {
        $now = date('Y-m-d H:i:s');
        // Update scheduled to ongoing when StartTime is reached
        $pdo->exec("
            UPDATE sessions 
            SET Status = 'ongoing' 
            WHERE Status = 'scheduled' 
            AND CONCAT(SessionDate, ' ', StartTime) <= '$now'
        ");
        // Update ongoing to completed when EndTime is reached
        $pdo->exec("
            UPDATE sessions 
            SET Status = 'completed' 
            WHERE Status = 'ongoing' 
            AND CONCAT(SessionDate, ' ', EndTime) <= '$now'
        ");
    }
} catch (PDOException $e) {
    // Silently fail - don't break the page if status update fails
    error_log("Failed to auto-update session status: " . $e->getMessage());
}

// --- Handle Form Submissions ---

// Handle Create or Update Session
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_session'])) {
    validate_csrf_token($_POST['csrf_token']);
    $classId = intval($_POST['classId']);
    $trainerId = intval($_POST['trainerId']);
    $sessionDate = sanitize_input($_POST['sessionDate']);
    $startTime = sanitize_input($_POST['startTime']);
    $endTime = sanitize_input($_POST['endTime']);
    $room = sanitize_input($_POST['room']);
    $sessionId = isset($_POST['sessionId']) ? intval($_POST['sessionId']) : null;

    // Validation
    if (empty($classId) || empty($trainerId) || empty($sessionDate) || empty($startTime) || empty($endTime) || empty($room)) {
        $feedback = ['type' => 'danger', 'message' => 'Please fill in all required fields.'];
    } elseif ($startTime >= $endTime) {
        $feedback = ['type' => 'danger', 'message' => 'End Time must be after Start Time.'];
    } else {
        try {
            // Check if StartTime column exists
            $columnCheck = $pdo->query("SHOW COLUMNS FROM sessions LIKE 'StartTime'");
            $hasStartTime = $columnCheck->rowCount() > 0;
            
            if ($hasStartTime) {
                if ($sessionId) { // Update
                    $stmt = $pdo->prepare("UPDATE sessions SET ClassID = ?, TrainerID = ?, SessionDate = ?, StartTime = ?, EndTime = ?, Room = ? WHERE SessionID = ?");
                    if ($stmt->execute([$classId, $trainerId, $sessionDate, $startTime, $endTime, $room, $sessionId])) {
                        $feedback = ['type' => 'success', 'message' => 'Session updated successfully.'];
                    }
                } else { // Create
                    $stmt = $pdo->prepare("INSERT INTO sessions (ClassID, TrainerID, SessionDate, StartTime, EndTime, Room) VALUES (?, ?, ?, ?, ?, ?)");
                    if ($stmt->execute([$classId, $trainerId, $sessionDate, $startTime, $endTime, $room])) {
                        $feedback = ['type' => 'success', 'message' => 'Session scheduled successfully.'];
                    }
                }
            } else {
                // Fallback to old schema - use Time field and calculate duration
                $stmt_activity = $pdo->prepare("SELECT Duration FROM activities WHERE ClassID = ?");
                $stmt_activity->execute([$classId]);
                $activity = $stmt_activity->fetch();
                $duration = $activity['Duration'] ?? 60; // Default 60 minutes
                
                if ($sessionId) { // Update
                    $stmt = $pdo->prepare("UPDATE sessions SET ClassID = ?, TrainerID = ?, SessionDate = ?, Time = ?, Room = ? WHERE SessionID = ?");
                    if ($stmt->execute([$classId, $trainerId, $sessionDate, $startTime, $room, $sessionId])) {
                        $feedback = ['type' => 'success', 'message' => 'Session updated successfully. Please run the migration script to enable StartTime/EndTime features.'];
                    }
                } else { // Create
                    $stmt = $pdo->prepare("INSERT INTO sessions (ClassID, TrainerID, SessionDate, Time, Room) VALUES (?, ?, ?, ?, ?)");
                    if ($stmt->execute([$classId, $trainerId, $sessionDate, $startTime, $room])) {
                        $feedback = ['type' => 'success', 'message' => 'Session scheduled successfully. Please run the migration script to enable StartTime/EndTime features.'];
                    }
                }
            }
        } catch (PDOException $e) {
            $feedback = ['type' => 'danger', 'message' => 'Database error: ' . $e->getMessage()];
        }
    }
}

// Handle Cancel/Reactivate Session
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['cancel_session']) || isset($_POST['reactivate_session']))) {
    validate_csrf_token($_POST['csrf_token']);
    $sessionId = intval($_POST['sessionId']);
    $newStatus = isset($_POST['cancel_session']) ? 'cancelled' : 'scheduled';
    $action = $newStatus === 'cancelled' ? 'cancelled' : 'reactivated';
    try {
        $stmt = $pdo->prepare("UPDATE sessions SET Status = ? WHERE SessionID = ?");
        if ($stmt->execute([$newStatus, $sessionId])) {
            $feedback = ['type' => 'success', 'message' => "Session has been $action."];
        }
    } catch (PDOException $e) {
        $feedback = ['type' => 'danger', 'message' => 'Database error: ' . $e->getMessage()];
    }
}

// Handle Delete Session
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_session'])) {
    validate_csrf_token($_POST['csrf_token']);
    $sessionId = intval($_POST['sessionId']);
    try {
        $stmt = $pdo->prepare("DELETE FROM sessions WHERE SessionID = ?");
        if ($stmt->execute([$sessionId])) {
            $feedback = ['type' => 'success', 'message' => 'Session deleted successfully.'];
        }
    } catch (PDOException $e) {
        $feedback = ['type' => 'danger', 'message' => 'Database error: ' . $e->getMessage()];
    }
}

// --- Fetch Data for Display ---
try {
    // Check if StartTime column exists (for migration compatibility)
    $columnCheck = $pdo->query("SHOW COLUMNS FROM sessions LIKE 'StartTime'");
    $hasStartTime = $columnCheck->rowCount() > 0;
    
    // Fetch sessions - use appropriate column based on schema
    if ($hasStartTime) {
        $orderBy = "ORDER BY s.SessionDate DESC, s.StartTime DESC";
        $selectFields = "s.*, s.StartTime, s.EndTime, a.ClassName, a.MaxCapacity, u.FullName as TrainerName";
    } else {
        $orderBy = "ORDER BY s.SessionDate DESC, s.Time DESC";
        $selectFields = "s.*, s.Time as StartTime, ADDTIME(s.Time, SEC_TO_TIME(a.Duration * 60)) as EndTime, a.ClassName, a.MaxCapacity, u.FullName as TrainerName";
    }
    
    $stmt = $pdo->prepare("
        SELECT $selectFields
        FROM sessions s
        JOIN activities a ON s.ClassID = a.ClassID
        JOIN users u ON s.TrainerID = u.UserID
        WHERE u.Role = 'trainer'
        $orderBy
    ");
    $stmt->execute();
    $sessions = $stmt->fetchAll();

    // Fetch active activities for the dropdown
    $stmt_activities = $pdo->prepare("SELECT ClassID, ClassName FROM activities WHERE IsActive = TRUE ORDER BY ClassName");
    $stmt_activities->execute();
    $active_activities = $stmt_activities->fetchAll();
    
    // Fetch active trainers for the dropdown
    $stmt_trainers = $pdo->prepare("SELECT UserID, FullName FROM users WHERE IsActive = TRUE AND Role = 'trainer' ORDER BY FullName");
    $stmt_trainers->execute();
    $active_trainers = $stmt_trainers->fetchAll();

} catch (PDOException $e) {
    $feedback = ['type' => 'danger', 'message' => 'Could not fetch data: ' . $e->getMessage()];
    $sessions = $active_activities = $active_trainers = [];
}

include 'includes/admin_header.php';
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">Session Scheduling</h1>
</div>

<?php if (!empty($feedback)): ?>
    <div class="alert alert-<?php echo $feedback['type']; ?> alert-dismissible fade show" role="alert">
        <?php echo $feedback['message']; ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- Schedule Session Form -->
<div class="mb-4">
    <h3 class="mb-3">Schedule New Session</h3>
    <form action="sessions.php" method="POST">
        <input type="hidden" name="csrf_token" value="<?php echo get_csrf_token(); ?>">
        <div class="row g-3">
            <div class="col-md-6">
                <label for="classId" class="form-label">Activity</label>
                <select class="form-select" id="classId" name="classId" required>
                    <option value="">Select an activity...</option>
                    <?php foreach ($active_activities as $activity): ?>
                        <option value="<?php echo $activity['ClassID']; ?>"><?php echo htmlspecialchars($activity['ClassName']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label for="trainerId" class="form-label">Trainer</label>
                <select class="form-select" id="trainerId" name="trainerId" required>
                    <option value="">Select a trainer...</option>
                     <?php foreach ($active_trainers as $trainer): ?>
                        <option value="<?php echo $trainer['UserID']; ?>"><?php echo htmlspecialchars($trainer['FullName']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label for="sessionDate" class="form-label">Date</label>
                <input type="date" class="form-control" id="sessionDate" name="sessionDate" required>
            </div>
            <div class="col-md-3">
                <label for="startTime" class="form-label">Start Time</label>
                <input type="time" class="form-control" id="startTime" name="startTime" required>
            </div>
            <div class="col-md-3">
                <label for="endTime" class="form-label">End Time</label>
                <input type="time" class="form-control" id="endTime" name="endTime" required>
            </div>
            <div class="col-md-3">
                <label for="room" class="form-label">Room</label>
                <input type="text" class="form-control" id="room" name="room" placeholder="e.g., Studio A" required>
            </div>
            <div class="col-12">
                <button type="submit" name="save_session" class="btn btn-primary">Schedule Session</button>
            </div>
        </div>
    </form>
</div>

<!-- Scheduled Sessions List -->
<div class="mb-4">
    <h3 class="mb-3">Scheduled Sessions</h3>
    <div class="table-responsive">
        <table class="table table-striped table-hover">
            <thead class="table-dark">
                <tr>
                    <th>Date</th>
                    <th>Start Time</th>
                    <th>End Time</th>
                    <th>Activity</th>
                    <th>Trainer</th>
                    <th>Room</th>
                    <th>Bookings</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($sessions)): ?>
                    <tr>
                        <td colspan="9" class="text-center">No sessions found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($sessions as $session): ?>
                        <tr>
                            <td><?php echo format_date($session['SessionDate']); ?></td>
                            <td><?php echo format_time($session['StartTime']); ?></td>
                            <td><?php echo format_time($session['EndTime']); ?></td>
                            <td><?php echo htmlspecialchars($session['ClassName']); ?></td>
                            <td><?php echo htmlspecialchars($session['TrainerName']); ?></td>
                            <td><?php echo htmlspecialchars($session['Room']); ?></td>
                            <td><?php echo $session['CurrentBookings']; ?> / <?php echo $session['MaxCapacity']; ?></td>
                            <td>
                                <?php 
                                $statusClass = 'bg-secondary';
                                if ($session['Status'] === 'scheduled') $statusClass = 'bg-success';
                                if ($session['Status'] === 'ongoing') $statusClass = 'bg-info';
                                if ($session['Status'] === 'completed') $statusClass = 'bg-secondary';
                                if ($session['Status'] === 'cancelled') $statusClass = 'bg-danger';
                                ?>
                                <span class="badge <?php echo $statusClass; ?> text-capitalize"><?php echo htmlspecialchars($session['Status']); ?></span>
                            </td>
                            <td>
                                <div class="btn-group" role="group">
                                    <a href="view_attendance.php?session_id=<?php echo $session['SessionID']; ?>" class="btn btn-info btn-sm">
                                        <i class="fas fa-eye me-1"></i>View Attendance
                                    </a>
                                    <form action="sessions.php" method="POST" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo get_csrf_token(); ?>">
                                        <input type="hidden" name="sessionId" value="<?php echo $session['SessionID']; ?>">
                                        <?php if ($session['Status'] === 'scheduled'): ?>
                                            <button type="submit" name="cancel_session" class="btn btn-danger btn-sm">Cancel</button>
                                        <?php elseif ($session['Status'] === 'cancelled'): ?>
                                            <button type="submit" name="reactivate_session" class="btn btn-success btn-sm">Reactivate</button>
                                        <?php endif; ?>
                                        <button type="submit" name="delete_session" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to delete this session? This action cannot be undone.');">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include 'includes/admin_footer.php'; ?>
