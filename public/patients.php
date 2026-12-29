<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Session;
use App\Core\Validator;
use App\Exceptions\AuthorizationException;
use App\Exceptions\ValidationException;
use App\Models\Doctor;
use App\Models\Patient;

try {
    $user = AccessControl::requirePermission('register_patient');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$doctors = Doctor::allActive();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid CSRF token.');
        header('Location: patients.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? 'create');
    $validator = new Validator();

    try {
        $validator->validate($_POST, [
            'full_name' => 'required|min:2|max:120',
            'dob' => 'required|date|date_past',
            'gender' => 'required|in:Male,Female,Other',
            'address' => 'required|min:3|max:255',
            'phone' => 'required|phone',
            'next_of_kin_name' => 'required|min:2|max:120',
            'next_of_kin_phone' => 'required|phone',
            'primary_doctor_id' => 'required|numeric',
        ]);

        if ($action === 'update') {
            $patientId = (int) ($_POST['patient_id'] ?? 0);
            $stmt = $pdo->prepare(
                'UPDATE patients
                 SET full_name = :name, dob = :dob, gender = :gender, address = :address,
                     phone = :phone, next_of_kin_name = :nok_name, next_of_kin_phone = :nok_phone,
                     primary_doctor_id = :doc_id
                 WHERE id = :id'
            );
            $stmt->execute([
                ':name' => trim((string) $_POST['full_name']),
                ':dob' => trim((string) $_POST['dob']),
                ':gender' => trim((string) $_POST['gender']),
                ':address' => trim((string) $_POST['address']),
                ':phone' => trim((string) $_POST['phone']),
                ':nok_name' => trim((string) $_POST['next_of_kin_name']),
                ':nok_phone' => trim((string) $_POST['next_of_kin_phone']),
                ':doc_id' => (int) $_POST['primary_doctor_id'],
                ':id' => $patientId,
            ]);

            AuditLogger::log('PATIENT_UPDATED', $user->getId(), 'patient', $patientId, 'Updated patient record');
            Session::clearOldInput();
            Session::flash('success', 'Patient details updated.');
            header('Location: patients.php?view=' . $patientId);
            exit;
        }

        $patientNumber = Patient::generatePatientNumber();
        $stmt = $pdo->prepare(
            'INSERT INTO patients
             (patient_number, full_name, dob, gender, address, phone, next_of_kin_name, next_of_kin_phone, primary_doctor_id)
             VALUES (:p_num, :name, :dob, :gender, :address, :phone, :nok_name, :nok_phone, :doc_id)'
        );
        $stmt->execute([
            ':p_num' => $patientNumber,
            ':name' => trim((string) $_POST['full_name']),
            ':dob' => trim((string) $_POST['dob']),
            ':gender' => trim((string) $_POST['gender']),
            ':address' => trim((string) $_POST['address']),
            ':phone' => trim((string) $_POST['phone']),
            ':nok_name' => trim((string) $_POST['next_of_kin_name']),
            ':nok_phone' => trim((string) $_POST['next_of_kin_phone']),
            ':doc_id' => (int) $_POST['primary_doctor_id'],
        ]);

        $newId = (int) $pdo->lastInsertId();
        AuditLogger::log('PATIENT_REGISTERED', $user->getId(), 'patient', $newId, "Issued {$patientNumber}");
        Session::clearOldInput();
        Session::flash('success', "Patient registered successfully. Patient Number: {$patientNumber}");
        header('Location: patients.php?view=' . $newId);
        exit;
    } catch (ValidationException $e) {
        $errors = $e->getErrors();
        Session::setOldInput($_POST);
    }
}

// View / Edit a selected patient
$selectedPatient = null;
if (!empty($_GET['view'])) {
    $viewId = (int) $_GET['view'];
    $stmt = $pdo->prepare(
        'SELECT p.*, d.full_name AS doctor_name
         FROM patients p
         INNER JOIN doctors d ON p.primary_doctor_id = d.id
         WHERE p.id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $viewId]);
    $selectedPatient = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($selectedPatient) {
        AuditLogger::log('PATIENT_VIEWED', $user->getId(), 'patient', $viewId, 'Viewed patient record');
    }
}

// Search & Pagination
$search = trim((string) ($_GET['q'] ?? ''));
$dobFilter = trim((string) ($_GET['dob'] ?? ''));
$allowedPerPage = [10, 25, 50];
$rawPerPage = filter_input(INPUT_GET, 'per_page', FILTER_VALIDATE_INT);
$perPage = ($rawPerPage !== false && $rawPerPage !== null && in_array($rawPerPage, $allowedPerPage, true))
    ? $rawPerPage
    : 10;
$page = max(1, (int) ($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(p.patient_number LIKE :q OR p.full_name LIKE :q)';
    $params[':q'] = '%' . $search . '%';
}
if ($dobFilter !== '') {
    $where[] = 'p.dob = :dob';
    $params[':dob'] = $dobFilter;
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM patients p {$whereSql}");
$countStmt->execute($params);
$totalRows = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));

$listStmt = $pdo->prepare(
    "SELECT p.*, d.full_name AS doctor_name
     FROM patients p
     INNER JOIN doctors d ON p.primary_doctor_id = d.id
     {$whereSql}
     ORDER BY p.id DESC
     LIMIT :limit OFFSET :offset"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$listStmt->execute();
$patients = $listStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Patients';
require_once __DIR__ . '/../views/header.php';
?>
<?php if ($selectedPatient): ?>
<div class="card">
    <h2>Patient Profile: <?= e($selectedPatient['patient_number']) ?></h2>
    <form method="post" action="patients.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="patient_id" value="<?= e($selectedPatient['id']) ?>">

        <div class="form-group">
            <label>Full Name</label>
            <input type="text" name="full_name" required value="<?= e($selectedPatient['full_name']) ?>">
            <?php if (!empty($errors) && (string) ($_POST['action'] ?? '') === 'update' && isset($errors['full_name'])): ?><span class="error-text"><?= e($errors['full_name']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label>Date of Birth</label>
            <input type="date" name="dob" required value="<?= e($selectedPatient['dob']) ?>">
            <?php if (!empty($errors) && (string) ($_POST['action'] ?? '') === 'update' && isset($errors['dob'])): ?><span class="error-text"><?= e($errors['dob']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label>Gender</label>
            <select name="gender" required>
                <?php foreach (['Male', 'Female', 'Other'] as $g): ?>
                    <option value="<?= e($g) ?>" <?= $selectedPatient['gender'] === $g ? 'selected' : '' ?>><?= e($g) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (!empty($errors) && (string) ($_POST['action'] ?? '') === 'update' && isset($errors['gender'])): ?><span class="error-text"><?= e($errors['gender']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label>Address</label>
            <input type="text" name="address" required value="<?= e($selectedPatient['address']) ?>">
            <?php if (!empty($errors) && (string) ($_POST['action'] ?? '') === 'update' && isset($errors['address'])): ?><span class="error-text"><?= e($errors['address']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label>Telephone</label>
            <input type="text" name="phone" required value="<?= e($selectedPatient['phone']) ?>">
            <?php if (!empty($errors) && (string) ($_POST['action'] ?? '') === 'update' && isset($errors['phone'])): ?><span class="error-text"><?= e($errors['phone']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label>Next of Kin Name</label>
            <input type="text" name="next_of_kin_name" required value="<?= e($selectedPatient['next_of_kin_name']) ?>">
            <?php if (!empty($errors) && (string) ($_POST['action'] ?? '') === 'update' && isset($errors['next_of_kin_name'])): ?><span class="error-text"><?= e($errors['next_of_kin_name']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label>Next of Kin Phone</label>
            <input type="text" name="next_of_kin_phone" required value="<?= e($selectedPatient['next_of_kin_phone']) ?>">
            <?php if (!empty($errors) && (string) ($_POST['action'] ?? '') === 'update' && isset($errors['next_of_kin_phone'])): ?><span class="error-text"><?= e($errors['next_of_kin_phone']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label>Primary Doctor</label>
            <select name="primary_doctor_id" required>
                <?php foreach ($doctors as $doc): ?>
                    <option value="<?= e($doc->getId()) ?>" <?= (int) $selectedPatient['primary_doctor_id'] === $doc->getId() ? 'selected' : '' ?>>
                        <?= e($doc->getFullName()) ?> (<?= e($doc->getDoctorNumber()) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (!empty($errors) && (string) ($_POST['action'] ?? '') === 'update' && isset($errors['primary_doctor_id'])): ?><span class="error-text"><?= e($errors['primary_doctor_id']) ?></span><?php endif; ?>
        </div>
        <button type="submit">Update Patient</button>
        <a class="btn" href="patients.php" style="background:#64748b;">Close Profile</a>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <h2>Register New Patient</h2>
    <form method="post" action="patients.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
        <input type="hidden" name="action" value="create">

        <div class="form-group">
            <label for="full_name">Full Name</label>
            <input type="text" id="full_name" name="full_name" required value="<?= e(Session::old('full_name')) ?>">
            <?php if (isset($errors['full_name'])): ?><span class="error-text"><?= e($errors['full_name']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label for="dob">Date of Birth</label>
            <input type="date" id="dob" name="dob" required value="<?= e(Session::old('dob')) ?>">
            <?php if (isset($errors['dob'])): ?><span class="error-text"><?= e($errors['dob']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label for="gender">Gender</label>
            <select id="gender" name="gender" required>
                <option value="">-- Select --</option>
                <?php foreach (['Male', 'Female', 'Other'] as $g): ?>
                    <option value="<?= e($g) ?>" <?= Session::old('gender') === $g ? 'selected' : '' ?>><?= e($g) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errors['gender'])): ?><span class="error-text"><?= e($errors['gender']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label for="address">Residential Address</label>
            <input type="text" id="address" name="address" required value="<?= e(Session::old('address')) ?>">
            <?php if (isset($errors['address'])): ?><span class="error-text"><?= e($errors['address']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label for="phone">Telephone Number</label>
            <input type="text" id="phone" name="phone" required value="<?= e(Session::old('phone')) ?>">
            <?php if (isset($errors['phone'])): ?><span class="error-text"><?= e($errors['phone']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label for="next_of_kin_name">Next of Kin Full Name</label>
            <input type="text" id="next_of_kin_name" name="next_of_kin_name" required value="<?= e(Session::old('next_of_kin_name')) ?>">
            <?php if (isset($errors['next_of_kin_name'])): ?><span class="error-text"><?= e($errors['next_of_kin_name']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label for="next_of_kin_phone">Next of Kin Telephone</label>
            <input type="text" id="next_of_kin_phone" name="next_of_kin_phone" required value="<?= e(Session::old('next_of_kin_phone')) ?>">
            <?php if (isset($errors['next_of_kin_phone'])): ?><span class="error-text"><?= e($errors['next_of_kin_phone']) ?></span><?php endif; ?>
        </div>
        <div class="form-group">
            <label for="primary_doctor_id">Assigned Primary Doctor</label>
            <select id="primary_doctor_id" name="primary_doctor_id" required>
                <option value="">-- Select Doctor --</option>
                <?php foreach ($doctors as $doc): ?>
                    <option value="<?= e($doc->getId()) ?>" <?= Session::old('primary_doctor_id') === (string) $doc->getId() ? 'selected' : '' ?>>
                        <?= e($doc->getFullName()) ?> (<?= e($doc->getDoctorNumber()) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errors['primary_doctor_id'])): ?><span class="error-text"><?= e($errors['primary_doctor_id']) ?></span><?php endif; ?>
        </div>

        <button type="submit">Register Patient</button>
    </form>
</div>

<div class="card">
    <h2>Search Registered Patients (<?= e($totalRows) ?>)</h2>
    <form method="get" action="patients.php" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:14px;">
        <input type="text" name="q" placeholder="Patient Number or Name" value="<?= e($search) ?>" style="width:220px;">
        <input type="date" name="dob" value="<?= e($dobFilter) ?>" style="width:170px;">
        <select name="per_page" style="width:110px;">
            <?php foreach ($allowedPerPage as $size): ?>
                <option value="<?= $size ?>" <?= $perPage === $size ? 'selected' : '' ?>><?= $size ?> / page</option>
            <?php endforeach; ?>
        </select>
        <button type="submit">Search</button>
        <a class="btn" href="patients.php" style="background:#64748b;">Reset</a>
    </form>

    <table>
        <thead>
            <tr>
                <th>Patient #</th>
                <th>Full Name</th>
                <th>DOB</th>
                <th>Gender</th>
                <th>Phone</th>
                <th>Primary Doctor</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($patients as $p): ?>
                <tr>
                    <td><?= e($p['patient_number']) ?></td>
                    <td><?= e($p['full_name']) ?></td>
                    <td><?= e($p['dob']) ?></td>
                    <td><?= e($p['gender']) ?></td>
                    <td><?= e($p['phone']) ?></td>
                    <td><?= e($p['doctor_name']) ?></td>
                    <td><a class="btn" href="patients.php?view=<?= e($p['id']) ?>">View / Edit</a></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div style="margin-top: 14px;">
        <?php if ($page > 1): ?>
            <a class="btn" href="?q=<?= urlencode($search) ?>&dob=<?= urlencode($dobFilter) ?>&per_page=<?= $perPage ?>&page=<?= $page - 1 ?>">Previous</a>
        <?php endif; ?>
        <span style="margin: 0 10px;">Page <?= e($page) ?> of <?= e($totalPages) ?></span>
        <?php if ($page < $totalPages): ?>
            <a class="btn" href="?q=<?= urlencode($search) ?>&dob=<?= urlencode($dobFilter) ?>&per_page=<?= $perPage ?>&page=<?= $page + 1 ?>">Next</a>
        <?php endif; ?>
    </div>
</div>
<?php
Session::clearOldInput();
require_once __DIR__ . '/../views/footer.php';