<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Returns label and Bootstrap badge style for invoice payment_status.
 *
 * @return array{label: string, badge: string}
 */
function invoice_status_meta(string $status): array
{
    return match ($status) {
        'paid'    => ['label' => 'Paid', 'badge' => 'status-paid'],
        'partial' => ['label' => 'Partial', 'badge' => 'status-partial'],
        'unpaid'  => ['label' => 'Unpaid', 'badge' => 'status-unpaid'],
        'void'    => ['label' => 'Void', 'badge' => 'status-void'],
        default   => ['label' => ucfirst($status), 'badge' => 'neutral'],
    };
}

/**
 * Returns human-friendly payment method label.
 */
function payment_method_label(?string $method): string
{
    if ($method === null || $method === '') {
        return '-';
    }

    return match ($method) {
        'cash'          => 'Cash',
        'upi'           => 'UPI',
        'card'          => 'Card',
        'bank_transfer' => 'Bank Transfer',
        'insurance'     => 'Insurance',
        'other'         => 'Other',
        default         => ucfirst(str_replace('_', ' ', $method)),
    };
}

/**
 * Returns human-friendly invoice line item type label.
 */
function invoice_item_type_label(string $type): string
{
    return match ($type) {
        'consultation' => 'Consultation Fee',
        'follow_up'    => 'Follow-up Fee',
        'procedure'    => 'Procedure',
        'lab'          => 'Lab / Diagnostics',
        'medication'   => 'Medication',
        default        => 'Other Service',
    };
}

/**
 * Generates a unique invoice number (INV-YYYYMMDD-NNNN).
 */
function generate_invoice_number(PDO $pdo): string
{
    $date = date('Ymd');
    $seq  = ((int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM invoices')->fetchColumn()) + 1;

    for ($i = 0; $i < 25; $i++) {
        $candidate = sprintf('INV-%s-%04d', $date, $seq + $i);
        $chk       = $pdo->prepare('SELECT COUNT(*) FROM invoices WHERE invoice_number = ?');
        $chk->execute([$candidate]);
        if ((int) $chk->fetchColumn() === 0) {
            return $candidate;
        }
    }

    return sprintf('INV-%s-%s', $date, strtoupper(bin2hex(random_bytes(3))));
}

/**
 * Generates a unique payment receipt number (RCP-YYYYMMDD-NNNN).
 */
function generate_receipt_number(PDO $pdo): string
{
    $date = date('Ymd');
    $seq  = ((int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM invoice_payments')->fetchColumn()) + 1;

    for ($i = 0; $i < 25; $i++) {
        $candidate = sprintf('RCP-%s-%04d', $date, $seq + $i);
        $chk       = $pdo->prepare('SELECT COUNT(*) FROM invoice_payments WHERE receipt_number = ?');
        $chk->execute([$candidate]);
        if ((int) $chk->fetchColumn() === 0) {
            return $candidate;
        }
    }

    return sprintf('RCP-%s-%s', $date, strtoupper(bin2hex(random_bytes(3))));
}

/**
 * Creates a patient invoice with line items and optional initial payment inside a transaction.
 *
 * @return array{ok: bool, id?: int, invoice_number?: string, payment_id?: int, receipt_number?: string, error?: string}
 */
function create_invoice(PDO $pdo, array $data, int $actorUserId): array
{
    $patientId      = (int) ($data['patient_id'] ?? 0);
    $appointmentId  = !empty($data['appointment_id']) ? (int) $data['appointment_id'] : null;
    $doctorId       = !empty($data['doctor_id']) ? (int) $data['doctor_id'] : null;
    $consultationId = !empty($data['consultation_id']) ? (int) $data['consultation_id'] : null;
    $discountRaw    = (string) ($data['discount_amount'] ?? '0');
    $taxRaw         = (string) ($data['tax_amount'] ?? '0');
    $notes          = trim((string) ($data['notes'] ?? ''));

    $itemsInput = $data['items'] ?? [];
    if (!is_array($itemsInput) || empty($itemsInput)) {
        return ['ok' => false, 'error' => 'Please add at least one invoice line item.'];
    }

    if ($patientId <= 0) {
        return ['ok' => false, 'error' => 'Please select a registered patient.'];
    }

    $patStmt = $pdo->prepare('SELECT id, first_name, last_name, patient_code FROM patients WHERE id = ? LIMIT 1');
    $patStmt->execute([$patientId]);
    $patient = $patStmt->fetch();
    if (!$patient) {
        return ['ok' => false, 'error' => 'Selected patient does not exist.'];
    }

    if ($appointmentId !== null) {
        $apptStmt = $pdo->prepare('SELECT id, patient_id, doctor_id FROM appointments WHERE id = ? LIMIT 1');
        $apptStmt->execute([$appointmentId]);
        $apptRow = $apptStmt->fetch();
        if (!$apptRow) {
            return ['ok' => false, 'error' => 'Linked appointment does not exist.'];
        }
        if ((int) $apptRow['patient_id'] !== $patientId) {
            return ['ok' => false, 'error' => 'Selected appointment does not belong to the chosen patient.'];
        }
        if ($doctorId === null) {
            $doctorId = (int) $apptRow['doctor_id'];
        }
    }

    if ($doctorId !== null) {
        $docChk = $pdo->prepare('SELECT id FROM doctors WHERE id = ? LIMIT 1');
        $docChk->execute([$doctorId]);
        if (!$docChk->fetchColumn()) {
            return ['ok' => false, 'error' => 'Selected doctor profile does not exist.'];
        }
    }

    if ($consultationId !== null) {
        $conChk = $pdo->prepare('SELECT id, patient_id FROM consultations WHERE id = ? LIMIT 1');
        $conChk->execute([$consultationId]);
        $conRow = $conChk->fetch();
        if (!$conRow) {
            return ['ok' => false, 'error' => 'Linked consultation record does not exist.'];
        }
        if ((int) $conRow['patient_id'] !== $patientId) {
            return ['ok' => false, 'error' => 'Linked consultation does not belong to the chosen patient.'];
        }
    }

    if (!is_numeric($discountRaw) || (float) $discountRaw < 0) {
        return ['ok' => false, 'error' => 'Discount amount must be a valid non-negative number.'];
    }
    if (!is_numeric($taxRaw) || (float) $taxRaw < 0) {
        return ['ok' => false, 'error' => 'Tax amount must be a valid non-negative number.'];
    }

    $cleanItems = [];
    $subtotal   = 0.0;
    $allowedTypes = ['consultation', 'follow_up', 'procedure', 'lab', 'medication', 'other'];

    foreach ($itemsInput as $rawItem) {
        if (!is_array($rawItem)) {
            continue;
        }
        $desc      = trim((string) ($rawItem['description'] ?? ''));
        $type      = trim((string) ($rawItem['item_type'] ?? 'other'));
        $qty       = (int) ($rawItem['quantity'] ?? 1);
        $unitRaw   = (string) ($rawItem['unit_price'] ?? '0');

        if ($desc === '') {
            continue;
        }
        if (!in_array($type, $allowedTypes, true)) {
            $type = 'other';
        }
        if ($qty <= 0 || $qty > 1000) {
            return ['ok' => false, 'error' => 'Item quantity must be between 1 and 1000.'];
        }
        if (!is_numeric($unitRaw) || (float) $unitRaw < 0) {
            return ['ok' => false, 'error' => 'Item unit price must be a non-negative number.'];
        }

        $unitPrice = round((float) $unitRaw, 2);
        $lineTotal = round($qty * $unitPrice, 2);
        $subtotal  = round($subtotal + $lineTotal, 2);

        $cleanItems[] = [
            'item_type'   => $type,
            'description' => substr($desc, 0, 200),
            'quantity'    => $qty,
            'unit_price'  => $unitPrice,
            'line_total'  => $lineTotal,
        ];
    }

    if (empty($cleanItems)) {
        return ['ok' => false, 'error' => 'Please enter at least one valid line item with a description.'];
    }

    $discount = round((float) $discountRaw, 2);
    $tax      = round((float) $taxRaw, 2);

    if ($discount > $subtotal) {
        return ['ok' => false, 'error' => 'Discount cannot exceed the invoice subtotal.'];
    }

    $totalAmount = round(($subtotal - $discount) + $tax, 2);
    if ($totalAmount <= 0) {
        return ['ok' => false, 'error' => 'Total invoice amount must be greater than zero.'];
    }

    // Optional initial payment validation
    $initialPayRaw = trim((string) ($data['initial_payment_amount'] ?? '0'));
    if ($initialPayRaw !== '' && !is_numeric($initialPayRaw)) {
        return ['ok' => false, 'error' => 'Initial payment amount must be a valid numeric value.'];
    }
    $initialPayAmount = $initialPayRaw !== '' ? round((float) $initialPayRaw, 2) : 0.0;
    $payMethod        = trim((string) ($data['payment_method'] ?? 'cash'));
    $upiRef           = trim((string) ($data['upi_reference'] ?? ''));
    $idempotencyKey   = trim((string) ($data['idempotency_key'] ?? ''));

    if ($initialPayAmount < 0 || $initialPayAmount > $totalAmount) {
        return ['ok' => false, 'error' => 'Initial payment amount must be between 0 and the total invoice amount.'];
    }
    if ($initialPayAmount > 0) {
        if (!in_array($payMethod, ['cash', 'upi', 'card', 'bank_transfer', 'insurance', 'other'], true)) {
            return ['ok' => false, 'error' => 'Invalid payment method selected.'];
        }
        if ($payMethod === 'upi') {
            if (!preg_match('/^[A-Za-z0-9._-]{6,64}$/', $upiRef)) {
                return ['ok' => false, 'error' => 'A valid UPI reference number (6-64 alphanumeric/._- characters) is required for UPI payments.'];
            }
        } else {
            $upiRef = '';
        }
    }

    try {
        $pdo->beginTransaction();

        if ($appointmentId !== null) {
            $dupAppt = $pdo->prepare(
                "SELECT invoice_number FROM invoices WHERE appointment_id = ? AND payment_status != 'void' LIMIT 1 FOR UPDATE"
            );
            $dupAppt->execute([$appointmentId]);
            if ($existingInv = $dupAppt->fetchColumn()) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => "An active invoice ($existingInv) already exists for this appointment."];
            }
        }

        $invoiceNumber = generate_invoice_number($pdo);

        $insInv = $pdo->prepare(
            'INSERT INTO invoices
             (invoice_number, patient_id, appointment_id, active_appointment_lock, doctor_id, consultation_id, issued_by,
              subtotal, discount_amount, tax_amount, total_amount, paid_amount, payment_status, payment_method, upi_reference, paid_at, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, NULL, NULL, NULL, ?)'
        );
        $insInv->execute([
            $invoiceNumber,
            $patientId,
            $appointmentId,
            $appointmentId,
            $doctorId,
            $consultationId,
            $actorUserId,
            $subtotal,
            $discount,
            $tax,
            $totalAmount,
            'unpaid',
            $notes !== '' ? $notes : null,
        ]);
        $invoiceId = (int) $pdo->lastInsertId();

        $insItem = $pdo->prepare(
            'INSERT INTO invoice_items (invoice_id, item_type, description, quantity, unit_price, line_total)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($cleanItems as $item) {
            $insItem->execute([
                $invoiceId,
                $item['item_type'],
                $item['description'],
                $item['quantity'],
                $item['unit_price'],
                $item['line_total'],
            ]);
        }

        $paymentId     = null;
        $receiptNumber = null;

        if ($initialPayAmount > 0) {
            $payResult = record_invoice_payment_in_tx($pdo, $invoiceId, [
                'amount'          => $initialPayAmount,
                'payment_method'  => $payMethod,
                'upi_reference'   => $upiRef,
                'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                'notes'           => 'Initial payment at invoice creation',
            ], $actorUserId);

            if (!$payResult['ok']) {
                $pdo->rollBack();
                return $payResult;
            }
            $paymentId     = $payResult['payment_id'];
            $receiptNumber = $payResult['receipt_number'];
        }

        $pdo->commit();

        log_audit(
            $actorUserId,
            'invoice_created',
            'invoice',
            $invoiceId,
            sprintf('Issued %s for %s %s (%s) total %s', $invoiceNumber, $patient['first_name'], $patient['last_name'], $patient['patient_code'], format_money($totalAmount))
        );

        $res = ['ok' => true, 'id' => $invoiceId, 'invoice_number' => $invoiceNumber];
        if ($paymentId !== null) {
            $res['payment_id']     = $paymentId;
            $res['receipt_number'] = $receiptNumber;
        }
        return $res;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((string) $e->getCode() === '23000') {
            return ['ok' => false, 'error' => 'Duplicate invoice, appointment billing, or UPI reference prevented.'];
        }
        app_log_error('CREATE_INVOICE', $e);
        return ['ok' => false, 'error' => 'Unable to create invoice due to a database error.'];
    }
}

/**
 * Internal helper that records a payment inside an already-started transaction.
 *
 * @return array{ok: bool, payment_id?: int, receipt_number?: string, payment_status?: string, error?: string}
 */
function record_invoice_payment_in_tx(PDO $pdo, int $invoiceId, array $data, int $actorUserId): array
{
    $amountRaw      = (string) ($data['amount'] ?? '0');
    $method         = trim((string) ($data['payment_method'] ?? 'cash'));
    $upiRef         = trim((string) ($data['upi_reference'] ?? ''));
    $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));
    $notes          = trim((string) ($data['notes'] ?? ''));

    if (!is_numeric($amountRaw) || round((float) $amountRaw, 2) <= 0) {
        return ['ok' => false, 'error' => 'Payment amount must be greater than zero.'];
    }
    $amount = round((float) $amountRaw, 2);

    if (!in_array($method, ['cash', 'upi', 'card', 'bank_transfer', 'insurance', 'other'], true)) {
        return ['ok' => false, 'error' => 'Invalid payment method selected.'];
    }

    if ($method === 'upi') {
        if (!preg_match('/^[A-Za-z0-9._-]{6,64}$/', $upiRef)) {
            return ['ok' => false, 'error' => 'A valid UPI reference number (6-64 alphanumeric/._- characters) is required.'];
        }
    } else {
        $upiRef = '';
    }

    $invStmt = $pdo->prepare('SELECT * FROM invoices WHERE id = ? LIMIT 1 FOR UPDATE');
    $invStmt->execute([$invoiceId]);
    $invoice = $invStmt->fetch();

    if (!$invoice) {
        return ['ok' => false, 'error' => 'Invoice not found.'];
    }
    if ($invoice['payment_status'] === 'void') {
        return ['ok' => false, 'error' => 'Cannot record payment for a voided invoice.'];
    }

    if ($idempotencyKey !== '') {
        $idemStmt = $pdo->prepare('SELECT id FROM invoice_payments WHERE idempotency_key = ? LIMIT 1');
        $idemStmt->execute([$idempotencyKey]);
        if ($idemStmt->fetchColumn()) {
            return ['ok' => false, 'error' => 'Duplicate payment submission prevented (this payment form was already processed).'];
        }
    }

    if ($upiRef !== '') {
        $dupUpi = $pdo->prepare('SELECT receipt_number FROM invoice_payments WHERE upi_reference = ? LIMIT 1');
        $dupUpi->execute([$upiRef]);
        if ($existingRcp = $dupUpi->fetchColumn()) {
            return ['ok' => false, 'error' => "Duplicate UPI reference prevented: '$upiRef' is already recorded on receipt $existingRcp."];
        }
    }

    $total     = round((float) $invoice['total_amount'], 2);
    $paidSoFar = round((float) $invoice['paid_amount'], 2);
    $remaining = round($total - $paidSoFar, 2);

    if ($remaining <= 0 || $invoice['payment_status'] === 'paid') {
        return ['ok' => false, 'error' => 'This invoice is already fully paid. Duplicate payment prevented.'];
    }
    if ($amount > $remaining) {
        return ['ok' => false, 'error' => sprintf('Payment (%s) exceeds remaining balance (%s).', format_money($amount), format_money($remaining))];
    }

    $receiptNumber = generate_receipt_number($pdo);
    $paidAt        = date('Y-m-d H:i:s');

    $insPay = $pdo->prepare(
        'INSERT INTO invoice_payments
         (invoice_id, receipt_number, amount, payment_method, upi_reference, idempotency_key, notes, received_by, paid_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insPay->execute([
        $invoiceId,
        $receiptNumber,
        $amount,
        $method,
        $upiRef !== '' ? $upiRef : null,
        $idempotencyKey !== '' ? substr($idempotencyKey, 0, 64) : null,
        $notes !== '' ? substr($notes, 0, 255) : null,
        $actorUserId,
        $paidAt,
    ]);
    $paymentId = (int) $pdo->lastInsertId();

    $newPaid   = round($paidSoFar + $amount, 2);
    $newStatus = ($newPaid >= $total) ? 'paid' : 'partial';

    $updInv = $pdo->prepare(
        'UPDATE invoices
         SET paid_amount = ?, payment_status = ?, payment_method = ?, upi_reference = COALESCE(?, upi_reference), paid_at = ?
         WHERE id = ?'
    );
    $updInv->execute([
        $newPaid,
        $newStatus,
        $method,
        $upiRef !== '' ? $upiRef : null,
        $paidAt,
        $invoiceId,
    ]);

    log_audit(
        $actorUserId,
        'payment_recorded',
        'invoice',
        $invoiceId,
        sprintf('Recorded %s %s payment (%s) on %s%s -> status %s', format_money($amount), strtoupper($method), $receiptNumber, $invoice['invoice_number'], $upiRef !== '' ? " [UPI: $upiRef]" : '', $newStatus)
    );

    return [
        'ok'             => true,
        'payment_id'     => $paymentId,
        'receipt_number' => $receiptNumber,
        'payment_status' => $newStatus,
    ];
}

/**
 * Records a payment against an existing invoice inside an atomic transaction.
 *
 * @return array{ok: bool, payment_id?: int, receipt_number?: string, payment_status?: string, error?: string}
 */
function record_invoice_payment(PDO $pdo, int $invoiceId, array $data, int $actorUserId): array
{
    try {
        $pdo->beginTransaction();
        $res = record_invoice_payment_in_tx($pdo, $invoiceId, $data, $actorUserId);
        if (!$res['ok']) {
            $pdo->rollBack();
            return $res;
        }
        $pdo->commit();
        return $res;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((string) $e->getCode() === '23000') {
            return ['ok' => false, 'error' => 'Duplicate payment or UPI reference prevented.'];
        }
        app_log_error('RECORD_PAYMENT', $e);
        return ['ok' => false, 'error' => 'Unable to record payment due to a database error.'];
    }
}

/**
 * Voids an unpaid invoice safely and releases its appointment lock.
 *
 * @return array{ok: bool, error?: string}
 */
function void_invoice(PDO $pdo, int $invoiceId, int $actorUserId, string $reason = ''): array
{
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare('SELECT * FROM invoices WHERE id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch();

        if (!$inv) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Invoice not found.'];
        }
        if ($inv['payment_status'] === 'void') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Invoice is already voided.'];
        }
        if ((float) $inv['paid_amount'] > 0) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Cannot void an invoice that already has recorded payments.'];
        }

        $upd = $pdo->prepare(
            "UPDATE invoices SET payment_status = 'void', active_appointment_lock = NULL, notes = CONCAT(COALESCE(notes, ''), ?) WHERE id = ?"
        );
        $voidNote = $reason !== '' ? "\n[Voided: " . $reason . ']' : "\n[Voided]";
        $upd->execute([$voidNote, $invoiceId]);

        $pdo->commit();
        log_audit($actorUserId, 'invoice_voided', 'invoice', $invoiceId, 'Voided ' . $inv['invoice_number']);
        return ['ok' => true];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log_error('VOID_INVOICE', $e);
        return ['ok' => false, 'error' => 'Unable to void invoice due to a database error.'];
    }
}
