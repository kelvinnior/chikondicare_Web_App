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
use App\Models\Payment;

try {
    $user = AccessControl::requirePermission('record_payment');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();

$feeStmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'consultation_fee' LIMIT 1");
$feeStmt->execute();
$defaultFee = (string) ($feeStmt->fetchColumn() ?: '5000.00');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid CSRF token.');
        header('Location: payments.php');
        exit;
    }

    $validator = new Validator();
    try {
        $validator->validate($_POST, [
            'consultation_id' => 'required|numeric',
            'patient_id' => 'required|numeric',
            'amount' => 'required|numeric|between:0,10000000',
            'payment_method' => 'required|in:Cash,Mobile Money,Card',
        ]);

        $consultationId = (int) $_POST['consultation_id'];
        $patientId = (int) $_POST['patient_id'];
        $amount = (float) $_POST['amount'];
        $method = trim((string) $_POST['payment_method']);

        $receiptNumber = Payment::record($consultationId, $patientId, $amount, $method, $user->getId());
        AuditLogger::log('PAYMENT_RECORDED', $user->getId(), 'payment', $receiptNumber, "Consultation #{$consultationId}, Amount: {$amount}");
        Session::flash('success', "Payment recorded. Receipt Number: {$receiptNumber}");
    } catch (ValidationException $e) {
        Session::flash('error', implode(' ', $e->getErrors()));
    } catch (\PDOException $e) {
        Session::flash('error', 'Payment has already been recorded for this consultation.');
    }

    header('Location: payments.php');
    exit;
}

// Completed consultations awaiting payment
$unpaidConsultations = $pdo->query(
    'SELECT c.id AS consultation_id, c.created_at, c.diagnosis, p.id AS patient_id, p.patient_number, p.full_name AS patient_name, d.full_name AS doctor_name
     FROM consultations c
     INNER JOIN patients p ON c.patient_id = p.id
     INNER JOIN doctors d ON c.doctor_id = d.id
     LEFT JOIN payments pay ON pay.consultation_id = c.id
     WHERE pay.id IS NULL
     ORDER BY c.created_at DESC'
)->fetchAll(PDO::FETCH_ASSOC);

// Search, filter & paginate recorded payments
$search = trim((string) ($_GET['q'] ?? ''));
$methodFilter = trim((string) ($_GET['method'] ?? ''));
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
    $where[] = '(pay.receipt_number LIKE :q OR p.patient_number LIKE :q OR p.full_name LIKE :q)';
    $params[':q'] = '%' . $search . '%';
}
if ($methodFilter !== '') {
    $where[] = 'pay.payment_method = :method';
    $params[':method'] = $methodFilter;
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$countStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM payments pay INNER JOIN patients p ON pay.patient_id = p.id {$whereSql}"
);
$countStmt->execute($params);
$totalRows = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));

$payStmt = $pdo->prepare(
    "SELECT pay.*, p.patient_number, p.full_name AS patient_name, u.full_name AS cashier_name
     FROM payments pay
     INNER JOIN patients p ON pay.patient_id = p.id
     INNER JOIN users u ON pay.recorded_by = u.id
     {$whereSql}
     ORDER BY pay.paid_at DESC
     LIMIT :limit OFFSET :offset"
);
foreach ($params as $k => $v) {
    $payStmt->bindValue($k, $v);
}
$payStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$payStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$payStmt->execute();
$payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Payments & Receipts';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>Consultations Awaiting Payment</h2>
    <?php if (empty($unpaidConsultations)): ?>
        <p>All completed consultations have been paid.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Consultation #</th>
                    <th>Patient</th>
                    <th>Doctor</th>
                    <th>Record Payment</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($unpaidConsultations as $uc): ?>
                    <tr>
                        <td>#<?= e($uc['consultation_id']) ?></td>
                        <td><?= e($uc['patient_name']) ?> (<?= e($uc['patient_number']) ?>)</td>
                        <td><?= e($uc['doctor_name']) ?></td>
                        <td>
                            <form method="post" action="payments.php" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                                <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                                <input type="hidden" name="consultation_id" value="<?= e($uc['consultation_id']) ?>">
                                <input type="hidden" name="patient_id" value="<?= e($uc['patient_id']) ?>">
                                <input type="number" step="0.01" min="0" name="amount" value="<?= e($defaultFee) ?>" required style="width:120px;">
                                <select name="payment_method" style="width:140px;">
                                    <option value="Cash">Cash</option>
                                    <option value="Mobile Money">Mobile Money</option>
                                    <option value="Card">Card</option>
                                </select>
                                <button type="submit">Record Payment</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Payment History (<?= e($totalRows) ?>)</h2>
    <form method="get" action="payments.php" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:14px;">
        <input type="text" name="q" placeholder="Receipt #, Patient #, or Name" value="<?= e($search) ?>" style="width:220px;">
        <select name="method" style="width:160px;">
            <option value="">All Methods</option>
            <?php foreach (['Cash', 'Mobile Money', 'Card'] as $m): ?>
                <option value="<?= e($m) ?>" <?= $methodFilter === $m ? 'selected' : '' ?>><?= e($m) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="per_page" style="width:110px;">
            <?php foreach ($allowedPerPage as $size): ?>
                <option value="<?= $size ?>" <?= $perPage === $size ? 'selected' : '' ?>><?= $size ?> / page</option>
            <?php endforeach; ?>
        </select>
        <button type="submit">Search</button>
        <a class="btn" href="payments.php" style="background:#64748b;">Reset</a>
    </form>

    <table>
        <thead>
            <tr>
                <th>Receipt #</th>
                <th>Patient</th>
                <th>Amount (MWK)</th>
                <th>Method</th>
                <th>Paid At</th>
                <th>Receipt PDF</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($payments as $pay): ?>
                <tr>
                    <td><?= e($pay['receipt_number']) ?></td>
                    <td><?= e($pay['patient_name']) ?> (<?= e($pay['patient_number']) ?>)</td>
                    <td><?= e(number_format((float) $pay['amount'], 2)) ?></td>
                    <td><?= e($pay['payment_method']) ?></td>
                    <td><?= e($pay['paid_at']) ?></td>
                    <td><a class="btn" href="report_receipt.php?payment_id=<?= e($pay['id']) ?>" target="_blank">Print Receipt</a></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div style="margin-top:14px;">
        <?php if ($page > 1): ?>
            <a class="btn" href="?q=<?= urlencode($search) ?>&method=<?= urlencode($methodFilter) ?>&per_page=<?= $perPage ?>&page=<?= $page - 1 ?>">Previous</a>
        <?php endif; ?>
        <span style="margin:0 10px;">Page <?= e($page) ?> of <?= e($totalPages) ?></span>
        <?php if ($page < $totalPages): ?>
            <a class="btn" href="?q=<?= urlencode($search) ?>&method=<?= urlencode($methodFilter) ?>&per_page=<?= $perPage ?>&page=<?= $page + 1 ?>">Next</a>
        <?php endif; ?>
    </div>
</div>
<?php
require_once __DIR__ . '/../views/footer.php';