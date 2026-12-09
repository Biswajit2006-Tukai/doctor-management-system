<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser   = require_role([ROLE_DOCTOR]);
$pdo           = get_db();
$doctorProfile = get_doctor_profile_by_user($pdo, (int) $currentUser['id']);

if (!$doctorProfile) {
    set_flash('warning', 'Your Doctor profile has not been linked yet. Contact the System Admin.');
    redirect('dashboards/doctor.php');
}

$ownDoctorId     = (int) $doctorProfile['id'];
$foodOptions     = food_instruction_options();
$durationUnits   = duration_unit_options();
$quantityPresets = quantity_quick_presets();
$quantityUnits   = quantity_unit_options();
$errors          = [];

$editId   = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$formData = [
    'template_id'          => 0,
    'medicine_name'        => '',
    'strength'             => '',
    'dosage'               => '',
    'frequency'            => '',
    'duration'             => '',
    'duration_value'       => '',
    'duration_unit'        => 'days',
    'quantity'             => '',
    'quantity_value'       => '',
    'quantity_unit'        => 'tablets',
    'food_instruction'     => 'after_food',
    'special_instructions' => '',
];

if ($editId > 0) {
    $editRow = get_doctor_medicine_template($pdo, $ownDoctorId, $editId);
    if (!$editRow) {
        log_audit((int) $currentUser['id'], 'access_denied', 'doctor_medicine_library', $editId, 'Doctor attempted to edit missing or another doctor medicine template');
        set_flash('warning', 'Medicine template not found in your personal library.');
        redirect('modules/prescriptions/library.php');
    }
    $formData = [
        'template_id'          => (int) $editRow['id'],
        'medicine_name'        => $editRow['medicine_name'],
        'strength'             => $editRow['strength'],
        'dosage'               => $editRow['dosage'],
        'frequency'            => $editRow['frequency'],
        'duration'             => $editRow['duration'],
        'duration_value'       => $editRow['duration_value'] !== null ? (string) $editRow['duration_value'] : '',
        'duration_unit'        => $editRow['duration_unit'],
        'quantity'             => $editRow['quantity'],
        'quantity_value'       => $editRow['quantity_value'] !== null ? (string) $editRow['quantity_value'] : '',
        'quantity_unit'        => $editRow['quantity_unit'],
        'food_instruction'     => $editRow['food_instruction'],
        'special_instructions' => $editRow['special_instructions'],
    ];
}

if (is_post()) {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'delete_template') {
        $delId = (int) ($_POST['template_id'] ?? 0);
        $res   = delete_doctor_medicine_template($pdo, $ownDoctorId, $delId, (int) $currentUser['id']);
        if ($res['ok']) {
            set_flash('success', 'Medicine template removed from your library. Existing prescriptions remain unchanged.');
        } else {
            set_flash('danger', $res['error'] ?? 'Unable to delete medicine template.');
        }
        redirect('modules/prescriptions/library.php');
    }

    if ($action === 'save_template') {
        $res = save_doctor_medicine_template($pdo, $_POST, $ownDoctorId, (int) $currentUser['id']);
        if ($res['ok']) {
            $tpl  = $res['template'] ?? [];
            $name = (string) ($tpl['medicine_name'] ?? 'Medicine');
            $str  = (string) ($tpl['strength'] ?? '');
            $verb = !empty($res['updated']) ? 'updated' : 'saved to your library';
            set_flash('success', sprintf('"%s%s" %s successfully.', $name, $str !== '' ? ' (' . $str . ')' : '', $verb));
            redirect('modules/prescriptions/library.php');
        }

        $errors[] = $res['error'] ?? 'Unable to save medicine template.';
        $formData = [
            'template_id'          => (int) ($_POST['template_id'] ?? 0),
            'medicine_name'        => trim((string) ($_POST['medicine_name'] ?? '')),
            'strength'             => trim((string) ($_POST['strength'] ?? '')),
            'dosage'               => trim((string) ($_POST['dosage'] ?? '')),
            'frequency'            => trim((string) ($_POST['frequency'] ?? '')),
            'duration'             => trim((string) ($_POST['duration'] ?? '')),
            'duration_value'       => trim((string) ($_POST['duration_value'] ?? '')),
            'duration_unit'        => normalize_duration_unit((string) ($_POST['duration_unit'] ?? 'days')),
            'quantity'             => trim((string) ($_POST['quantity'] ?? '')),
            'quantity_value'       => trim((string) ($_POST['quantity_value'] ?? '')),
            'quantity_unit'        => normalize_quantity_unit((string) ($_POST['quantity_unit'] ?? 'tablets')),
            'food_instruction'     => trim((string) ($_POST['food_instruction'] ?? 'after_food')),
            'special_instructions' => trim((string) ($_POST['special_instructions'] ?? '')),
        ];
    } else {
        set_flash('danger', 'Unsupported action.');
        redirect('modules/prescriptions/library.php');
    }
}

$search     = trim((string) ($_GET['q'] ?? ''));
$totalCount = count_doctor_medicine_library($pdo, $ownDoctorId, $search);
$allCount   = $search === '' ? $totalCount : count_doctor_medicine_library($pdo, $ownDoctorId, '');
$pagination = paginate_params($totalCount, 12);
$templates  = get_doctor_medicine_library($pdo, $ownDoctorId, $search, $pagination['per_page'], $pagination['offset']);

$isEditing   = $formData['template_id'] > 0;
$pageTitle   = 'My Medicine Library';
$activeMenu  = 'medicine_library';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url('dashboards/doctor.php')],
    ['label' => 'Prescriptions', 'href' => url('modules/prescriptions/index.php')],
    ['label' => 'My Medicine Library'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">
            <i class="bi bi-journal-medical me-2 text-primary-teal"></i>My Personal Medicine Library
        </h2>
        <p class="text-muted small mb-0">
            Save reusable medicine templates for faster, consistent prescribing. Editing or deleting a template never modifies historical prescriptions.
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="<?= e(url('modules/prescriptions/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Prescriptions
        </a>
        <a href="<?= e(url('modules/prescriptions/create.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-circle me-1"></i>Create Prescription
        </a>
    </div>
</div>

<div class="alert alert-info small d-flex align-items-center gap-2 mb-4">
    <i class="bi bi-shield-lock-fill fs-5"></i>
    <span>
        <strong>Private Doctor Library:</strong> You currently have <strong><?= e((string) $allCount) ?></strong> saved medicine template<?= $allCount === 1 ? '' : 's' ?>. Templates are strictly private to <?= e($doctorProfile['full_name']) ?> and are never visible to other practitioners.
    </span>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<div class="row g-4">
    <!-- Add / Update Template Form -->
    <div class="col-lg-4">
        <div class="card-clean p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0">
                    <i class="bi <?= $isEditing ? 'bi-pencil-square' : 'bi-bookmark-plus' ?> me-2 text-primary-teal"></i>
                    <?= $isEditing ? 'Update Medicine Template' : 'Add New Medicine Template' ?>
                </h3>
                <?php if ($isEditing): ?>
                    <a href="<?= e(url('modules/prescriptions/library.php')) ?>" class="btn btn-outline-secondary btn-sm py-0 px-2">Cancel</a>
                <?php endif; ?>
            </div>

            <datalist id="libraryFrequencyPresets">
                <option value="1-0-1 (Twice daily)">
                <option value="1-0-0 (Once morning)">
                <option value="0-0-1 (Once night)">
                <option value="1-1-1 (Three times daily)">
                <option value="1-1-1-1 (Four times daily)">
                <option value="SOS (As needed)">
            </datalist>

            <form method="post" action="<?= e(url('modules/prescriptions/library.php' . ($isEditing ? '?edit=' . $formData['template_id'] : ''))) ?>" class="needs-validation" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_template">
                <input type="hidden" name="template_id" value="<?= e((string) $formData['template_id']) ?>">

                <div class="mb-3">
                    <label for="lib_medicine_name" class="form-label small fw-semibold">Medicine Name *</label>
                    <input type="text" class="form-control form-control-sm" id="lib_medicine_name" name="medicine_name" maxlength="150" value="<?= e($formData['medicine_name']) ?>" placeholder="e.g. Tab. Amoxicillin" required>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-sm-6">
                        <label for="lib_strength" class="form-label small fw-semibold">Strength</label>
                        <input type="text" class="form-control form-control-sm" id="lib_strength" name="strength" maxlength="60" value="<?= e($formData['strength']) ?>" placeholder="e.g. 500 mg">
                    </div>
                    <div class="col-sm-6">
                        <label for="lib_dosage" class="form-label small fw-semibold">Dosage *</label>
                        <input type="text" class="form-control form-control-sm" id="lib_dosage" name="dosage" maxlength="80" value="<?= e($formData['dosage']) ?>" placeholder="e.g. 1 tablet" required>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="lib_frequency" class="form-label small fw-semibold">Frequency *</label>
                    <input type="text" class="form-control form-control-sm" id="lib_frequency" name="frequency" list="libraryFrequencyPresets" maxlength="80" value="<?= e($formData['frequency']) ?>" placeholder="e.g. 1-0-1 (Twice daily)" required>
                </div>

                <?php
                $libDurParsed = parse_duration_parts($formData['duration']);
                $libDurVal    = $formData['duration_value'] !== '' ? $formData['duration_value'] : ($libDurParsed['value'] !== null ? (string) $libDurParsed['value'] : '');
                $libDurUnit   = $formData['duration_unit'] ?: $libDurParsed['unit'];
                $libDurLegacy = ($libDurVal === '' && $libDurParsed['is_custom_text']) ? $libDurParsed['text'] : '';

                $libQtyParsed = parse_quantity_parts($formData['quantity']);
                $libQtyVal    = $formData['quantity_value'] !== '' ? $formData['quantity_value'] : ($libQtyParsed['value'] !== null ? (string) $libQtyParsed['value'] : '');
                $libQtyUnit   = $formData['quantity_unit'] ?: $libQtyParsed['unit'];
                $libQtyLegacy = ($libQtyVal === '' && $libQtyParsed['is_custom_text']) ? $libQtyParsed['text'] : '';
                ?>
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label for="lib_duration_val" class="form-label small fw-semibold mb-0">Duration *</label>
                        <span id="libDurationPreview" class="badge badge-neutral d-none" style="font-size: 0.68rem;"></span>
                    </div>
                    <input type="hidden" id="lib_duration" name="duration" value="<?= e($formData['duration']) ?>">
                    <div id="libDurationNumericGroup" class="<?= $libDurLegacy !== '' ? 'd-none' : '' ?>">
                        <div class="input-group input-group-sm">
                            <input type="number" class="form-control" id="lib_duration_val" name="duration_value" min="1" max="999" step="1" inputmode="numeric" value="<?= e($libDurVal) ?>" placeholder="Enter number" <?= $libDurLegacy === '' ? 'required' : '' ?>>
                            <select class="form-select" id="lib_duration_unit" name="duration_unit" style="max-width: 110px;">
                                <?php foreach ($durationUnits as $uCode => $uLbl): ?>
                                    <option value="<?= e($uCode) ?>" <?= $libDurUnit === $uCode ? 'selected' : '' ?>><?= e($uLbl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div id="libDurationLegacyGroup" class="<?= $libDurLegacy === '' ? 'd-none' : '' ?>">
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control" id="lib_duration_legacy" value="<?= e($libDurLegacy) ?>" maxlength="80">
                            <button type="button" class="btn btn-outline-secondary" id="libDurUseNumeric">Numeric</button>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label for="lib_qty_val" class="form-label small fw-semibold mb-0">Quantity</label>
                        <span class="text-muted" style="font-size: 0.7rem;">Optional</span>
                    </div>
                    <input type="hidden" id="lib_quantity" name="quantity" value="<?= e($formData['quantity']) ?>">
                    <div id="libQtyNumericGroup" class="<?= $libQtyLegacy !== '' ? 'd-none' : '' ?>">
                        <div class="input-group input-group-sm">
                            <input type="number" class="form-control" id="lib_qty_val" name="quantity_value" min="0.1" max="99999" step="any" inputmode="decimal" value="<?= e($libQtyVal) ?>" placeholder="Custom qty">
                            <select class="form-select" id="lib_qty_unit" name="quantity_unit" style="max-width: 118px;">
                                <?php foreach ($quantityUnits as $quCode => $quLbl): ?>
                                    <option value="<?= e($quCode) ?>" <?= $libQtyUnit === $quCode ? 'selected' : '' ?>><?= e($quLbl) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" class="btn btn-outline-secondary<?= $libQtyVal === '' ? ' d-none' : '' ?>" id="libClearQty" title="Clear quantity"><i class="bi bi-x-lg"></i></button>
                        </div>
                        <div class="rx-quick-chips mt-2" role="group" aria-label="Quick quantity suggestions">
                            <?php foreach ($quantityPresets as $qp): ?>
                                <button type="button" class="btn btn-sm rx-quick-chip lib-qty-preset<?= ($libQtyVal === (string) $qp) ? ' is-selected' : '' ?>" data-qty="<?= e((string) $qp) ?>"><?= e((string) $qp) ?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div id="libQtyLegacyGroup" class="<?= $libQtyLegacy === '' ? 'd-none' : '' ?>">
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control" id="lib_qty_legacy" value="<?= e($libQtyLegacy) ?>" maxlength="40">
                            <button type="button" class="btn btn-outline-secondary" id="libQtyUseNumeric">Numeric</button>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="lib_food_instruction" class="form-label small fw-semibold">Food Instruction</label>
                    <select class="form-select form-select-sm" id="lib_food_instruction" name="food_instruction">
                        <?php foreach ($foodOptions as $fCode => $fLabel): ?>
                            <option value="<?= e($fCode) ?>" <?= $formData['food_instruction'] === $fCode ? 'selected' : '' ?>>
                                <?= e($fLabel) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label for="lib_special_instructions" class="form-label small fw-semibold">Special Instructions</label>
                    <textarea class="form-control form-control-sm" id="lib_special_instructions" name="special_instructions" rows="2" maxlength="255" placeholder="e.g. Complete full course with warm water"><?= e($formData['special_instructions']) ?></textarea>
                </div>

                <div class="d-grid gap-2">
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                        <i class="bi <?= $isEditing ? 'bi-check2-circle' : 'bi-bookmark-check' ?> me-1"></i>
                        <?= $isEditing ? 'Update Template' : 'Save to My Medicine Library' ?>
                    </button>
                    <?php if ($isEditing): ?>
                        <a href="<?= e(url('modules/prescriptions/library.php')) ?>" class="btn btn-outline-secondary btn-sm">Discard Changes</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- Saved Medicine Templates Table -->
    <div class="col-lg-8">
        <div class="card-clean p-4">
            <form method="get" action="<?= e(url('modules/prescriptions/library.php')) ?>" class="row g-2 mb-3">
                <div class="col-sm-8 col-md-9">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input type="text" class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search saved medicines by name, strength, dosage, or frequency...">
                    </div>
                </div>
                <div class="col-sm-4 col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-outline-secondary btn-sm flex-fill">Search</button>
                    <?php if ($search !== ''): ?>
                        <a href="<?= e(url('modules/prescriptions/library.php')) ?>" class="btn btn-outline-danger btn-sm" title="Clear search"><i class="bi bi-x-lg"></i></a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table table-hover align-middle small mb-0">
                    <thead>
                        <tr>
                            <th>Medicine &amp; Strength</th>
                            <th>Dosage &amp; Frequency</th>
                            <th>Duration &amp; Qty</th>
                            <th>Instructions</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($templates)): ?>
                            <tr>
                                <td colspan="5" class="text-center text-muted py-5">
                                    <i class="bi bi-journal-medical fs-2 d-block mb-2 opacity-75"></i>
                                    <?= $search !== '' ? 'No saved medicines match your search.' : 'Your personal medicine library is empty. Add your first reusable template on the left or directly while writing a prescription.' ?>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($templates as $tpl): ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold">
                                            <?= e($tpl['medicine_name']) ?>
                                            <?php if ($tpl['strength'] !== ''): ?>
                                                <span class="badge bg-teal-soft ms-1"><?= e($tpl['strength']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fw-semibold"><?= e($tpl['dosage']) ?></div>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= e($tpl['frequency']) ?></div>
                                    </td>
                                    <td>
                                        <div><?= e($tpl['duration']) ?></div>
                                        <div class="text-muted" style="font-size: 0.75rem;">
                                            <?= $tpl['quantity'] !== '' ? 'Qty: ' . e($tpl['quantity']) : 'Qty: -' ?>
                                        </div>
                                    </td>
                                    <td style="max-width: 220px;">
                                        <span class="badge badge-neutral"><?= e($tpl['food_label']) ?></span>
                                        <?php if ($tpl['special_instructions'] !== ''): ?>
                                            <div class="text-muted text-truncate mt-1" title="<?= e($tpl['special_instructions']) ?>" style="font-size: 0.75rem;">
                                                <?= e($tpl['special_instructions']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <div class="d-inline-flex gap-1">
                                            <a href="<?= e(url('modules/prescriptions/library.php?edit=' . (int) $tpl['id'])) ?>" class="btn btn-outline-primary btn-sm py-0 px-2" title="Edit template">
                                                <i class="bi bi-pencil-square"></i>
                                            </a>
                                            <form method="post" action="<?= e(url('modules/prescriptions/library.php')) ?>" class="d-inline m-0" data-confirm="Remove <?= e($tpl['medicine_name']) ?> from your medicine library? Existing prescriptions will not be affected." data-confirm-variant="danger">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete_template">
                                                <input type="hidden" name="template_id" value="<?= e((string) $tpl['id']) ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2" title="Delete template">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?= render_pagination('modules/prescriptions/library.php', $pagination, ['q' => $search]) ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const durHidden = document.getElementById('lib_duration');
    const durVal = document.getElementById('lib_duration_val');
    const durUnit = document.getElementById('lib_duration_unit');
    const durNumGrp = document.getElementById('libDurationNumericGroup');
    const durLegGrp = document.getElementById('libDurationLegacyGroup');
    const durLegIn = document.getElementById('lib_duration_legacy');
    const durPreview = document.getElementById('libDurationPreview');
    const durUseNum = document.getElementById('libDurUseNumeric');

    const qtyHidden = document.getElementById('lib_quantity');
    const qtyVal = document.getElementById('lib_qty_val');
    const qtyUnit = document.getElementById('lib_qty_unit');
    const qtyNumGrp = document.getElementById('libQtyNumericGroup');
    const qtyLegGrp = document.getElementById('libQtyLegacyGroup');
    const qtyLegIn = document.getElementById('lib_qty_legacy');
    const qtyClear = document.getElementById('libClearQty');
    const qtyUseNum = document.getElementById('libQtyUseNumeric');

    const syncLibDuration = () => {
        if (!durHidden) return;
        const inLeg = durLegGrp && !durLegGrp.classList.contains('d-none');
        if (inLeg) {
            durHidden.value = (durLegIn ? durLegIn.value : '').trim();
            if (durVal) durVal.required = false;
            if (durPreview) durPreview.classList.add('d-none');
            return;
        }
        if (durVal) durVal.required = true;
        const raw = durVal ? durVal.value.trim() : '';
        const unit = durUnit ? durUnit.value : 'days';
        const num = parseInt(raw, 10);
        const ok = /^\d+$/.test(raw) && num > 0 && num <= 999;
        const singularMap = { days: 'day', weeks: 'week', months: 'month', years: 'year' };
        const normUnit = singularMap[unit] ? unit : 'days';
        durHidden.value = ok ? `${num} ${num === 1 ? singularMap[normUnit] : normUnit}` : '';
        if (durPreview) {
            if (ok && normUnit !== 'days') {
                const eq = normUnit === 'weeks' ? num * 7 : (normUnit === 'months' ? num * 30 : num * 365);
                durPreview.textContent = (normUnit === 'weeks' ? '= ' : '≈ ') + eq + ' days';
                durPreview.classList.remove('d-none');
            } else {
                durPreview.classList.add('d-none');
            }
        }
    };

    const syncLibQuantity = () => {
        if (!qtyHidden) return;
        const inLeg = qtyLegGrp && !qtyLegGrp.classList.contains('d-none');
        if (inLeg) {
            qtyHidden.value = (qtyLegIn ? qtyLegIn.value : '').trim();
            document.querySelectorAll('.lib-qty-preset').forEach((b) => b.classList.remove('is-selected'));
            return;
        }
        const raw = qtyVal ? qtyVal.value.trim() : '';
        const unit = qtyUnit ? qtyUnit.value : 'tablets';
        const num = Number(raw);
        const ok = /^\d+(?:\.\d{1,2})?$/.test(raw) && Number.isFinite(num) && num > 0;
        const labels = {
            tablets: num === 1 ? 'Tablet' : 'Tablets',
            capsules: num === 1 ? 'Capsule' : 'Capsules',
            ml: 'ml',
            drops: num === 1 ? 'Drop' : 'Drops',
            bottles: num === 1 ? 'Bottle' : 'Bottles',
            sachets: num === 1 ? 'Sachet' : 'Sachets',
            units: num === 1 ? 'Unit' : 'Units',
        };
        const cleanNum = raw.replace(/(\.\d*?[1-9])0+$/, '$1').replace(/\.0+$/, '');
        qtyHidden.value = ok ? `${cleanNum} ${labels[unit] || 'Tablets'}` : '';
        if (qtyClear) qtyClear.classList.toggle('d-none', raw === '');
        document.querySelectorAll('.lib-qty-preset').forEach((b) => {
            b.classList.toggle('is-selected', raw !== '' && Number(raw) === Number(b.getAttribute('data-qty') || '0'));
        });
    };

    if (durVal) durVal.addEventListener('input', syncLibDuration);
    if (durUnit) durUnit.addEventListener('change', syncLibDuration);
    if (durLegIn) durLegIn.addEventListener('input', syncLibDuration);
    if (durUseNum) {
        durUseNum.addEventListener('click', () => {
            if (durLegGrp) durLegGrp.classList.add('d-none');
            if (durNumGrp) durNumGrp.classList.remove('d-none');
            if (durVal) { durVal.value = ''; durVal.focus(); }
            if (durUnit) durUnit.value = 'days';
            syncLibDuration();
        });
    }

    if (qtyVal) qtyVal.addEventListener('input', syncLibQuantity);
    if (qtyUnit) qtyUnit.addEventListener('change', syncLibQuantity);
    if (qtyLegIn) qtyLegIn.addEventListener('input', syncLibQuantity);
    document.querySelectorAll('.lib-qty-preset').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (qtyLegGrp) qtyLegGrp.classList.add('d-none');
            if (qtyNumGrp) qtyNumGrp.classList.remove('d-none');
            if (qtyVal) qtyVal.value = btn.getAttribute('data-qty') || '';
            syncLibQuantity();
        });
    });
    if (qtyClear) {
        qtyClear.addEventListener('click', () => {
            if (qtyVal) { qtyVal.value = ''; qtyVal.focus(); }
            syncLibQuantity();
        });
    }
    if (qtyUseNum) {
        qtyUseNum.addEventListener('click', () => {
            if (qtyLegGrp) qtyLegGrp.classList.add('d-none');
            if (qtyNumGrp) qtyNumGrp.classList.remove('d-none');
            if (qtyVal) { qtyVal.value = ''; qtyVal.focus(); }
            syncLibQuantity();
        });
    }

    syncLibDuration();
    syncLibQuantity();
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
