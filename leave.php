<?php
session_start();
require_once 'config.php';

if (!isset($_SESSION['employee_id'])) {
    header("Location: index.php");
    exit();
}

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
$success = '';

// Fetch employee's department
try {
    $stmt = $pdo->prepare("SELECT department_id, name FROM employees WHERE id = ?");
    $stmt->execute([$_SESSION['employee_id']]);
    $employee = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$employee) {
        $error = "Employee not found. Please contact COO.";
        $dept_id = null;
    } else {
        $dept_id = $employee['department_id'];
        $_SESSION['employee_name'] = $employee['name']; // Store name for reference
    }
} catch (PDOException $e) {
    $error = "Error fetching employee details: " . $e->getMessage();
    error_log("PDOException (employee fetch): " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
    $dept_id = null;
}

// Fetch same department employees (excluding self)
$substitutes = [];
if ($dept_id) {
    try {
        $stmt = $pdo->prepare("SELECT id, name FROM employees WHERE department_id = ? AND id != ? ORDER BY name");
        $stmt->execute([$dept_id, $_SESSION['employee_id']]);
        $substitutes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($substitutes)) {
            $error = "No colleagues found in your department. Please contact COO.";
        }
    } catch (PDOException $e) {
        $error = "Error fetching colleagues: " . $e->getMessage();
        error_log("PDOException (substitutes fetch): " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
    }
}

// Mock leave balance (in days) - In production, fetch from DB
$leave_balance = [
    'annual' => 20,
    'sick' => 10,
    'maternity' => 90,
    'paternity' => 14,
    'Others' => 5
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verify CSRF token
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $error = "Invalid CSRF token.";
    } else {
        $start_date = filter_input(INPUT_POST, 'start_date', FILTER_SANITIZE_STRING);
        $end_date = filter_input(INPUT_POST, 'end_date', FILTER_SANITIZE_STRING);
        $leave_type = filter_input(INPUT_POST, 'leave_type', FILTER_SANITIZE_STRING);
        $reason = filter_input(INPUT_POST, 'reason', FILTER_SANITIZE_STRING);
        $substitute_id = filter_input(INPUT_POST, 'substitute_id', FILTER_SANITIZE_NUMBER_INT);

        // Calculate leave duration
        $start = new DateTime($start_date);
        $end = new DateTime($end_date);
        $interval = $start->diff($end);
        $days_requested = $interval->days + 1;

        // Validate inputs
        if (empty($start_date) || empty($end_date) || empty($leave_type) || empty($reason) || empty($substitute_id)) {
            $error = "All fields are required.";
        } elseif (!in_array($leave_type, array_keys($leave_balance))) {
            $error = "Invalid leave type.";
        } elseif (strtotime($start_date) > strtotime($end_date)) {
            $error = "End date must be after start date.";
        } elseif ($days_requested > $leave_balance[$leave_type]) {
            $error = "Insufficient leave balance for $leave_type leave.";
        } elseif (!$substitute_id || !array_key_exists(array_search($substitute_id, array_column($substitutes, 'id')), $substitutes)) {
            $error = "Invalid substitute selection.";
        } else {
            // Check substitute availability
            try {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM leaves WHERE employee_id = ? AND status IN ('pending', 'approved') AND start_date <= ? AND end_date >= ?");
                $stmt->execute([$substitute_id, $end_date, $start_date]);
                $overlapping = $stmt->fetchColumn();

                if ($overlapping > 0) {
                    $error = "Selected substitute is not available during the requested period.";
                } else {
                    // Insert leave request
                    try {
                        $stmt = $pdo->prepare("INSERT INTO leaves (employee_id, leave_type, start_date, end_date, reason, status) VALUES (?, ?, ?, ?, ?, 'pending')");
                        $stmt->execute([$_SESSION['employee_id'], $leave_type, $start_date, $end_date, $reason]);
                        $leave_id = $pdo->lastInsertId();

                        // Insert coverage request
                        try {
                            $stmt = $pdo->prepare("INSERT INTO coverage_requests (leave_id, substitute_employee_id, status) VALUES (?, ?, 'pending')");
                            $stmt->execute([$leave_id, $substitute_id]);
                            $success = "Leave request submitted successfully. The substitute will be notified to accept or reject the coverage request.";
                        } catch (PDOException $e) {
                            $error = "Error inserting coverage request: " . $e->getMessage();
                            error_log("PDOException (coverage insert): " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
                        }
                    } catch (PDOException $e) {
                        $error = "Error inserting leave request: " . $e->getMessage();
                        error_log("PDOException (leave insert): " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
                    }
                }
            } catch (PDOException $e) {
                $error = "Error checking substitute availability: " . $e->getMessage();
                error_log("PDOException (availability check): " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FineMark Global - Leave Request</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background-color: #f8fafc;
        }
        .flatpickr-input {
            background: #fff;
            border: 1px solid #d1d5db;
            border-radius: 0.375rem;
            padding: 0.75rem 1rem;
            width: 100%;
            transition: all 0.2s ease;
        }
        .flatpickr-input:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
        }
        .navbar-collapse {
            transition: max-height 0.3s ease-in-out;
        }
        .modal {
            transition: opacity 0.3s ease-in-out, transform 0.3s ease-in-out;
        }
    </style>
</head>
<body class="min-h-screen">
    <nav class="fixed top-0 w-full z-50 bg-gradient-to-r from-blue-700 to-blue-900 text-white shadow-lg">
        <div class="container mx-auto px-4 py-4 flex justify-between items-center">
            <h1 class="text-xl font-semibold">FineMark Global</h1>
            <button id="menuToggle" class="md:hidden focus:outline-none" aria-label="Toggle navigation menu">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                </svg>
            </button>
            <div id="navMenu" class="navbar-collapse max-h-0 md:max-h-full overflow-hidden md:flex md:items-center md:space-x-6" role="navigation">
                <a href="home.php" class="block py-2 md:py-0 hover:text-blue-200 transition duration-200">Home</a>
                <?php if ($_SESSION['role'] === 'admin'): ?>
                    <a href="admin.php" class="block py-2 md:py-0 hover:text-blue-200 transition duration-200">Admin Dashboard</a>
                <?php endif; ?>
                <a href="logout.php" class="block py-2 md:py-0 hover:text-blue-200 transition duration-200">Logout</a>
            </div>
        </div>
    </nav>
    <div class="container mx-auto mt-20 px-4 flex justify-center">
        <div class="bg-white p-8 rounded-2xl shadow-xl w-full max-w-lg">
            <h2 class="text-2xl font-bold text-gray-900 mb-3 text-center">Leave Request Form</h2>
            <p class="text-gray-500 text-sm text-center mb-6">Please fill in the details to submit your leave request, including a suggested substitute from your department.</p>
            <?php if (!empty($error)): ?>
                <div class="flex items-center bg-red-100 text-red-700 p-3 rounded-lg mb-6 animate-fade-in" role="alert">
                    <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                    </svg>
                    <span><?php echo htmlspecialchars($error); ?></span>
                </div>
            <?php endif; ?>
            <?php if (!empty($success)): ?>
                <div class="flex items-center bg-green-100 text-green-700 p-3 rounded-lg mb-6 animate-fade-in" role="alert">
                    <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                    </svg>
                    <span><?php echo htmlspecialchars($success); ?></span>
                </div>
            <?php endif; ?>
            <form id="leaveForm" method="POST" class="space-y-6" onsubmit="openConfirmationModal(event)">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <div>
                    <label for="leave_type" class="block text-sm font-medium text-gray-700">Leave Type</label>
                    <select name="leave_type" id="leave_type" required class="mt-1 w-full px-4 py-2 border border-gray-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 transition duration-200" aria-describedby="leave_type_error">
                        <option value="" disabled selected>Select leave type</option>
                        <?php foreach ($leave_balance as $type => $balance): ?>
                            <option value="<?php echo htmlspecialchars($type); ?>"> <?php echo ucfirst(str_replace('_', ' ', $type)); ?> (Balance: <?php echo $balance; ?> days)</option>
                        <?php endforeach; ?>
                    </select>
                    <p id="leave_type_error" class="text-red-500 text-xs mt-1 hidden">Please select a leave type.</p>
                </div>
                <div>
                    <label for="start_date" class="block text-sm font-medium text-gray-700">Start Date</label>
                    <input type="text" name="start_date" id="start_date" required class="flatpickr-input mt-1" aria-describedby="start_date_error">
                    <p id="start_date_error" class="text-red-500 text-xs mt-1 hidden">Please select a valid start date.</p>
                </div>
                <div>
                    <label for="end_date" class="block text-sm font-medium text-gray-700">End Date</label>
                    <input type="text" name="end_date" id="end_date" required class="flatpickr-input mt-1" aria-describedby="end_date_error">
                    <p id="end_date_error" class="text-red-500 text-xs mt-1 hidden">End date must be after start date.</p>
                </div>
                <div>
                    <label for="substitute_id" class="block text-sm font-medium text-gray-700">Suggested Substitute (Same Department)</label>
                    <select name="substitute_id" id="substitute_id" required class="mt-1 w-full px-4 py-2 border border-gray-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 transition duration-200" aria-describedby="substitute_error">
                        <option value="" disabled selected>Select a colleague to cover for you</option>
                        <?php foreach ($substitutes as $sub): ?>
                            <option value="<?php echo $sub['id']; ?>"><?php echo htmlspecialchars($sub['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p id="substitute_error" class="text-red-500 text-xs mt-1 hidden">Please select a substitute.</p>
                    <p class="text-gray-500 text-xs mt-1">Availability will be checked during submission.</p>
                </div>
                <div>
                    <label for="reason" class="block text-sm font-medium text-gray-700">Reason for Leave</label>
                    <textarea name="reason" id="reason" required class="mt-1 w-full px-4 py-2 border border-gray-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500 transition duration-200" rows="4" placeholder="e.g., Personal leave, medical reasons" aria-describedby="reason_error"></textarea>
                    <p id="reason_error" class="text-red-500 text-xs mt-1 hidden">Please provide a reason for your leave.</p>
                </div>
                <div class="flex justify-center space-x-4">
                    <button type="submit" id="submitBtn" class="bg-blue-600 text-white px-6 py-2 rounded-lg hover:bg-blue-700 transition duration-300 text-sm font-medium flex items-center">
                        <span id="submitText">Submit Request</span>
                        <svg id="loadingSpinner" class="animate-spin h-5 w-5 ml-2 hidden" fill="none" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                        </svg>
                    </button>
                    <a href="home.php" class="bg-gray-200 text-gray-700 px-6 py-2 rounded-lg hover:bg-gray-300 transition duration-300 text-sm font-medium">Back to Home</a>
                </div>
            </form>
        </div>
    </div>

    <!-- Confirmation Modal -->
    <div id="confirmationModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center hidden" role="dialog" aria-labelledby="modalTitle">
        <div class="bg-white p-6 rounded-lg shadow-xl max-w-md w-full">
            <h3 id="modalTitle" class="text-lg font-semibold text-gray-900 mb-4">Confirm Leave Request</h3>
            <p class="text-gray-600 mb-6">Are you sure you want to submit this leave request? The selected substitute will be notified to accept or reject.</p>
            <div class="flex justify-end space-x-4">
                <button id="cancelModal" class="bg-gray-200 text-gray-700 px-4 py-2 rounded-lg hover:bg-gray-300 transition duration-200">Cancel</button>
                <button id="confirmSubmit" class="bg-blue-600 text-white px-4 py-2 rounded-lg hover:bg-blue-700 transition duration-200">Confirm</button>
            </div>
        </div>
    </div>

    <script>
        // Initialize Flatpickr
        flatpickr("#start_date", {
            dateFormat: "Y-m-d",
            minDate: "today",
            onChange: validateDates
        });
        flatpickr("#end_date", {
            dateFormat: "Y-m-d",
            minDate: "today",
            onChange: validateDates
        });

        // Client-side validation
        function validateDates() {
            const startDate = document.getElementById('start_date').value;
            const endDate = document.getElementById('end_date').value;
            const startDateError = document.getElementById('start_date_error');
            const endDateError = document.getElementById('end_date_error');

            startDateError.classList.add('hidden');
            endDateError.classList.add('hidden');

            if (startDate && endDate && new Date(startDate) > new Date(endDate)) {
                endDateError.textContent = "End date must be after start date.";
                endDateError.classList.remove('hidden');
                return false;
            }
            return true;
        }

        function openConfirmationModal(event) {
            event.preventDefault();
            const leaveType = document.getElementById('leave_type').value;
            const startDate = document.getElementById('start_date').value;
            const endDate = document.getElementById('end_date').value;
            const substituteId = document.getElementById('substitute_id').value;
            const reason = document.getElementById('reason').value.trim();
            const leaveTypeError = document.getElementById('leave_type_error');
            const startDateError = document.getElementById('start_date_error');
            const endDateError = document.getElementById('end_date_error');
            const substituteError = document.getElementById('substitute_error');
            const reasonError = document.getElementById('reason_error');
            const submitBtn = document.getElementById('submitBtn');
            const submitText = document.getElementById('submitText');
            const loadingSpinner = document.getElementById('loadingSpinner');

            leaveTypeError.classList.add('hidden');
            startDateError.classList.add('hidden');
            endDateError.classList.add('hidden');
            substituteError.classList.add('hidden');
            reasonError.classList.add('hidden');

            let isValid = true;

            if (!leaveType) {
                leaveTypeError.classList.remove('hidden');
                isValid = false;
            }
            if (!startDate) {
                startDateError.classList.remove('hidden');
                isValid = false;
            }
            if (!endDate) {
                endDateError.classList.remove('hidden');
                isValid = false;
            }
            if (!substituteId) {
                substituteError.classList.remove('hidden');
                isValid = false;
            }
            if (!reason) {
                reasonError.classList.remove('hidden');
                isValid = false;
            }
            if (!validateDates()) {
                isValid = false;
            }

            if (isValid) {
                document.getElementById('confirmationModal').classList.remove('hidden');
            }
        }

        // Handle modal actions
        document.getElementById('cancelModal').addEventListener('click', () => {
            document.getElementById('confirmationModal').classList.add('hidden');
        });

        document.getElementById('confirmSubmit').addEventListener('click', () => {
            const submitBtn = document.getElementById('submitBtn');
            const submitText = document.getElementById('submitText');
            const loadingSpinner = document.getElementById('loadingSpinner');

            submitBtn.disabled = true;
            submitText.textContent = 'Submitting...';
            loadingSpinner.classList.remove('hidden');
            document.getElementById('confirmationModal').classList.add('hidden');
            document.getElementById('leaveForm').submit();
        });

        // Toggle mobile menu
        document.getElementById('menuToggle').addEventListener('click', () => {
            const navMenu = document.getElementById('navMenu');
            navMenu.classList.toggle('max-h-0');
            navMenu.classList.toggle('max-h-96');
        });

        // Close modal on Escape key
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                document.getElementById('confirmationModal').classList.add('hidden');
            }
        });
    </script>
</body>
</html>