<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Calculates age in whole years from a YYYY-MM-DD date of birth.
 */
function calculate_age(?string $dob): ?int
{
    if ($dob === null || trim($dob) === '') {
        return null;
    }

    try {
        $birthDate = new DateTimeImmutable($dob);
        $today     = new DateTimeImmutable('today');
        if ($birthDate > $today) {
            return null;
        }
        return $birthDate->diff($today)->y;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Formats a MySQL TIME value (HH:MM:SS) into 12-hour readable format.
 */
function format_time_12h(?string $time): string
{
    if ($time === null || trim($time) === '') {
        return '-';
    }

    $dt = DateTimeImmutable::createFromFormat('H:i:s', strlen($time) === 5 ? $time . ':00' : $time);
    return $dt ? $dt->format('h:i A') : $time;
}

/**
 * Maps numeric day_of_week (0=Sunday .. 6=Saturday) to day name.
 */
function weekday_name(int $day): string
{
    $days = [
        0 => 'Sunday',
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
    ];

    return $days[$day] ?? 'Unknown';
}

/**
 * Returns display label and Bootstrap badge style for appointment/queue statuses.
 *
 * @return array{label: string, badge: string}
 */
function appointment_status_meta(string $status): array
{
    return match ($status) {
        'scheduled'                      => ['label' => 'Scheduled', 'badge' => 'status-scheduled'],
        'confirmed'                      => ['label' => 'Confirmed', 'badge' => 'status-confirmed'],
        'arrived'                        => ['label' => 'Arrived', 'badge' => 'status-arrived'],
        'waiting', 'checked_in'          => ['label' => 'Waiting', 'badge' => 'status-waiting'],
        'in_consultation', 'in_progress' => ['label' => 'In Consultation', 'badge' => 'status-in-consultation'],
        'completed'                      => ['label' => 'Completed', 'badge' => 'status-completed'],
        'cancelled'                      => ['label' => 'Cancelled', 'badge' => 'status-cancelled'],
        'no_show'                        => ['label' => 'No-show', 'badge' => 'status-no-show'],
        default                          => ['label' => ucfirst(str_replace('_', ' ', $status)), 'badge' => 'neutral'],
    };
}

/**
 * Returns human-friendly visit type label.
 */
function visit_type_label(string $type): string
{
    return match ($type) {
        'new_visit' => 'New Visit',
        'follow_up' => 'Follow-up',
        'emergency' => 'Emergency',
        'checkup'   => 'Checkup',
        default     => ucfirst(str_replace('_', ' ', $type)),
    };
}

/**
 * Generates a unique patient code (PAT-YYYY-NNNN).
 */
function generate_patient_code(PDO $pdo): string
{
    $year = date('Y');
    $seq  = ((int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM patients')->fetchColumn()) + 1;

    for ($i = 0; $i < 25; $i++) {
        $candidate = sprintf('PAT-%s-%04d', $year, $seq + $i);
        $chk       = $pdo->prepare('SELECT COUNT(*) FROM patients WHERE patient_code = ?');
        $chk->execute([$candidate]);
        if ((int) $chk->fetchColumn() === 0) {
            return $candidate;
        }
    }

    return sprintf('PAT-%s-%s', $year, strtoupper(bin2hex(random_bytes(3))));
}

/**
 * Generates a unique appointment or walk-in reference number.
 */
function generate_appointment_number(PDO $pdo, bool $isWalkIn = false): string
{
    $prefix = $isWalkIn ? 'WLK' : 'APT';
    $date   = date('Ymd');
    $seq    = ((int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM appointments')->fetchColumn()) + 1;

    for ($i = 0; $i < 25; $i++) {
        $candidate = sprintf('%s-%s-%04d', $prefix, $date, $seq + $i);
        $chk       = $pdo->prepare('SELECT COUNT(*) FROM appointments WHERE appointment_number = ?');
        $chk->execute([$candidate]);
        if ((int) $chk->fetchColumn() === 0) {
            return $candidate;
        }
    }

    return sprintf('%s-%s-%s', $prefix, $date, strtoupper(bin2hex(random_bytes(3))));
}

/**
 * Fetches doctors joined with their user account details.
 *
 * @return array<int, array<string, mixed>>
 */
function get_doctors_list(PDO $pdo, bool $onlyActiveAvailable = false): array
{
    $sql = "SELECT d.*, u.full_name, u.username, u.email, u.phone, u.status AS user_status
            FROM doctors d
            INNER JOIN users u ON u.id = d.user_id
            INNER JOIN roles r ON r.id = u.role_id
            WHERE r.slug = 'doctor'";

    if ($onlyActiveAvailable) {
        $sql .= " AND u.status = 'active' AND d.is_available = 1";
    }

    $sql .= ' ORDER BY u.full_name ASC';
    return $pdo->query($sql)->fetchAll();
}

/**
 * Computes time slots for a doctor on a given YYYY-MM-DD date based on weekly schedule & existing bookings.
 *
 * @return array<int, array{time: string, label: string, duration: int, available: bool}>
 */
function get_doctor_available_slots(PDO $pdo, int $doctorId, string $date, ?int $excludeAppointmentId = null): array
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $date);
    if (!$dt || $dt->format('Y-m-d') !== $date) {
        return [];
    }

    $dayOfWeek = (int) $dt->format('w');

    $schedStmt = $pdo->prepare(
        'SELECT start_time, end_time, slot_duration_minutes
         FROM doctor_schedules
         WHERE doctor_id = ? AND day_of_week = ? AND is_active = 1
         ORDER BY start_time ASC'
    );
    $schedStmt->execute([$doctorId, $dayOfWeek]);
    $windows = $schedStmt->fetchAll();

    if (empty($windows)) {
        return [];
    }

    $bookedSql = "SELECT TIME_FORMAT(appointment_time, '%H:%i:%s') AS appt_time
                  FROM appointments
                  WHERE doctor_id = ?
                    AND appointment_date = ?
                    AND is_walk_in = 0
                    AND status NOT IN ('cancelled', 'no_show')";
    $params = [$doctorId, $date];
    if ($excludeAppointmentId !== null) {
        $bookedSql .= ' AND id != ?';
        $params[] = $excludeAppointmentId;
    }

    $bookedStmt = $pdo->prepare($bookedSql);
    $bookedStmt->execute($params);
    $bookedMap = array_flip($bookedStmt->fetchAll(PDO::FETCH_COLUMN));

    $slots = [];
    $seen  = [];

    foreach ($windows as $win) {
        $duration = max(5, min(180, (int) $win['slot_duration_minutes']));
        $cursor   = new DateTimeImmutable($date . ' ' . $win['start_time']);
        $end      = new DateTimeImmutable($date . ' ' . $win['end_time']);

        while ($cursor->modify('+' . $duration . ' minutes') <= $end) {
            $timeKey = $cursor->format('H:i:s');
            if (!isset($seen[$timeKey])) {
                $seen[$timeKey] = true;
                $slots[] = [
                    'time'      => $timeKey,
                    'label'     => $cursor->format('h:i A'),
                    'duration'  => $duration,
                    'available' => !isset($bookedMap[$timeKey]),
                ];
            }
            $cursor = $cursor->modify('+' . $duration . ' minutes');
        }
    }

    return $slots;
}

/**
 * Allocates the next daily sequential token number for a doctor on a date.
 * Must be called inside an active PDO transaction.
 *
 * @return array{token_number: int, token_code: string}
 */
function allocate_doctor_daily_token(PDO $pdo, int $doctorId, string $date): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('allocate_doctor_daily_token requires an active transaction.');
    }

    // Serialize concurrent token generation per doctor
    $lockDoc = $pdo->prepare('SELECT id FROM doctors WHERE id = ? FOR UPDATE');
    $lockDoc->execute([$doctorId]);
    if (!$lockDoc->fetchColumn()) {
        throw new RuntimeException('Doctor profile not found.');
    }

    $maxStmt = $pdo->prepare(
        'SELECT COALESCE(MAX(token_number), 0)
         FROM appointments
         WHERE doctor_id = ? AND appointment_date = ?
         FOR UPDATE'
    );
    $maxStmt->execute([$doctorId, $date]);
    $nextNumber = ((int) $maxStmt->fetchColumn()) + 1;

    return [
        'token_number' => $nextNumber,
        'token_code'   => sprintf('T-%03d', $nextNumber),
    ];
}

/**
 * Books a scheduled appointment atomically while preventing duplicate doctor time-slot bookings.
 *
 * @return array{ok: bool, id?: int, appointment_number?: string, error?: string}
 */
function book_appointment(PDO $pdo, array $data, int $actorUserId): array
{
    $patientId = (int) ($data['patient_id'] ?? 0);
    $doctorId  = (int) ($data['doctor_id'] ?? 0);
    $date      = trim((string) ($data['appointment_date'] ?? ''));
    $timeRaw   = trim((string) ($data['appointment_time'] ?? ''));
    $visitType = trim((string) ($data['visit_type'] ?? 'new_visit'));
    $status    = trim((string) ($data['status'] ?? 'scheduled'));
    $reason    = trim((string) ($data['reason'] ?? ''));
    $notes     = trim((string) ($data['notes'] ?? ''));

    if ($patientId <= 0 || $doctorId <= 0) {
        return ['ok' => false, 'error' => 'Please select both a registered patient and a doctor.'];
    }

    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $date);
    if (!$dt || $dt->format('Y-m-d') !== $date) {
        return ['ok' => false, 'error' => 'Please enter a valid appointment date.'];
    }
    if ($dt < new DateTimeImmutable('today')) {
        return ['ok' => false, 'error' => 'Appointment date cannot be in the past.'];
    }

    $timeNorm = strlen($timeRaw) === 5 ? $timeRaw . ':00' : $timeRaw;
    $tObj     = DateTimeImmutable::createFromFormat('H:i:s', $timeNorm);
    if (!$tObj || $tObj->format('H:i:s') !== $timeNorm) {
        return ['ok' => false, 'error' => 'Please select a valid appointment time slot.'];
    }

    if (!in_array($visitType, ['new_visit', 'follow_up', 'emergency', 'checkup'], true)) {
        $visitType = 'new_visit';
    }
    if (!in_array($status, ['scheduled', 'confirmed'], true)) {
        $status = 'scheduled';
    }

    // Verify patient exists
    $patCheck = $pdo->prepare('SELECT id, first_name, last_name FROM patients WHERE id = ? LIMIT 1');
    $patCheck->execute([$patientId]);
    $patientRow = $patCheck->fetch();
    if (!$patientRow) {
        return ['ok' => false, 'error' => 'Selected patient does not exist.'];
    }

    // Verify doctor is active & enabled
    $docCheck = $pdo->prepare(
        "SELECT d.id, u.full_name
         FROM doctors d
         INNER JOIN users u ON u.id = d.user_id
         WHERE d.id = ? AND u.status = 'active' AND d.is_available = 1
         LIMIT 1"
    );
    $docCheck->execute([$doctorId]);
    $docRow = $docCheck->fetch();
    if (!$docRow) {
        return ['ok' => false, 'error' => 'Selected doctor is unavailable or disabled.'];
    }

    // Verify slot belongs to doctor's active schedule for that weekday
    $slots = get_doctor_available_slots($pdo, $doctorId, $date);
    $matchedSlot = null;
    foreach ($slots as $slot) {
        if ($slot['time'] === $timeNorm) {
            $matchedSlot = $slot;
            break;
        }
    }
    if ($matchedSlot === null) {
        return ['ok' => false, 'error' => 'Selected time slot is not within the doctor\'s active schedule for that day.'];
    }
    if (!$matchedSlot['available']) {
        return ['ok' => false, 'error' => 'That time slot is already booked for this doctor.'];
    }

    $slotLock = $date . '_' . $timeNorm;

    try {
        $pdo->beginTransaction();

        // Row-level conflict guard inside transaction
        $conflictStmt = $pdo->prepare(
            "SELECT id FROM appointments
             WHERE doctor_id = ? AND appointment_date = ? AND appointment_time = ?
               AND is_walk_in = 0 AND status NOT IN ('cancelled', 'no_show')
             LIMIT 1 FOR UPDATE"
        );
        $conflictStmt->execute([$doctorId, $date, $timeNorm]);
        if ($conflictStmt->fetchColumn()) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That time slot is already booked for this doctor.'];
        }

        $apptNumber = generate_appointment_number($pdo, false);
        $insStmt    = $pdo->prepare(
            'INSERT INTO appointments
             (appointment_number, patient_id, doctor_id, scheduled_by, appointment_date, appointment_time, slot_lock, duration_minutes, visit_type, is_walk_in, status, reason, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)'
        );
        $insStmt->execute([
            $apptNumber,
            $patientId,
            $doctorId,
            $actorUserId,
            $date,
            $timeNorm,
            $slotLock,
            $matchedSlot['duration'],
            $visitType,
            $status,
            $reason !== '' ? $reason : null,
            $notes !== '' ? $notes : null,
        ]);

        $newId = (int) $pdo->lastInsertId();
        $pdo->commit();

        log_audit(
            $actorUserId,
            'appointment_booked',
            'appointment',
            $newId,
            sprintf('Booked %s for %s %s with %s on %s %s', $apptNumber, $patientRow['first_name'], $patientRow['last_name'], $docRow['full_name'], $date, $timeNorm)
        );

        return ['ok' => true, 'id' => $newId, 'appointment_number' => $apptNumber];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((string) $e->getCode() === '23000') {
            return ['ok' => false, 'error' => 'That time slot is already booked for this doctor.'];
        }
        app_log_error('BOOK_APPOINTMENT', $e);
        return ['ok' => false, 'error' => 'Unable to book appointment due to a database error.'];
    }
}

/**
 * Registers a walk-in visit with a unique daily sequential token per doctor.
 *
 * @return array{ok: bool, id?: int, appointment_number?: string, token_code?: string, error?: string}
 */
function register_walkin(PDO $pdo, array $data, int $actorUserId): array
{
    $patientId = (int) ($data['patient_id'] ?? 0);
    $doctorId  = (int) ($data['doctor_id'] ?? 0);
    $visitType = trim((string) ($data['visit_type'] ?? 'new_visit'));
    $status    = trim((string) ($data['status'] ?? 'waiting'));
    $reason    = trim((string) ($data['reason'] ?? ''));
    $notes     = trim((string) ($data['notes'] ?? ''));
    $date      = trim((string) ($data['appointment_date'] ?? date('Y-m-d')));

    if ($patientId <= 0 || $doctorId <= 0) {
        return ['ok' => false, 'error' => 'Patient and Doctor are required for walk-in registration.'];
    }

    if (!in_array($visitType, ['new_visit', 'follow_up', 'emergency', 'checkup'], true)) {
        $visitType = 'new_visit';
    }
    if (!in_array($status, ['arrived', 'waiting'], true)) {
        $status = 'waiting';
    }

    $patCheck = $pdo->prepare('SELECT id, first_name, last_name FROM patients WHERE id = ? LIMIT 1');
    $patCheck->execute([$patientId]);
    $patientRow = $patCheck->fetch();
    if (!$patientRow) {
        return ['ok' => false, 'error' => 'Selected patient does not exist.'];
    }

    $docCheck = $pdo->prepare(
        "SELECT d.id, u.full_name
         FROM doctors d
         INNER JOIN users u ON u.id = d.user_id
         WHERE d.id = ? AND u.status = 'active' AND d.is_available = 1
         LIMIT 1"
    );
    $docCheck->execute([$doctorId]);
    $docRow = $docCheck->fetch();
    if (!$docRow) {
        return ['ok' => false, 'error' => 'Selected doctor is unavailable or disabled.'];
    }

    try {
        $pdo->beginTransaction();

        $token      = allocate_doctor_daily_token($pdo, $doctorId, $date);
        $apptNumber = generate_appointment_number($pdo, true);
        $nowTime    = date('H:i:s');

        $insStmt = $pdo->prepare(
            'INSERT INTO appointments
             (appointment_number, patient_id, doctor_id, scheduled_by, appointment_date, appointment_time, slot_lock, duration_minutes, visit_type, is_walk_in, token_number, token_code, status, reason, notes, arrived_at)
             VALUES (?, ?, ?, ?, ?, ?, NULL, 20, ?, 1, ?, ?, ?, ?, ?, NOW())'
        );
        $insStmt->execute([
            $apptNumber,
            $patientId,
            $doctorId,
            $actorUserId,
            $date,
            $nowTime,
            $visitType,
            $token['token_number'],
            $token['token_code'],
            $status,
            $reason !== '' ? $reason : null,
            $notes !== '' ? $notes : null,
        ]);

        $newId = (int) $pdo->lastInsertId();
        $pdo->commit();

        log_audit(
            $actorUserId,
            'walkin_registered',
            'appointment',
            $newId,
            sprintf('Walk-in %s (%s) for %s %s assigned to %s', $apptNumber, $token['token_code'], $patientRow['first_name'], $patientRow['last_name'], $docRow['full_name'])
        );

        return [
            'ok'                 => true,
            'id'                 => $newId,
            'appointment_number' => $apptNumber,
            'token_number'       => $token['token_number'],
            'token_code'         => $token['token_code'],
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log_error('REGISTER_WALKIN', $e);
        return ['ok' => false, 'error' => 'Could not register walk-in due to a database error.'];
    }
}

/**
 * Transitions an appointment or queue visit status safely, allocating a daily token on arrival if needed.
 *
 * @return array{ok: bool, error?: string, token_code?: ?string}
 */
function update_appointment_status(
    PDO $pdo,
    int $appointmentId,
    string $newStatus,
    int $actorUserId,
    ?int $restrictDoctorId = null
): array {
    $allowed = ['scheduled', 'confirmed', 'arrived', 'waiting', 'in_consultation', 'completed', 'cancelled', 'no_show'];
    if (!in_array($newStatus, $allowed, true)) {
        return ['ok' => false, 'error' => 'Invalid status selected.'];
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare('SELECT * FROM appointments WHERE id = ? FOR UPDATE');
        $stmt->execute([$appointmentId]);
        $appt = $stmt->fetch();

        if (!$appt) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Appointment record not found.'];
        }

        if ($restrictDoctorId !== null && (int) $appt['doctor_id'] !== $restrictDoctorId) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Unauthorized: you may only update your own appointments.'];
        }

        $tokenNumber = $appt['token_number'] !== null ? (int) $appt['token_number'] : null;
        $tokenCode   = $appt['token_code'];
        $slotLock    = $appt['slot_lock'];

        // Assign sequential daily token upon arrival/queue entry if not already assigned
        if ($tokenNumber === null && in_array($newStatus, ['arrived', 'waiting', 'in_consultation'], true)) {
            $token       = allocate_doctor_daily_token($pdo, (int) $appt['doctor_id'], $appt['appointment_date']);
            $tokenNumber = $token['token_number'];
            $tokenCode   = $token['token_code'];
        }

        // Release booked calendar slot if cancelled or no-show; re-lock if returning to active scheduled status
        if (in_array($newStatus, ['cancelled', 'no_show'], true)) {
            $slotLock = null;
        } elseif ((int) $appt['is_walk_in'] === 0 && $slotLock === null) {
            $slotLock = $appt['appointment_date'] . '_' . $appt['appointment_time'];
        }

        $arrivedAt  = $appt['arrived_at'];
        $startedAt  = $appt['consultation_started_at'];
        $completedAt = $appt['completed_at'];
        $nowStr     = date('Y-m-d H:i:s');

        if (in_array($newStatus, ['arrived', 'waiting'], true) && $arrivedAt === null) {
            $arrivedAt = $nowStr;
        }
        if ($newStatus === 'in_consultation') {
            if ($arrivedAt === null) {
                $arrivedAt = $nowStr;
            }
            if ($startedAt === null) {
                $startedAt = $nowStr;
            }
        }
        if ($newStatus === 'completed' && $completedAt === null) {
            $completedAt = $nowStr;
        }

        $upd = $pdo->prepare(
            'UPDATE appointments
             SET status = ?, token_number = ?, token_code = ?, slot_lock = ?,
                 arrived_at = ?, consultation_started_at = ?, completed_at = ?
             WHERE id = ?'
        );
        $upd->execute([
            $newStatus,
            $tokenNumber,
            $tokenCode,
            $slotLock,
            $arrivedAt,
            $startedAt,
            $completedAt,
            $appointmentId,
        ]);

        $pdo->commit();

        log_audit(
            $actorUserId,
            'appointment_status_changed',
            'appointment',
            $appointmentId,
            sprintf('%s status changed from %s to %s%s', $appt['appointment_number'], $appt['status'], $newStatus, $tokenCode ? " ($tokenCode)" : '')
        );

        return ['ok' => true, 'token_code' => $tokenCode];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((string) $e->getCode() === '23000') {
            return ['ok' => false, 'error' => 'Cannot reactivate slot: another active appointment already occupies that time slot.'];
        }
        app_log_error('UPDATE_APPT_STATUS', $e);
        return ['ok' => false, 'error' => 'Unable to update status due to a database error.'];
    }
}
