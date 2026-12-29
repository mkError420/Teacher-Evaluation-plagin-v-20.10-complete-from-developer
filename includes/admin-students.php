<?php
if (!defined('ABSPATH')) exit;

/**
 * Standard 4 Phases for every batch
 */
if (!function_exists('tes_get_standard_phases')) {
    function tes_get_standard_phases() {
        return ['Phase-I', 'Phase-II', 'Phase-III', 'Phase-IV'];
    }
}

/**
 * Normalize a student's phase string to one of the 4 standard phases when possible.
 * Returns the original trimmed value if custom, or 'Unassigned' if empty.
 */
if (!function_exists('tes_normalize_student_phase')) {
    function tes_normalize_student_phase($phase) {
        $raw = trim((string) $phase);
        if ($raw === '') {
            return 'Unassigned';
        }

        $compact = strtolower(preg_replace('/[\s\-_]+/', '', $raw));
        $map = [
            'phasei'   => 'Phase-I',
            'phase1'   => 'Phase-I',
            '1'        => 'Phase-I',
            'i'        => 'Phase-I',
            'phaseii'  => 'Phase-II',
            'phase2'   => 'Phase-II',
            '2'        => 'Phase-II',
            'ii'       => 'Phase-II',
            'phaseiii' => 'Phase-III',
            'phase3'   => 'Phase-III',
            '3'        => 'Phase-III',
            'iii'      => 'Phase-III',
            'phaseiv'  => 'Phase-IV',
            'phase4'   => 'Phase-IV',
            '4'        => 'Phase-IV',
            'iv'       => 'Phase-IV',
        ];

        return isset($map[$compact]) ? $map[$compact] : $raw;
    }
}

/**
 * Helper to get CSS color theme for a phase
 */
if (!function_exists('tes_get_phase_slug')) {
    function tes_get_phase_slug($phase_label) {
        switch ($phase_label) {
            case 'Phase-I':   return 'phase-1';
            case 'Phase-II':  return 'phase-2';
            case 'Phase-III': return 'phase-3';
            case 'Phase-IV':  return 'phase-4';
            default:          return 'phase-other';
        }
    }
}

/**
 * Students Management Page
 */
function tes_students_page() {
    global $wpdb;
    $students_table = $wpdb->prefix . 'tes_students';
    $standard_phases = tes_get_standard_phases();

    // Add new student
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_student') {
        if (!isset($_POST['tes_nonce']) || !wp_verify_nonce($_POST['tes_nonce'], 'tes_add_student')) {
            wp_die('Security check failed');
        }

        if (isset($_POST['first_name'])) {
            $first_name = sanitize_text_field($_POST['first_name']);
            $last_name = isset($_POST['last_name']) ? sanitize_text_field($_POST['last_name']) : '';
            $student_name = trim($first_name . ' ' . $last_name);
            if (!empty($last_name)) {
                $username = strtolower($last_name);
            } else {
                $username = strtolower($first_name);
            }
        } else {
            $student_name = sanitize_text_field($_POST['student_name']);
            $username = $student_name;
        }

        $class_name = sanitize_text_field($_POST['class_name']);
        if ($class_name === 'new_class') {
            $class_name = sanitize_text_field($_POST['new_class']);
        }
        $group = isset($_POST['group']) ? sanitize_text_field($_POST['group']) : '';
        $session = sanitize_text_field($_POST['session']);
        $batch_name = sanitize_text_field($_POST['batch_name']);
        $phase = sanitize_text_field($_POST['phase']);
        $roll = sanitize_text_field($_POST['roll']);
        $email_input = isset($_POST['email']) && is_string($_POST['email']) ? wp_unslash($_POST['email']) : '';
        $email = sanitize_email($email_input);
        $email_invalid = $email_input !== '' && !is_email($email);
        $email_required = tes_email_verification_enabled() && $email === '';

        // Auto-set Password from Session + Batch + Roll
        $password = function_exists('tes_generate_student_password')
            ? tes_generate_student_password($session, $batch_name, $roll)
            : preg_replace('/\s+/', '', trim($session) . trim($batch_name) . trim($roll));

        // Validate
        if (
            empty($student_name) || empty($class_name) || empty($roll)
            || $email_invalid || $email_required
        ) {
            if (empty($student_name) || empty($class_name) || empty($roll)) {
                echo '<div class="notice notice-error is-dismissible"><p>Student Name, Class and Roll are required.</p></div>';
            }
            if ($email_required) {
                echo '<div class="notice notice-error is-dismissible"><p>A valid student email is required while email verification is enabled.</p></div>';
            } elseif ($email_invalid) {
                echo '<div class="notice notice-error is-dismissible"><p>Please enter a valid student email address.</p></div>';
            }
        } else {
            // Check if username exists
            $existing = $wpdb->get_row($wpdb->prepare("SELECT id FROM $students_table WHERE username = %s", $username));
            if ($existing) {
                echo '<div class="notice notice-error is-dismissible"><p>Username already exists. Please choose another.</p></div>';
            } else {
                require_once(ABSPATH . 'wp-includes/pluggable.php');
                $hashed_password = $password; // Store plain text per request

                $result = $wpdb->insert(
                    $students_table,
                    [
                        'student_name' => $student_name,
                        'username'     => $username,
                        'password'     => $hashed_password,
                        'email'        => $email,
                        'class_name'   => $class_name,
                        'session'      => $session,
                        'batch_name'   => $batch_name,
                        'phase'        => $phase,
                        'roll'         => $roll,
                        'group'        => $group
                    ],
                    ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
                );

                if ($result) {
                    echo '<div class="notice notice-success is-dismissible"><p>Student added successfully!</p></div>';
                } else {
                    echo '<div class="notice notice-error is-dismissible"><p>Error adding student: ' . esc_html($wpdb->last_error) . '</p></div>';
                }
            }
        }
    }

    // Update student
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_student') {
        if (!isset($_POST['tes_nonce']) || !wp_verify_nonce($_POST['tes_nonce'], 'tes_add_student')) {
            wp_die('Security check failed');
        }

        $student_id = intval($_POST['student_id']);
        $student_name = sanitize_text_field($_POST['student_name']);
        $username = sanitize_text_field($_POST['username']);
        $password = sanitize_text_field($_POST['password']);
        $class_name = sanitize_text_field($_POST['class_name']);
        if ($class_name === 'new_class') {
            $class_name = sanitize_text_field($_POST['new_class']);
        }
        $group = isset($_POST['group']) ? sanitize_text_field($_POST['group']) : '';
        $session = sanitize_text_field($_POST['session']);
        $batch_name = sanitize_text_field($_POST['batch_name']);
        $phase = sanitize_text_field($_POST['phase']);
        $roll = sanitize_text_field($_POST['roll']);
        $email_input = isset($_POST['email']) && is_string($_POST['email']) ? wp_unslash($_POST['email']) : '';
        $email = sanitize_email($email_input);
        $email_invalid = $email_input !== '' && !is_email($email);
        $email_required = tes_email_verification_enabled() && $email === '';

        if (
            empty($student_name) || empty($username) || empty($class_name)
            || $email_invalid || $email_required
        ) {
            if (empty($student_name) || empty($username) || empty($class_name)) {
                echo '<div class="notice notice-error is-dismissible"><p>Name, Username and Class are required.</p></div>';
            }
            if ($email_required) {
                echo '<div class="notice notice-error is-dismissible"><p>A valid student email is required while email verification is enabled.</p></div>';
            } elseif ($email_invalid) {
                echo '<div class="notice notice-error is-dismissible"><p>Please enter a valid student email address.</p></div>';
            }
        } else {
            $existing = $wpdb->get_row($wpdb->prepare("SELECT id FROM $students_table WHERE username = %s AND id != %d", $username, $student_id));
            if ($existing) {
                echo '<div class="notice notice-error is-dismissible"><p>Username already exists. Please choose another.</p></div>';
            } else {
                $data = [
                    'student_name' => $student_name,
                    'username'     => $username,
                    'email'        => $email,
                    'class_name'   => $class_name,
                    'session'      => $session,
                    'batch_name'   => $batch_name,
                    'phase'        => $phase,
                    'roll'         => $roll,
                    'group'        => $group
                ];

                if (!empty($password)) {
                    $data['password'] = $password; // Store plain text per request
                }

                $wpdb->update($students_table, $data, ['id' => $student_id]);
                echo '<div class="notice notice-success is-dismissible"><p>Student updated successfully!</p></div>';
                $_GET['action'] = '';
            }
        }
    }

    // Delete student
    if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['student_id'])) {
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'tes_delete_student')) {
            wp_die('Security check failed');
        }

        $student_id = intval($_GET['student_id']);
        $wpdb->delete($students_table, ['id' => $student_id], ['%d']);
        echo '<div class="notice notice-success is-dismissible"><p>Student deleted successfully!</p></div>';
    }

    // Bulk Delete or Bulk Shift Phase (POST fallback)
    if (isset($_POST['tes_bulk_action']) && !empty($_POST['student_ids'])) {
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'tes_bulk_delete_students')) {
            wp_die('Security check failed');
        }
        $ids = array_values(array_filter(array_map('intval', $_POST['student_ids']), function($id) { return $id > 0; }));
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            if ($_POST['tes_bulk_action'] === 'delete') {
                $wpdb->query($wpdb->prepare("DELETE FROM $students_table WHERE id IN ($placeholders)", ...$ids));
                echo '<div class="notice notice-success is-dismissible"><p>' . count($ids) . ' students deleted successfully!</p></div>';
            } elseif ($_POST['tes_bulk_action'] === 'shift_phase' && !empty($_POST['bulk_target_phase'])) {
                $target_phase = sanitize_text_field(wp_unslash($_POST['bulk_target_phase']));
                $args = array_merge([$target_phase], $ids);
                $wpdb->query($wpdb->prepare("UPDATE $students_table SET phase = %s WHERE id IN ($placeholders)", ...$args));
                echo '<div class="notice notice-success is-dismissible"><p>' . count($ids) . ' student(s) shifted to ' . esc_html($target_phase) . ' successfully!</p></div>';
            }
        }
    }

    // Bulk Delete Multiple Batches (deletes all students in selected batches)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tes_bulk_delete_batches']) && !empty($_POST['delete_batch_names']) && is_array($_POST['delete_batch_names'])) {
        if (!isset($_POST['tes_bulk_batch_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['tes_bulk_batch_nonce'])), 'tes_bulk_delete_batches_action')) {
            wp_die('Security check failed');
        }
        $batch_names = array_values(array_unique(array_map(function($b) {
            return sanitize_text_field(wp_unslash($b));
        }, $_POST['delete_batch_names'])));

        $total_deleted_students = 0;
        $deleted_batches_count = 0;

        foreach ($batch_names as $bname) {
            if ($bname === 'Unassigned Batch' || $bname === '') {
                $deleted = $wpdb->query("DELETE FROM $students_table WHERE batch_name IS NULL OR TRIM(batch_name) = ''");
            } else {
                $deleted = $wpdb->query($wpdb->prepare("DELETE FROM $students_table WHERE batch_name = %s", $bname));
                if (function_exists('tes_restore_batch')) {
                    tes_restore_batch($bname);
                }
            }
            if ($deleted !== false) {
                $total_deleted_students += intval($deleted);
                $deleted_batches_count++;
            }
        }

        echo '<div class="notice notice-success is-dismissible"><p>Deleted <strong>' . intval($deleted_batches_count) . '</strong> batch(es) and <strong>' . intval($total_deleted_students) . '</strong> student(s) successfully!</p></div>';
    }

    // Regenerate all existing student passwords as Session + Batch + Roll
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tes_regenerate_passwords'])) {
        if (!isset($_POST['tes_regen_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['tes_regen_nonce'])), 'tes_regen_student_passwords')) {
            wp_die('Security check failed');
        }
        $all_rows = $wpdb->get_results("SELECT id, session, batch_name, roll FROM $students_table");
        $updated_pw_count = 0;
        if (!empty($all_rows)) {
            foreach ($all_rows as $row) {
                $new_pw = function_exists('tes_generate_student_password')
                    ? tes_generate_student_password($row->session, $row->batch_name, $row->roll)
                    : preg_replace('/\s+/', '', trim((string) $row->session) . trim((string) $row->batch_name) . trim((string) $row->roll));
                if ($new_pw !== '') {
                    $wpdb->update($students_table, ['password' => $new_pw], ['id' => intval($row->id)], ['%s'], ['%d']);
                    $updated_pw_count++;
                }
            }
        }
        echo '<div class="notice notice-success is-dismissible"><p>Successfully generated <strong>Session+Batch+Roll</strong> passwords for ' . intval($updated_pw_count) . ' students!</p></div>';
    }

    // Get student for editing
    $edit_student = null;
    if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['student_id'])) {
        $edit_student = $wpdb->get_row($wpdb->prepare("SELECT * FROM $students_table WHERE id = %d", intval($_GET['student_id'])));
    }

    // Get unique batches, phases, classes, and groups for filters
    $batches_list = $wpdb->get_col("SELECT DISTINCT batch_name FROM $students_table WHERE batch_name IS NOT NULL AND batch_name != '' ORDER BY batch_name ASC");
    $db_phases = $wpdb->get_col("SELECT DISTINCT phase FROM $students_table WHERE phase IS NOT NULL AND phase != '' ORDER BY phase ASC");
    $classes = $wpdb->get_col("SELECT DISTINCT class_name FROM $students_table WHERE class_name != '' ORDER BY class_name ASC");
    $groups = $wpdb->get_col("SELECT DISTINCT `group` FROM $students_table WHERE `group` IS NOT NULL AND `group` != '' ORDER BY `group` ASC");

    // Combined filter phase options (4 standard phases + any custom phases in DB)
    $filter_phase_options = $standard_phases;
    foreach ($db_phases as $p) {
        $norm = tes_normalize_student_phase($p);
        if (!in_array($norm, $filter_phase_options, true) && $norm !== 'Unassigned') {
            $filter_phase_options[] = $norm;
        }
    }

    // Handle Search and Filtering
    $search_term  = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
    $filter_batch = isset($_GET['filter_batch']) ? sanitize_text_field($_GET['filter_batch']) : '';
    $filter_phase = isset($_GET['filter_phase']) ? sanitize_text_field($_GET['filter_phase']) : '';
    $filter_class = isset($_GET['filter_class']) ? sanitize_text_field($_GET['filter_class']) : '';
    $filter_group = isset($_GET['filter_group']) ? sanitize_text_field($_GET['filter_group']) : '';
    $has_active_filter = ($search_term !== '' || $filter_batch !== '' || $filter_phase !== '' || $filter_class !== '' || $filter_group !== '');

    $sql = "SELECT * FROM $students_table";
    $where_clauses = [];
    $params = [];

    if (!empty($search_term)) {
        $where_clauses[] = "(student_name LIKE %s OR roll LIKE %s OR `group` LIKE %s OR username LIKE %s OR batch_name LIKE %s)";
        $search_like = '%' . $wpdb->esc_like($search_term) . '%';
        $params[] = $search_like;
        $params[] = $search_like;
        $params[] = $search_like;
        $params[] = $search_like;
        $params[] = $search_like;
    }

    if (!empty($filter_batch)) {
        $where_clauses[] = "batch_name = %s";
        $params[] = $filter_batch;
    }

    if (!empty($filter_class)) {
        $where_clauses[] = "class_name = %s";
        $params[] = $filter_class;
    }

    if (!empty($filter_group)) {
        $where_clauses[] = "`group` = %s";
        $params[] = $filter_group;
    }

    if (!empty($where_clauses)) {
        $sql .= " WHERE " . implode(' AND ', $where_clauses);
    }

    $sql .= " ORDER BY batch_name ASC, roll ASC, student_name ASC";

    if (!empty($params)) {
        $raw_students = $wpdb->get_results($wpdb->prepare($sql, ...$params));
    } else {
        $raw_students = $wpdb->get_results($sql);
    }

    // Apply normalized phase filter in PHP so "Phase III" matches "Phase-III", etc.
    $students = [];
    if (!empty($raw_students)) {
        foreach ($raw_students as $st) {
            $norm_p = tes_normalize_student_phase($st->phase);
            if ($filter_phase !== '' && strcasecmp($norm_p, $filter_phase) !== 0 && strcasecmp(trim((string)$st->phase), $filter_phase) !== 0) {
                continue;
            }
            $st->normalized_phase = $norm_p;
            $students[] = $st;
        }
    }

    // Organize students hierarchically: Batch -> 4 Phases (plus extra/Unassigned if present)
    $batches_data = [];
    $summary_phase_counts = [
        'Phase-I'    => 0,
        'Phase-II'   => 0,
        'Phase-III'  => 0,
        'Phase-IV'   => 0,
        'Unassigned' => 0,
    ];

    foreach ($students as $st) {
        $batch_label = trim((string) $st->batch_name);
        if ($batch_label === '') {
            $batch_label = 'Unassigned Batch';
        }
        if (!isset($batches_data[$batch_label])) {
            $batches_data[$batch_label] = [
                'name'       => $batch_label,
                'total'      => 0,
                'phases'     => [],
                'extra_tabs' => [],
            ];
            foreach ($standard_phases as $sp) {
                $batches_data[$batch_label]['phases'][$sp] = [];
            }
        }

        $p_label = $st->normalized_phase;
        if (!isset($batches_data[$batch_label]['phases'][$p_label])) {
            $batches_data[$batch_label]['phases'][$p_label] = [];
            $batches_data[$batch_label]['extra_tabs'][] = $p_label;
        }

        $batches_data[$batch_label]['phases'][$p_label][] = $st;
        $batches_data[$batch_label]['total']++;

        if (isset($summary_phase_counts[$p_label])) {
            $summary_phase_counts[$p_label]++;
        } else {
            $summary_phase_counts['Unassigned']++;
        }
    }

    // Natural sort batches (keep Unassigned Batch at the end)
    uksort($batches_data, function($a, $b) {
        if ($a === 'Unassigned Batch') return 1;
        if ($b === 'Unassigned Batch') return -1;
        return strnatcasecmp($a, $b);
    });

    // Determine currently editing student's phase (normalized if standard)
    $edit_phase_val = $edit_student ? tes_normalize_student_phase($edit_student->phase) : 'Phase-I';
    if ($edit_phase_val === 'Unassigned') {
        $edit_phase_val = '';
    }

    $shift_nonce = wp_create_nonce('tes_shift_student_phase');
    $bulk_nonce  = wp_create_nonce('tes_bulk_delete_students');
    $total_students_count = count($students);
    $total_batches_count  = count($batches_data);
    ?>

    <div class="wrap tes-students-wrap">
        <div class="tes-page-header">
            <div>
                <h1 class="tes-page-title">
                    <span class="dashicons dashicons-groups"></span>
                    Manage Students
                </h1>
                <p class="tes-page-subtitle">Organize students by Batch and 4 Phases, and shift students seamlessly between phases.</p>
            </div>
            <div class="tes-header-actions">
                <form method="post" style="margin:0;" onsubmit="return confirm('Generate new passwords using Session+Batch+Roll for ALL existing students?');">
                    <?php wp_nonce_field('tes_regen_student_passwords', 'tes_regen_nonce'); ?>
                    <button type="submit" name="tes_regenerate_passwords" value="1" class="tes-btn tes-btn-outline" title="Update all student passwords to Session+Batch+Roll format">
                        <span class="dashicons dashicons-admin-network"></span>
                        Generate Passwords (Session+Batch+Roll)
                    </button>
                </form>
                <button type="button" class="tes-btn tes-btn-outline" id="tes-toggle-add-form">
                    <span class="dashicons dashicons-plus-alt2"></span>
                    <?php echo $edit_student ? 'Editing Student' : 'Add Student'; ?>
                </button>
                <button type="button" class="tes-btn tes-btn-outline" id="tes-toggle-import-form">
                    <span class="dashicons dashicons-upload"></span>
                    Import CSV
                </button>
            </div>
        </div>

        <!-- Summary Statistics -->
        <div class="tes-stats-grid">
            <div class="tes-stat-card tes-stat-total">
                <div class="tes-stat-label">Total Students</div>
                <div class="tes-stat-value" id="tes-stat-total"><?php echo intval($total_students_count); ?></div>
                <div class="tes-stat-sub"><?php echo intval($total_batches_count); ?> <?php echo $total_batches_count === 1 ? 'Batch' : 'Batches'; ?></div>
            </div>
            <div class="tes-stat-card tes-stat-phase-1">
                <div class="tes-stat-label"><span class="tes-dot dot-phase-1"></span>Phase-I</div>
                <div class="tes-stat-value" id="tes-stat-phase-1"><?php echo intval($summary_phase_counts['Phase-I']); ?></div>
                <div class="tes-stat-sub">Students</div>
            </div>
            <div class="tes-stat-card tes-stat-phase-2">
                <div class="tes-stat-label"><span class="tes-dot dot-phase-2"></span>Phase-II</div>
                <div class="tes-stat-value" id="tes-stat-phase-2"><?php echo intval($summary_phase_counts['Phase-II']); ?></div>
                <div class="tes-stat-sub">Students</div>
            </div>
            <div class="tes-stat-card tes-stat-phase-3">
                <div class="tes-stat-label"><span class="tes-dot dot-phase-3"></span>Phase-III</div>
                <div class="tes-stat-value" id="tes-stat-phase-3"><?php echo intval($summary_phase_counts['Phase-III']); ?></div>
                <div class="tes-stat-sub">Students</div>
            </div>
            <div class="tes-stat-card tes-stat-phase-4">
                <div class="tes-stat-label"><span class="tes-dot dot-phase-4"></span>Phase-IV</div>
                <div class="tes-stat-value" id="tes-stat-phase-4"><?php echo intval($summary_phase_counts['Phase-IV']); ?></div>
                <div class="tes-stat-sub">Students</div>
            </div>
        </div>

        <!-- Add / Edit Student Card -->
        <div class="tes-panel" id="tes-add-student-panel" style="<?php echo $edit_student ? '' : 'display:none;'; ?>">
            <div class="tes-panel-header">
                <h2><?php echo $edit_student ? 'Edit Student' : 'Add New Student'; ?></h2>
                <?php if ($edit_student): ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tes-students')); ?>" class="button">Cancel Edit</a>
                <?php endif; ?>
            </div>
            <form method="POST" class="tes-add-student-form">
                <?php wp_nonce_field('tes_add_student', 'tes_nonce'); ?>
                <input type="hidden" name="action" value="<?php echo $edit_student ? 'update_student' : 'add_student'; ?>">
                <?php if ($edit_student): ?>
                    <input type="hidden" name="student_id" value="<?php echo esc_attr($edit_student->id); ?>">
                <?php endif; ?>

                <div class="tes-horizontal-form">
                    <?php if ($edit_student): ?>
                        <div class="tes-form-group">
                            <label for="student_name">Student Name *</label>
                            <input type="text" id="student_name" name="student_name" required value="<?php echo esc_attr($edit_student->student_name); ?>">
                        </div>
                    <?php else: ?>
                        <div class="tes-form-group">
                            <label for="first_name">First Name *</label>
                            <input type="text" id="first_name" name="first_name" required>
                        </div>
                        <div class="tes-form-group">
                            <label for="last_name">Last Name</label>
                            <input type="text" id="last_name" name="last_name">
                        </div>
                    <?php endif; ?>

                    <div class="tes-form-group">
                        <label for="email">Email <?php echo tes_email_verification_enabled() ? '*' : ''; ?></label>
                        <input type="email" id="email" name="email" <?php echo tes_email_verification_enabled() ? 'required' : ''; ?>
                               value="<?php echo $edit_student ? esc_attr($edit_student->email) : ''; ?>">
                    </div>

                    <?php if ($edit_student): ?>
                        <div class="tes-form-group">
                            <label for="username">Username *</label>
                            <input type="text" id="username" name="username" required value="<?php echo esc_attr($edit_student->username); ?>">
                        </div>
                        <div class="tes-form-group">
                            <label for="password">Password (Blank to keep)</label>
                            <?php
                            $pass_val = '';
                            if (strpos($edit_student->password, '$P$') !== 0 && strpos($edit_student->password, '$H$') !== 0) {
                                $pass_val = $edit_student->password;
                            }
                            ?>
                            <input type="text" id="password" name="password" value="<?php echo esc_attr($pass_val); ?>">
                        </div>
                    <?php endif; ?>

                    <div class="tes-form-group">
                        <label for="class_name">Class *</label>
                        <select id="class_name" name="class_name" required onchange="toggleNewClass(this)">
                            <option value="">Select Class</option>
                            <?php
                            $all_classes_form = $wpdb->get_col("
                                SELECT DISTINCT class_name FROM (
                                    SELECT class_name FROM {$wpdb->prefix}tes_teachers WHERE class_name != ''
                                    UNION
                                    SELECT class_name FROM {$wpdb->prefix}tes_students WHERE class_name != ''
                                ) AS combined_classes ORDER BY class_name
                            ");
                            foreach ($all_classes_form as $cls) {
                                $selected = ($edit_student && $edit_student->class_name === $cls) ? 'selected' : '';
                                echo '<option value="' . esc_attr($cls) . '" ' . $selected . '>' . esc_html($cls) . '</option>';
                            }
                            ?>
                            <option value="new_class">+ Add New Class</option>
                        </select>
                        <input type="text" id="new_class" name="new_class" placeholder="New Class Name" style="display:none; margin-top:5px;">
                    </div>

                    <div class="tes-form-group">
                        <label for="student_group">Group</label>
                        <input type="text" id="student_group" name="group" placeholder="e.g. A, B, Group 1"
                               value="<?php echo $edit_student ? esc_attr($edit_student->group) : ''; ?>">
                    </div>

                    <div class="tes-form-group">
                        <label for="session">Session</label>
                        <input type="text" id="session" name="session" placeholder="e.g. 2024-2025"
                               value="<?php echo $edit_student ? esc_attr($edit_student->session) : ''; ?>">
                    </div>

                    <div class="tes-form-group">
                        <label for="batch_name">Batch Name *</label>
                        <input type="text" id="batch_name" name="batch_name" list="tes-batch-datalist" placeholder="e.g. Batch 17" required
                               value="<?php echo $edit_student ? esc_attr($edit_student->batch_name) : ''; ?>">
                        <datalist id="tes-batch-datalist">
                            <?php foreach ($batches_list as $bl): ?>
                                <option value="<?php echo esc_attr($bl); ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    </div>

                    <div class="tes-form-group">
                        <label for="phase">Phase *</label>
                        <select id="phase" name="phase" required>
                            <option value="">Select Phase</option>
                            <?php foreach ($standard_phases as $sp): ?>
                                <option value="<?php echo esc_attr($sp); ?>" <?php selected($edit_phase_val, $sp); ?>><?php echo esc_html($sp); ?></option>
                            <?php endforeach; ?>
                            <?php if ($edit_phase_val !== '' && !in_array($edit_phase_val, $standard_phases, true)): ?>
                                <option value="<?php echo esc_attr($edit_phase_val); ?>" selected><?php echo esc_html($edit_phase_val); ?></option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="tes-form-group">
                        <label for="roll">Roll *</label>
                        <input type="text" id="roll" name="roll" required value="<?php echo $edit_student ? esc_attr($edit_student->roll) : ''; ?>">
                    </div>

                    <div class="tes-form-actions">
                        <button type="submit" class="button button-primary button-large"><?php echo $edit_student ? 'Update Student' : 'Add New Student'; ?></button>
                        <?php if ($edit_student): ?>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=tes-students')); ?>" class="button button-large">Cancel</a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <!-- Import CSV Card -->
        <div class="tes-panel" id="tes-import-panel" style="display:none;">
            <div class="tes-panel-header">
                <h2>Import Students from CSV</h2>
            </div>
            <p class="description" style="margin-top:0;">
                Upload a CSV file with headers matching the database columns.<br>
                <strong>Allowed Columns:</strong> <code>first_name, last_name, email, class_name, group, session, batch_name, phase, roll</code>
            </p>
            <form id="tes-import-form" enctype="multipart/form-data" style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-top:10px;">
                <input type="file" name="import_file" accept=".csv" required>
                <button type="submit" class="button button-primary">Import Students</button>
                <span class="spinner" style="float:none; margin:0;"></span>
            </form>
            <div id="tes-import-result" style="margin-top:10px; font-weight:600;"></div>
        </div>

        <!-- Filter & View Toolbar -->
        <div class="tes-panel tes-toolbar-panel">
            <form method="get" class="tes-filter-form">
                <input type="hidden" name="page" value="tes-students">

                <div class="tes-search-box">
                    <span class="dashicons dashicons-search"></span>
                    <input type="text" name="s" value="<?php echo esc_attr($search_term); ?>" placeholder="Search name, roll, username, batch or group...">
                </div>

                <select name="filter_batch">
                    <option value="">All Batches</option>
                    <?php foreach ($batches_list as $b_opt): ?>
                        <option value="<?php echo esc_attr($b_opt); ?>" <?php selected($filter_batch, $b_opt); ?>><?php echo esc_html($b_opt); ?></option>
                    <?php endforeach; ?>
                </select>

                <select name="filter_phase">
                    <option value="">All Phases</option>
                    <?php foreach ($filter_phase_options as $p_opt): ?>
                        <option value="<?php echo esc_attr($p_opt); ?>" <?php selected($filter_phase, $p_opt); ?>><?php echo esc_html($p_opt); ?></option>
                    <?php endforeach; ?>
                </select>

                <select name="filter_class">
                    <option value="">All Classes</option>
                    <?php foreach ($classes as $c_opt): ?>
                        <option value="<?php echo esc_attr($c_opt); ?>" <?php selected($filter_class, $c_opt); ?>><?php echo esc_html($c_opt); ?></option>
                    <?php endforeach; ?>
                </select>

                <select name="filter_group">
                    <option value="">All Groups</option>
                    <?php foreach ($groups as $g_opt): ?>
                        <option value="<?php echo esc_attr($g_opt); ?>" <?php selected($filter_group, $g_opt); ?>><?php echo esc_html($g_opt); ?></option>
                    <?php endforeach; ?>
                </select>

                <button type="submit" class="button button-primary">Apply Filter</button>
                <?php if ($has_active_filter): ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tes-students')); ?>" class="button">Reset</a>
                <?php endif; ?>
            </form>

            <div class="tes-view-controls">
                <div class="tes-segmented-control">
                    <button type="button" class="tes-seg-btn active" data-view="batch">
                        <span class="dashicons dashicons-networking"></span> Batch &amp; Phase View
                    </button>
                    <button type="button" class="tes-seg-btn" data-view="table">
                        <span class="dashicons dashicons-list-view"></span> All Students Table
                    </button>
                    <button type="button" class="tes-seg-btn" data-view="archive">
                        <span class="dashicons dashicons-archive"></span> Archive (<span class="tes-archive-tab-count">0</span>)
                    </button>
                </div>
                <div class="tes-accordion-controls" id="tes-batch-global-controls">
                    <button type="button" class="button button-small" id="tes-expand-all">Expand All</button>
                    <button type="button" class="button button-small" id="tes-collapse-all">Collapse All</button>
                </div>
            </div>
        </div>

        <?php if (!empty($students)): ?>

            <!-- BATCH & 4-PHASE HIERARCHICAL VIEW -->
            <div id="tes-batch-view" class="tes-view-section">
                <!-- Hidden form for safely deleting selected batches (avoids nested forms) -->
                <form method="post" id="tes-bulk-delete-batches-form" style="display:none;">
                    <?php wp_nonce_field('tes_bulk_delete_batches_action', 'tes_bulk_batch_nonce'); ?>
                    <input type="hidden" name="tes_bulk_delete_batches" value="1">
                    <div id="tes-bulk-delete-batches-inputs"></div>
                </form>

                <!-- Batch Multi-Select Action Bar -->
                <div class="tes-batch-bulkbar">
                    <label class="tes-batch-select-all-label">
                        <input type="checkbox" id="tes-select-all-batches">
                        <span>Select All Batches</span>
                    </label>
                    <span class="tes-batch-bulk-meta" id="tes-batch-selected-summary">0 batches selected</span>
                    <button type="button" class="button tes-btn-danger-outline" id="tes-delete-selected-batches-btn" disabled>
                        <span class="dashicons dashicons-trash" style="font-size:15px; width:15px; height:15px; vertical-align:middle; margin-top:-2px;"></span>
                        Delete Selected Batches
                    </button>
                </div>
                <?php
                $b_idx = 0;
                foreach ($batches_data as $batch_label => $batch):
                    $batch_key = 'batch-' . $b_idx;
                    $all_tabs = array_merge($standard_phases, $batch['extra_tabs']);

                    // Pick default active phase tab: first phase that has students (or Phase-I)
                    $default_phase = $standard_phases[0];
                    foreach ($all_tabs as $tab_phase) {
                        if (!empty($batch['phases'][$tab_phase])) {
                            $default_phase = $tab_phase;
                            break;
                        }
                    }

                    // Auto-expand if filter active or it's the only batch
                    $is_expanded = ($has_active_filter || $total_batches_count === 1);
                    $is_batch_archived = function_exists('tes_is_batch_archived') ? tes_is_batch_archived($batch_label) : false;
                    $has_p4_items = !empty($batch['phases']['Phase-IV']);
                    $arch_meta = ($is_batch_archived && function_exists('tes_get_archived_batch_meta')) ? tes_get_archived_batch_meta($batch_label) : [];
                    $arch_date_str = !empty($arch_meta['archived_at']) ? date('M j, Y', strtotime($arch_meta['archived_at'])) : '';
                ?>
                    <div class="tes-batch-card <?php echo $is_expanded ? 'is-open' : ''; ?> <?php echo $is_batch_archived ? 'is-archived' : ''; ?>"
                         data-batch-key="<?php echo esc_attr($batch_key); ?>"
                         data-batch-name="<?php echo esc_attr($batch_label); ?>"
                         data-archived="<?php echo $is_batch_archived ? '1' : '0'; ?>"
                         style="<?php echo $is_batch_archived ? 'display:none;' : ''; ?>">

                        <!-- Batch Card Header (Click to open/close Phases) -->
                        <div class="tes-batch-header" role="button" tabindex="0" aria-expanded="<?php echo $is_expanded ? 'true' : 'false'; ?>">
                            <div class="tes-batch-title-group">
                                <input type="checkbox"
                                       class="tes-batch-checkbox"
                                       value="<?php echo esc_attr($batch_label); ?>"
                                       data-student-count="<?php echo intval($batch['total']); ?>"
                                       aria-label="Select batch <?php echo esc_attr($batch_label); ?>"
                                       style="width:17px; height:17px; margin:0 2px 0 0; cursor:pointer; accent-color:#dc2626; flex-shrink:0;">
                                <span class="tes-batch-icon"><span class="dashicons <?php echo $is_batch_archived ? 'dashicons-archive' : 'dashicons-welcome-learn-more'; ?>"></span></span>
                                <div>
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                        <h3 class="tes-batch-name"><?php echo esc_html($batch_label); ?></h3>
                                        <?php if ($is_batch_archived): ?>
                                            <span class="tes-arch-badge">Archived<?php echo $arch_date_str ? ' &middot; ' . esc_html($arch_date_str) : ''; ?></span>
                                        <?php elseif ($has_p4_items): ?>
                                            <span class="tes-p4-ready" title="This batch has Phase-IV students and can be archived manually">Phase-IV Ready</span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="tes-batch-meta">
                                        <strong class="tes-batch-total-count"><?php echo intval($batch['total']); ?></strong> Students across 4 Phases
                                    </span>
                                </div>
                            </div>

                            <div class="tes-batch-phase-pills">
                                <?php foreach ($standard_phases as $sp):
                                    $p_slug = tes_get_phase_slug($sp);
                                    $p_cnt = isset($batch['phases'][$sp]) ? count($batch['phases'][$sp]) : 0;
                                ?>
                                    <span class="tes-mini-pill <?php echo esc_attr($p_slug); ?> <?php echo $p_cnt === 0 ? 'is-empty' : ''; ?>"
                                          data-pill-phase="<?php echo esc_attr($sp); ?>">
                                        <?php echo esc_html($sp); ?>: <strong><?php echo intval($p_cnt); ?></strong>
                                    </span>
                                <?php endforeach; ?>
                                <?php if (!empty($batch['extra_tabs'])):
                                    $extra_cnt = 0;
                                    foreach ($batch['extra_tabs'] as $et) {
                                        $extra_cnt += count($batch['phases'][$et]);
                                    }
                                ?>
                                    <span class="tes-mini-pill phase-other" data-pill-extra="1">
                                        Other: <strong><?php echo intval($extra_cnt); ?></strong>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <div style="display:flex; align-items:center; gap:8px;">
                                <?php if ($is_batch_archived): ?>
                                    <button type="button" class="button button-small tes-restore-batch-btn" data-batch-name="<?php echo esc_attr($batch_label); ?>">&#8634; Restore</button>
                                <?php else: ?>
                                    <button type="button" class="button button-small tes-archive-batch-btn" data-batch-name="<?php echo esc_attr($batch_label); ?>">Archive</button>
                                <?php endif; ?>
                                <button type="button"
                                        class="button button-small tes-btn-danger-outline tes-delete-single-batch-btn"
                                        data-batch-name="<?php echo esc_attr($batch_label); ?>"
                                        data-student-count="<?php echo intval($batch['total']); ?>"
                                        title="Delete this entire batch and its students">
                                    Delete
                                </button>
                                <span class="tes-batch-chevron" aria-hidden="true">
                                    <span class="dashicons dashicons-arrow-down-alt2"></span>
                                </span>
                            </div>
                        </div>

                        <!-- Batch Body: 4 Phase Tabs + Active Phase Student List -->
                        <div class="tes-batch-body" style="<?php echo $is_expanded ? '' : 'display:none;'; ?>">
                            <!-- 4 Phase Tabs -->
                            <div class="tes-phase-tabs" role="tablist">
                                <?php foreach ($all_tabs as $tab_phase):
                                    $p_slug = tes_get_phase_slug($tab_phase);
                                    $p_cnt = isset($batch['phases'][$tab_phase]) ? count($batch['phases'][$tab_phase]) : 0;
                                    $is_active_tab = ($tab_phase === $default_phase);
                                ?>
                                    <button type="button"
                                            class="tes-phase-tab <?php echo esc_attr($p_slug); ?> <?php echo $is_active_tab ? 'active' : ''; ?>"
                                            data-phase-tab="<?php echo esc_attr($tab_phase); ?>"
                                            role="tab"
                                            aria-selected="<?php echo $is_active_tab ? 'true' : 'false'; ?>">
                                        <span class="tes-dot dot-<?php echo esc_attr($p_slug); ?>"></span>
                                        <span class="tes-tab-label"><?php echo esc_html($tab_phase); ?></span>
                                        <span class="tes-tab-count" data-count-phase="<?php echo esc_attr($tab_phase); ?>"><?php echo intval($p_cnt); ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>

                            <!-- Phase Content Panels -->
                            <?php foreach ($all_tabs as $tab_phase):
                                $p_slug = tes_get_phase_slug($tab_phase);
                                $phase_students = isset($batch['phases'][$tab_phase]) ? $batch['phases'][$tab_phase] : [];
                                $is_active_panel = ($tab_phase === $default_phase);
                            ?>
                                <div class="tes-phase-panel"
                                     data-phase-panel="<?php echo esc_attr($tab_phase); ?>"
                                     style="<?php echo $is_active_panel ? '' : 'display:none;'; ?>">

                                    <!-- Per-Phase Action Bar (Bulk Shift / Export / Delete) -->
                                    <form method="post" class="tes-phase-bulk-form">
                                        <input type="hidden" name="_wpnonce" value="<?php echo esc_attr($bulk_nonce); ?>">
                                        <div class="tes-phase-actionbar">
                                            <div class="tes-bulk-shift-wrap">
                                                <label class="tes-actionbar-label">Selected (<span class="tes-selected-count">0</span>):</label>
                                                <select name="bulk_target_phase" class="tes-bulk-target-phase">
                                                    <option value="">Shift to Phase...</option>
                                                    <?php foreach ($standard_phases as $sp):
                                                        if ($sp === $tab_phase) continue;
                                                    ?>
                                                        <option value="<?php echo esc_attr($sp); ?>"><?php echo esc_html($sp); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <button type="button" class="button button-primary tes-bulk-shift-btn" disabled>
                                                    Shift Selected &rarr;
                                                </button>
                                            </div>
                                            <div class="tes-bulk-right-actions">
                                                <button type="button" class="button tes-export-phase-csv" disabled>
                                                    <span class="dashicons dashicons-download" style="font-size:15px; width:15px; height:15px; vertical-align:middle; margin-top:-2px;"></span> Export CSV
                                                </button>
                                                <button type="submit" name="tes_bulk_action" value="delete" class="button tes-btn-danger-outline tes-bulk-delete-btn" disabled
                                                        onclick="return confirm('Are you sure you want to delete the selected students?');">
                                                    Delete Selected
                                                </button>
                                            </div>
                                        </div>

                                        <div class="tes-table-scroll">
                                            <table class="tes-modern-table">
                                                <thead>
                                                    <tr>
                                                        <th class="col-check"><input type="checkbox" class="tes-phase-select-all"></th>
                                                        <th>Student</th>
                                                        <th>Roll</th>
                                                        <th>Username</th>
                                                        <th>Class &amp; Session</th>
                                                        <th>Group</th>
                                                        <th>Password</th>
                                                        <th class="col-shift">Shift Phase</th>
                                                        <th class="col-actions">Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody class="tes-phase-tbody">
                                                    <tr class="tes-empty-row" style="<?php echo empty($phase_students) ? '' : 'display:none;'; ?>">
                                                        <td colspan="9">
                                                            <div class="tes-empty-state">
                                                                <span class="dashicons dashicons-id-alt"></span>
                                                                <div>No students in <strong><?php echo esc_html($tab_phase); ?></strong> of <strong><?php echo esc_html($batch_label); ?></strong>.</div>
                                                                <small>You can shift students here from another phase or add a new student above.</small>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                    <?php foreach ($phase_students as $student):
                                                        $initials = strtoupper(substr(trim($student->student_name), 0, 1));
                                                        if ($initials === '') $initials = 'S';
                                                        $is_hashed = (strpos($student->password, '$P$') === 0 || strpos($student->password, '$H$') === 0);
                                                        $display_pass = $is_hashed ? '(Hashed)' : $student->password;
                                                    ?>
                                                        <tr class="tes-student-row"
                                                            data-student-id="<?php echo esc_attr($student->id); ?>"
                                                            data-student-name="<?php echo esc_attr($student->student_name); ?>"
                                                            data-batch-key="<?php echo esc_attr($batch_key); ?>"
                                                            data-phase="<?php echo esc_attr($tab_phase); ?>"
                                                            data-username="<?php echo esc_attr($student->username); ?>"
                                                            data-email="<?php echo esc_attr($student->email); ?>"
                                                            data-password="<?php echo esc_attr($display_pass); ?>"
                                                            data-class="<?php echo esc_attr($student->class_name); ?>"
                                                            data-group="<?php echo esc_attr($student->group); ?>"
                                                            data-session="<?php echo esc_attr($student->session); ?>"
                                                            data-batch="<?php echo esc_attr($student->batch_name); ?>"
                                                            data-roll="<?php echo esc_attr($student->roll); ?>">
                                                            <td class="col-check">
                                                                <input type="checkbox" name="student_ids[]" class="tes-row-cb" value="<?php echo esc_attr($student->id); ?>">
                                                            </td>
                                                            <td>
                                                                <div class="tes-student-cell">
                                                                    <span class="tes-avatar <?php echo esc_attr($p_slug); ?>"><?php echo esc_html($initials); ?></span>
                                                                    <div>
                                                                        <div class="tes-student-name"><?php echo esc_html($student->student_name); ?></div>
                                                                        <?php if (!empty($student->email)): ?>
                                                                            <div class="tes-student-email"><?php echo esc_html($student->email); ?></div>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                </div>
                                                            </td>
                                                            <td><span class="tes-roll-pill"><?php echo esc_html($student->roll); ?></span></td>
                                                            <td><code class="tes-code"><?php echo esc_html($student->username); ?></code></td>
                                                            <td>
                                                                <div class="tes-class-text"><?php echo esc_html($student->class_name ?: '-'); ?></div>
                                                                <?php if (!empty($student->session)): ?>
                                                                    <div class="tes-session-text"><?php echo esc_html($student->session); ?></div>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td>
                                                                <?php if (!empty($student->group)): ?>
                                                                    <span class="tes-group-badge"><?php echo esc_html(stripos($student->group, 'group') === 0 ? $student->group : 'Group ' . $student->group); ?></span>
                                                                <?php else: ?>
                                                                    <span class="tes-muted">-</span>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td><code class="tes-code"><?php echo esc_html($display_pass); ?></code></td>
                                                            <td class="col-shift">
                                                                <div class="tes-inline-shift">
                                                                    <select class="tes-row-shift-select" aria-label="Select target phase">
                                                                        <?php foreach ($standard_phases as $sp):
                                                                            if ($sp === $tab_phase) continue;
                                                                        ?>
                                                                            <option value="<?php echo esc_attr($sp); ?>"><?php echo esc_html($sp); ?></option>
                                                                        <?php endforeach; ?>
                                                                    </select>
                                                                    <button type="button" class="button button-small tes-row-shift-btn" title="Shift student to selected phase">
                                                                        Shift &rarr;
                                                                    </button>
                                                                </div>
                                                            </td>
                                                            <td class="col-actions">
                                                                <a href="<?php echo esc_url(admin_url('admin.php?page=tes-students&action=edit&student_id=' . $student->id)); ?>"
                                                                   class="button button-small" title="Edit student">Edit</a>
                                                                <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=tes-students&action=delete&student_id=' . $student->id), 'tes_delete_student')); ?>"
                                                                   class="button button-small tes-btn-danger-outline"
                                                                   onclick="return confirm('Are you sure you want to delete this student?');"
                                                                   title="Delete student">Delete</a>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php
                    $b_idx++;
                endforeach;
                ?>
            </div>

            <!-- FLAT ALL STUDENTS TABLE VIEW (Optional Toggle) -->
            <div id="tes-table-view" class="tes-view-section" style="display:none;">
                <div class="tes-panel" style="padding:0; overflow:hidden;">
                    <form method="post">
                        <input type="hidden" name="_wpnonce" value="<?php echo esc_attr($bulk_nonce); ?>">
                        <div class="tes-phase-actionbar">
                            <div class="tes-bulk-shift-wrap">
                                <label class="tes-actionbar-label">Selected (<span id="tes-flat-selected-count">0</span>):</label>
                                <select name="bulk_target_phase" id="tes-flat-target-phase">
                                    <option value="">Shift to Phase...</option>
                                    <?php foreach ($standard_phases as $sp): ?>
                                        <option value="<?php echo esc_attr($sp); ?>"><?php echo esc_html($sp); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" name="tes_bulk_action" value="shift_phase" class="button button-primary" id="tes-flat-shift-btn" disabled>
                                    Shift Selected &rarr;
                                </button>
                            </div>
                            <div class="tes-bulk-right-actions">
                                <button type="button" id="tes-download-students-csv" class="button" disabled>Download Selected CSV</button>
                                <button type="submit" name="tes_bulk_action" value="delete" class="button tes-btn-danger-outline" id="tes-flat-delete-btn" disabled
                                        onclick="return confirm('Are you sure you want to delete the selected students?');">Delete Selected</button>
                            </div>
                        </div>

                        <div class="tes-table-scroll">
                            <table class="tes-modern-table" id="tes-students-table">
                                <thead>
                                    <tr>
                                        <th class="col-check"><input type="checkbox" id="cb-select-all-1"></th>
                                        <th>Student Name</th>
                                        <th>Username</th>
                                        <th>Email</th>
                                        <th>Password</th>
                                        <th>Class</th>
                                        <th>Group</th>
                                        <th>Session</th>
                                        <th>Batch</th>
                                        <th>Phase</th>
                                        <th>Roll</th>
                                        <th class="col-actions">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($students as $student):
                                        $p_label = $student->normalized_phase;
                                        $p_slug = tes_get_phase_slug($p_label);
                                        $is_hashed = (strpos($student->password, '$P$') === 0 || strpos($student->password, '$H$') === 0);
                                        $display_pass = $is_hashed ? '(Hidden/Hashed)' : $student->password;
                                    ?>
                                        <tr data-flat-student-id="<?php echo esc_attr($student->id); ?>">
                                            <td class="col-check"><input type="checkbox" name="student_ids[]" class="tes-flat-cb" value="<?php echo esc_attr($student->id); ?>"></td>
                                            <td><strong><?php echo esc_html($student->student_name); ?></strong></td>
                                            <td><code class="tes-code"><?php echo esc_html($student->username); ?></code></td>
                                            <td><?php echo esc_html($student->email); ?></td>
                                            <td><code class="tes-code"><?php echo esc_html($display_pass); ?></code></td>
                                            <td><?php echo esc_html($student->class_name); ?></td>
                                            <td><strong><?php echo esc_html($student->group ? $student->group : '-'); ?></strong></td>
                                            <td><?php echo esc_html($student->session); ?></td>
                                            <td><?php echo esc_html($student->batch_name ?: 'Unassigned'); ?></td>
                                            <td class="tes-flat-phase-cell">
                                                <span class="tes-mini-pill <?php echo esc_attr($p_slug); ?>"><?php echo esc_html($p_label); ?></span>
                                            </td>
                                            <td><span class="tes-roll-pill"><?php echo esc_html($student->roll); ?></span></td>
                                            <td class="col-actions">
                                                <a href="<?php echo esc_url(admin_url('admin.php?page=tes-students&action=edit&student_id=' . $student->id)); ?>" class="button button-small">Edit</a>
                                                <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=tes-students&action=delete&student_id=' . $student->id), 'tes_delete_student')); ?>"
                                                   class="button button-small tes-btn-danger-outline"
                                                   onclick="return confirm('Are you sure you want to delete this student?');">Delete</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </form>
                </div>
            </div>

        <?php else: ?>
            <div class="tes-panel" style="text-align:center; padding:40px 20px;">
                <span class="dashicons dashicons-groups" style="font-size:40px; width:40px; height:40px; color:#94a3b8; margin-bottom:10px;"></span>
                <h3 style="margin:0 0 6px; color:#1e293b;">No students found</h3>
                <p style="margin:0; color:#64748b;">
                    <?php echo $has_active_filter ? 'Try adjusting or resetting your filters above.' : 'Click "Add Student" or "Import CSV" to get started!'; ?>
                </p>
            </div>
        <?php endif; ?>

        <!-- Toast Notification -->
        <div id="tes-toast" class="tes-toast" role="status" aria-live="polite"></div>
    </div>

    <style>
        .tes-students-wrap {
            max-width: 1400px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
            margin-top: 16px;
        }
        .tes-page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 18px;
        }
        .tes-page-title {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 24px;
            font-weight: 700;
            color: #0f172a;
            margin: 0 0 4px;
            padding: 0;
        }
        .tes-page-title .dashicons {
            color: #2563eb;
            font-size: 26px;
            width: 26px;
            height: 26px;
        }
        .tes-page-subtitle {
            margin: 0;
            color: #64748b;
            font-size: 13.5px;
        }
        .tes-header-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .tes-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .tes-btn .dashicons {
            font-size: 16px;
            width: 16px;
            height: 16px;
        }
        .tes-btn-outline {
            background: #fff;
            border: 1px solid #cbd5e1;
            color: #1e293b;
        }
        .tes-btn-outline:hover {
            border-color: #2563eb;
            color: #2563eb;
            background: #f8fafc;
        }

        /* Summary Stats */
        .tes-stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 12px;
            margin-bottom: 18px;
        }
        .tes-stat-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 14px 16px;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
            border-top: 3px solid #cbd5e1;
        }
        .tes-stat-total { border-top-color: #0f172a; }
        .tes-stat-phase-1 { border-top-color: #2563eb; }
        .tes-stat-phase-2 { border-top-color: #7c3aed; }
        .tes-stat-phase-3 { border-top-color: #0d9488; }
        .tes-stat-phase-4 { border-top-color: #d97706; }
        .tes-stat-label {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 600;
            color: #475569;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .tes-stat-value {
            font-size: 26px;
            font-weight: 700;
            color: #0f172a;
            line-height: 1.2;
            margin: 4px 0 2px;
        }
        .tes-stat-sub {
            font-size: 12px;
            color: #94a3b8;
        }

        /* Color Dots */
        .tes-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            flex-shrink: 0;
        }
        .dot-phase-1 { background: #2563eb; }
        .dot-phase-2 { background: #7c3aed; }
        .dot-phase-3 { background: #0d9488; }
        .dot-phase-4 { background: #d97706; }
        .dot-phase-other { background: #64748b; }

        /* Panels */
        .tes-panel {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 18px 20px;
            margin-bottom: 16px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
        }
        .tes-panel-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 14px;
            padding-bottom: 10px;
            border-bottom: 1px solid #f1f5f9;
        }
        .tes-panel-header h2 {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            color: #0f172a;
        }

        /* Add/Edit Form */
        .tes-horizontal-form {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(185px, 1fr));
            gap: 12px 14px;
            align-items: end;
        }
        .tes-form-group {
            display: flex;
            flex-direction: column;
        }
        .tes-form-group label {
            font-weight: 600;
            margin-bottom: 5px;
            font-size: 12px;
            color: #334155;
        }
        .tes-form-group input[type="text"],
        .tes-form-group input[type="email"],
        .tes-form-group select {
            width: 100%;
            max-width: 100%;
            padding: 7px 10px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 13px;
            height: 36px;
            box-sizing: border-box;
        }
        .tes-form-actions {
            display: flex;
            gap: 8px;
            align-items: center;
            grid-column: span 2;
        }

        /* Toolbar */
        .tes-toolbar-panel {
            padding: 14px 16px;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .tes-filter-form {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
        }
        .tes-search-box {
            position: relative;
            flex: 1;
            min-width: 220px;
        }
        .tes-search-box .dashicons {
            position: absolute;
            left: 10px;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            font-size: 16px;
            width: 16px;
            height: 16px;
        }
        .tes-search-box input {
            width: 100%;
            padding: 6px 10px 6px 32px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            height: 34px;
            font-size: 13px;
        }
        .tes-filter-form select {
            height: 34px;
            border-radius: 6px;
            border-color: #cbd5e1;
            font-size: 13px;
            min-width: 125px;
        }
        .tes-view-controls {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            padding-top: 10px;
            border-top: 1px solid #f1f5f9;
        }
        .tes-segmented-control {
            display: inline-flex;
            background: #f1f5f9;
            padding: 3px;
            border-radius: 8px;
            gap: 2px;
        }
        .tes-seg-btn {
            border: none;
            background: transparent;
            color: #475569;
            font-size: 12.5px;
            font-weight: 600;
            padding: 6px 12px;
            border-radius: 6px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.15s;
        }
        .tes-seg-btn .dashicons {
            font-size: 15px;
            width: 15px;
            height: 15px;
        }
        .tes-seg-btn.active {
            background: #fff;
            color: #0f172a;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08);
        }
        .tes-accordion-controls {
            display: flex;
            gap: 6px;
        }

        /* Batch Cards */
        .tes-batch-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            margin-bottom: 14px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .tes-batch-card.is-open {
            border-color: #93c5fd;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.07);
        }
        .tes-batch-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding: 15px 18px;
            cursor: pointer;
            user-select: none;
            background: #fff;
            transition: background 0.15s;
            flex-wrap: wrap;
        }
        .tes-batch-header:hover {
            background: #f8fafc;
        }
        .tes-batch-card.is-open .tes-batch-header {
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
        }
        .tes-batch-title-group {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .tes-batch-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: linear-gradient(135deg, #2563eb, #1d4ed8);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .tes-batch-icon .dashicons {
            font-size: 20px;
            width: 20px;
            height: 20px;
        }
        .tes-batch-name {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            color: #0f172a;
        }
        .tes-batch-meta {
            font-size: 12.5px;
            color: #64748b;
        }
        .tes-batch-phase-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-left: auto;
        }
        .tes-mini-pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11.5px;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 999px;
            border: 1px solid transparent;
            white-space: nowrap;
        }
        .tes-mini-pill.phase-1 { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; }
        .tes-mini-pill.phase-2 { background: #f5f3ff; color: #6d28d9; border-color: #ddd6fe; }
        .tes-mini-pill.phase-3 { background: #f0fdfa; color: #0f766e; border-color: #99f6e4; }
        .tes-mini-pill.phase-4 { background: #fffbeb; color: #b45309; border-color: #fde68a; }
        .tes-mini-pill.phase-other { background: #f1f5f9; color: #475569; border-color: #cbd5e1; }
        .tes-mini-pill.is-empty { opacity: 0.55; }

        .tes-batch-chevron {
            width: 30px;
            height: 30px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f1f5f9;
            color: #475569;
            transition: transform 0.2s ease, background 0.15s;
        }
        .tes-batch-card.is-open .tes-batch-chevron {
            transform: rotate(180deg);
            background: #dbeafe;
            color: #1d4ed8;
        }

        /* 4 Phase Tabs */
        .tes-phase-tabs {
            display: flex;
            gap: 6px;
            padding: 12px 16px 0;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            overflow-x: auto;
        }
        .tes-phase-tab {
            border: 1px solid transparent;
            border-bottom: none;
            background: transparent;
            padding: 10px 16px;
            border-radius: 8px 8px 0 0;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            font-size: 13px;
            font-weight: 600;
            color: #475569;
            white-space: nowrap;
            position: relative;
            top: 1px;
            transition: all 0.15s;
        }
        .tes-phase-tab:hover {
            background: #fff;
            color: #0f172a;
        }
        .tes-phase-tab.active {
            background: #fff;
            color: #0f172a;
            border-color: #e2e8f0;
            border-bottom: 1px solid #fff;
        }
        .tes-phase-tab.active.phase-1 { border-top: 3px solid #2563eb; color: #1d4ed8; }
        .tes-phase-tab.active.phase-2 { border-top: 3px solid #7c3aed; color: #6d28d9; }
        .tes-phase-tab.active.phase-3 { border-top: 3px solid #0d9488; color: #0f766e; }
        .tes-phase-tab.active.phase-4 { border-top: 3px solid #d97706; color: #b45309; }
        .tes-phase-tab.active.phase-other { border-top: 3px solid #64748b; }
        .tes-tab-count {
            background: #e2e8f0;
            color: #334155;
            font-size: 11px;
            font-weight: 700;
            padding: 1px 7px;
            border-radius: 999px;
            min-width: 18px;
            text-align: center;
        }
        .tes-phase-tab.active.phase-1 .tes-tab-count { background: #dbeafe; color: #1d4ed8; }
        .tes-phase-tab.active.phase-2 .tes-tab-count { background: #ede9fe; color: #6d28d9; }
        .tes-phase-tab.active.phase-3 .tes-tab-count { background: #ccfbf1; color: #0f766e; }
        .tes-phase-tab.active.phase-4 .tes-tab-count { background: #fef3c7; color: #b45309; }

        /* Action Bar inside each Phase */
        .tes-phase-actionbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            padding: 10px 16px;
            background: #fcfcfd;
            border-bottom: 1px solid #f1f5f9;
        }
        .tes-bulk-shift-wrap,
        .tes-bulk-right-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .tes-actionbar-label {
            font-size: 12.5px;
            font-weight: 600;
            color: #475569;
        }
        .tes-bulk-target-phase {
            height: 30px;
            font-size: 12.5px;
            border-radius: 6px;
            border-color: #cbd5e1;
        }

        /* Modern Table */
        .tes-table-scroll {
            overflow-x: auto;
        }
        .tes-modern-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        .tes-modern-table thead th {
            background: #f8fafc;
            color: #475569;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 10px 12px;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
            white-space: nowrap;
        }
        .tes-modern-table tbody td {
            padding: 10px 12px;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
            color: #1e293b;
        }
        .tes-modern-table tbody tr:hover {
            background: #f8fafc;
        }
        .tes-modern-table .col-check {
            width: 36px;
            text-align: center;
        }
        .tes-modern-table .col-shift {
            white-space: nowrap;
        }
        .tes-modern-table .col-actions {
            white-space: nowrap;
            text-align: right;
        }
        .tes-student-cell {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .tes-avatar {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
            font-weight: 700;
            flex-shrink: 0;
        }
        .tes-avatar.phase-1 { background: #dbeafe; color: #1d4ed8; }
        .tes-avatar.phase-2 { background: #ede9fe; color: #6d28d9; }
        .tes-avatar.phase-3 { background: #ccfbf1; color: #0f766e; }
        .tes-avatar.phase-4 { background: #fef3c7; color: #b45309; }
        .tes-avatar.phase-other { background: #e2e8f0; color: #475569; }
        .tes-student-name {
            font-weight: 600;
            color: #0f172a;
        }
        .tes-student-email {
            font-size: 11.5px;
            color: #64748b;
        }
        .tes-roll-pill {
            display: inline-block;
            background: #f1f5f9;
            color: #0f172a;
            font-weight: 700;
            font-size: 12px;
            padding: 2px 8px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
        }
        .tes-code {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 12px;
            color: #334155;
        }
        .tes-class-text {
            font-weight: 500;
            color: #1e293b;
        }
        .tes-session-text {
            font-size: 11.5px;
            color: #64748b;
        }
        .tes-group-badge {
            display: inline-block;
            background: #e0f2fe;
            color: #0369a1;
            border: 1px solid #bae6fd;
            font-size: 11.5px;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 999px;
            white-space: nowrap;
        }
        .tes-muted { color: #94a3b8; }

        /* Inline Shift Control */
        .tes-inline-shift {
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .tes-row-shift-select {
            height: 28px;
            font-size: 12px;
            padding: 0 22px 0 6px;
            border-radius: 5px;
            border-color: #cbd5e1;
            min-width: 96px;
        }
        .tes-row-shift-btn {
            font-weight: 600 !important;
            color: #1d4ed8 !important;
            border-color: #93c5fd !important;
            background: #eff6ff !important;
        }
        .tes-row-shift-btn:hover {
            background: #2563eb !important;
            color: #fff !important;
            border-color: #2563eb !important;
        }
        .tes-btn-danger-outline {
            color: #b91c1c !important;
            border-color: #fca5a5 !important;
            background: #fff !important;
        }
        .tes-btn-danger-outline:hover {
            background: #dc2626 !important;
            color: #fff !important;
            border-color: #dc2626 !important;
        }
        .tes-btn-danger-outline:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        /* Empty State */
        .tes-empty-state {
            text-align: center;
            padding: 28px 16px;
            color: #64748b;
        }
        .tes-empty-state .dashicons {
            font-size: 28px;
            width: 28px;
            height: 28px;
            color: #94a3b8;
            margin-bottom: 6px;
        }
        .tes-empty-state small {
            display: block;
            margin-top: 4px;
            color: #94a3b8;
        }

        /* Toast */
        .tes-toast {
            position: fixed;
            bottom: 24px;
            right: 24px;
            background: #0f172a;
            color: #fff;
            padding: 12px 18px;
            border-radius: 10px;
            font-size: 13.5px;
            font-weight: 600;
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.25);
            z-index: 99999;
            opacity: 0;
            transform: translateY(12px);
            pointer-events: none;
            transition: all 0.25s ease;
        }
        .tes-toast.show {
            opacity: 1;
            transform: translateY(0);
        }
        .tes-toast.success { background: #15803d; }
        .tes-toast.error { background: #b91c1c; }

        /* Row highlight after shift */
        tr.tes-row-highlight {
            animation: tesHighlightFade 2s ease;
        }
        @keyframes tesHighlightFade {
            0% { background-color: #dcfce7; }
            100% { background-color: transparent; }
        }
        .tes-batch-card.is-archived { border-color: #cbd5e1; background: #fcfcfd; }
        .tes-batch-card.is-archived .tes-batch-icon { background: linear-gradient(135deg, #64748b, #475569); }
        .tes-p4-ready { display:inline-flex; align-items:center; background:#dcfce7; color:#15803d; border:1px solid #86efac; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; }
        .tes-arch-badge { display:inline-flex; align-items:center; background:#e2e8f0; color:#334155; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; }
        .tes-archive-batch-btn { color:#92400e !important; border-color:#fcd34d !important; background:#fffbeb !important; font-weight:600 !important; }
        .tes-archive-batch-btn:hover { background:#d97706 !important; color:#fff !important; border-color:#d97706 !important; }
        .tes-restore-batch-btn { color:#15803d !important; border-color:#86efac !important; background:#f0fdf4 !important; font-weight:600 !important; }
        .tes-restore-batch-btn:hover { background:#16a34a !important; color:#fff !important; border-color:#16a34a !important; }
        .tes-batch-bulkbar {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 10px 16px;
            margin-bottom: 12px;
        }
        .tes-batch-select-all-label {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            font-size: 13px;
            font-weight: 600;
            color: #1e293b;
            cursor: pointer;
        }
        .tes-batch-select-all-label input { margin: 0; width: 16px; height: 16px; accent-color: #dc2626; }
        .tes-batch-bulk-meta {
            font-size: 12.5px;
            color: #64748b;
            margin-right: auto;
        }
        .tes-batch-card.is-selected {
            border-color: #fca5a5;
            box-shadow: 0 0 0 2px rgba(220, 38, 38, 0.12);
        }
    </style>

    <script type="text/javascript">
    function toggleNewClass(select) {
        var input = document.getElementById('new_class');
        if (!input) return;
        if (select.value === 'new_class') {
            input.style.display = 'block';
            input.required = true;
        } else {
            input.style.display = 'none';
            input.required = false;
        }
    }

    jQuery(document).ready(function($) {
        var standardPhases = <?php echo wp_json_encode($standard_phases); ?>;
        var shiftNonce = <?php echo wp_json_encode($shift_nonce); ?>;
        var toastTimer = null;

        function showToast(msg, type) {
            var $t = $('#tes-toast');
            $t.removeClass('success error').addClass(type || 'success').text(msg).addClass('show');
            if (toastTimer) clearTimeout(toastTimer);
            toastTimer = setTimeout(function() {
                $t.removeClass('show');
            }, 3500);
        }

        function phaseSlug(label) {
            switch (label) {
                case 'Phase-I':   return 'phase-1';
                case 'Phase-II':  return 'phase-2';
                case 'Phase-III': return 'phase-3';
                case 'Phase-IV':  return 'phase-4';
                default:          return 'phase-other';
            }
        }

        // Toggle Add / Import panels
        $('#tes-toggle-add-form').on('click', function() {
            $('#tes-import-panel').slideUp(180);
            $('#tes-add-student-panel').slideToggle(200);
        });
        $('#tes-toggle-import-form').on('click', function() {
            $('#tes-add-student-panel').slideUp(180);
            $('#tes-import-panel').slideToggle(200);
        });

        // View Switcher (Batch & Phase View vs All Students Table vs Archive)
        var archiveNonce = <?php echo wp_json_encode(wp_create_nonce('tes_batch_archive_nonce')); ?>;

        function refreshArchiveFilter() {
            var archCnt = $('.tes-batch-card[data-archived="1"]').length;
            $('.tes-archive-tab-count').text(archCnt);
            var curView = $('.tes-seg-btn.active').data('view') || 'batch';
            if (curView === 'batch') {
                $('.tes-batch-card[data-archived="0"]').show();
                $('.tes-batch-card[data-archived="1"]').hide();
            } else if (curView === 'archive') {
                $('.tes-batch-card[data-archived="0"]').hide();
                $('.tes-batch-card[data-archived="1"]').show();
            }
        }
        refreshArchiveFilter();

        $('.tes-seg-btn').on('click', function() {
            var view = $(this).data('view');
            $('.tes-seg-btn').removeClass('active');
            $(this).addClass('active');
            if (view === 'batch' || view === 'archive') {
                $('#tes-table-view').hide();
                $('#tes-batch-view').show();
                $('#tes-batch-global-controls').show();
                refreshArchiveFilter();
            } else {
                $('#tes-batch-view').hide();
                $('#tes-table-view').show();
                $('#tes-batch-global-controls').hide();
            }
            try { sessionStorage.setItem('tes_students_view', view); } catch(e) {}
        });

        $(document).on('click', '.tes-archive-batch-btn', function(e) {
            e.stopPropagation();
            var $btn = $(this), batchName = $btn.data('batch-name'), $card = $btn.closest('.tes-batch-card');
            if (!batchName || !confirm('Move batch "' + batchName + '" to Archive?\nYou can view and restore it anytime from the Archive tab.')) return;
            $btn.prop('disabled', true).text('Archiving...');
            $.post(ajaxurl, { action: 'tes_archive_batch', nonce: archiveNonce, batch_name: batchName }, function(res) {
                if (res.success) {
                    $card.attr('data-archived', '1').addClass('is-archived').removeClass('is-open');
                    $card.find('.tes-batch-body').hide();
                    $card.find('.tes-p4-ready').remove();
                    $card.find('.tes-batch-name').after('<span class="tes-arch-badge">Archived &middot; ' + $('<div>').text(res.data.archived_at || '').html() + '</span>');
                    $btn.replaceWith('<button type="button" class="button button-small tes-restore-batch-btn" data-batch-name="' + $('<div>').text(batchName).html() + '">&#8634; Restore</button>');
                    refreshArchiveFilter();
                    showToast(res.data.message || 'Batch archived.', 'success');
                } else {
                    $btn.prop('disabled', false).text('Archive');
                    showToast(res.data || 'Could not archive batch.', 'error');
                }
            }, 'json');
        });

        $(document).on('click', '.tes-restore-batch-btn', function(e) {
            e.stopPropagation();
            var $btn = $(this), batchName = $btn.data('batch-name'), $card = $btn.closest('.tes-batch-card');
            if (!batchName || !confirm('Restore batch "' + batchName + '" back to Active?')) return;
            $btn.prop('disabled', true).text('Restoring...');
            $.post(ajaxurl, { action: 'tes_restore_batch', nonce: archiveNonce, batch_name: batchName }, function(res) {
                if (res.success) {
                    $card.attr('data-archived', '0').removeClass('is-archived is-open');
                    $card.find('.tes-batch-body').hide();
                    $card.find('.tes-arch-badge').remove();
                    $btn.replaceWith('<button type="button" class="button button-small tes-archive-batch-btn" data-batch-name="' + $('<div>').text(batchName).html() + '">Archive</button>');
                    refreshArchiveFilter();
                    showToast(res.data.message || 'Batch restored.', 'success');
                } else {
                    $btn.prop('disabled', false).html('&#8634; Restore');
                    showToast(res.data || 'Could not restore batch.', 'error');
                }
            }, 'json');
        });

        // Restore saved view mode
        try {
            var savedView = sessionStorage.getItem('tes_students_view');
            if (savedView === 'table') {
                $('.tes-seg-btn[data-view="table"]').trigger('click');
            }
        } catch(e) {}

        // Multi-Batch Select & Delete
        function updateBatchBulkBar() {
            var $visibleCards = $('.tes-batch-card:visible');
            var $checked = $visibleCards.find('.tes-batch-checkbox:checked');
            var batchCnt = $checked.length;
            var studentSum = 0;
            $checked.each(function() {
                studentSum += parseInt($(this).data('student-count'), 10) || 0;
                $(this).closest('.tes-batch-card').addClass('is-selected');
            });
            $('.tes-batch-checkbox:not(:checked)').each(function() {
                $(this).closest('.tes-batch-card').removeClass('is-selected');
            });

            var totalVisible = $visibleCards.find('.tes-batch-checkbox').length;
            $('#tes-select-all-batches').prop('checked', totalVisible > 0 && batchCnt === totalVisible);
            $('#tes-batch-selected-summary').text(
                batchCnt > 0
                    ? batchCnt + ' batch(es) selected (' + studentSum + ' students)'
                    : '0 batches selected'
            );
            $('#tes-delete-selected-batches-btn').prop('disabled', batchCnt === 0);
        }

        function submitBatchDelete(batchNames, studentSum) {
            if (!batchNames.length) return;
            var msg = batchNames.length === 1
                ? 'Are you sure you want to permanently delete batch "' + batchNames[0] + '" and all ' + studentSum + ' student(s) inside it?\n\nThis action cannot be undone.'
                : 'Are you sure you want to permanently delete ' + batchNames.length + ' selected batches and all ' + studentSum + ' student(s) inside them?\n\nThis action cannot be undone.';
            if (!confirm(msg)) return;

            var $container = $('#tes-bulk-delete-batches-inputs').empty();
            batchNames.forEach(function(name) {
                $('<input>', { type: 'hidden', name: 'delete_batch_names[]', value: name }).appendTo($container);
            });
            $('#tes-bulk-delete-batches-form').trigger('submit');
        }

        $(document).on('click', '.tes-batch-checkbox, .tes-delete-single-batch-btn', function(e) {
            e.stopPropagation();
        });

        $(document).on('change', '.tes-batch-checkbox', updateBatchBulkBar);

        $('#tes-select-all-batches').on('change', function() {
            var checked = this.checked;
            $('.tes-batch-card:visible .tes-batch-checkbox').prop('checked', checked);
            updateBatchBulkBar();
        });

        $('#tes-delete-selected-batches-btn').on('click', function() {
            var names = [];
            var studentSum = 0;
            $('.tes-batch-card:visible .tes-batch-checkbox:checked').each(function() {
                names.push($(this).val());
                studentSum += parseInt($(this).data('student-count'), 10) || 0;
            });
            submitBatchDelete(names, studentSum);
        });

        $(document).on('click', '.tes-delete-single-batch-btn', function() {
            var name = $(this).data('batch-name');
            var count = parseInt($(this).data('student-count'), 10) || 0;
            submitBatchDelete([name], count);
        });

        // Accordion: Click Batch Header to open/close Phases
        $(document).on('click', '.tes-batch-header', function(e) {
            if ($(e.target).closest('.tes-batch-checkbox, .tes-delete-single-batch-btn, .tes-archive-batch-btn, .tes-restore-batch-btn').length) {
                return;
            }
            var $card = $(this).closest('.tes-batch-card');
            var isOpen = $card.hasClass('is-open');
            $card.toggleClass('is-open', !isOpen);
            $(this).attr('aria-expanded', !isOpen ? 'true' : 'false');
            $card.find('.tes-batch-body').slideToggle(220);
            try {
                if (!isOpen) {
                    sessionStorage.setItem('tes_open_batch', $card.data('batch-name'));
                } else if (sessionStorage.getItem('tes_open_batch') === $card.data('batch-name')) {
                    sessionStorage.removeItem('tes_open_batch');
                }
            } catch(e) {}
        });

        // Keyboard accessibility for batch header
        $(document).on('keydown', '.tes-batch-header', function(e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                $(this).trigger('click');
            }
        });

        // Expand All / Collapse All
        $('#tes-expand-all').on('click', function() {
            $('.tes-batch-card').addClass('is-open').find('.tes-batch-header').attr('aria-expanded', 'true');
            $('.tes-batch-body').slideDown(180);
        });
        $('#tes-collapse-all').on('click', function() {
            $('.tes-batch-card').removeClass('is-open').find('.tes-batch-header').attr('aria-expanded', 'false');
            $('.tes-batch-body').slideUp(180);
        });

        // Phase Tab Switching inside a Batch
        $(document).on('click', '.tes-phase-tab', function() {
            var $tab = $(this);
            var targetPhase = $tab.data('phase-tab');
            var $card = $tab.closest('.tes-batch-card');

            $card.find('.tes-phase-tab').removeClass('active').attr('aria-selected', 'false');
            $tab.addClass('active').attr('aria-selected', 'true');

            $card.find('.tes-phase-panel').hide();
            $card.find('.tes-phase-panel[data-phase-panel="' + targetPhase + '"]').fadeIn(150);

            try {
                sessionStorage.setItem('tes_open_batch', $card.data('batch-name'));
                sessionStorage.setItem('tes_open_phase_' + $card.data('batch-name'), targetPhase);
            } catch(e) {}
        });

        // Restore last opened batch & phase if no filter forced them open
        <?php if (!$has_active_filter): ?>
        try {
            var lastBatch = sessionStorage.getItem('tes_open_batch');
            if (lastBatch) {
                var $targetCard = $('.tes-batch-card').filter(function() {
                    return $(this).data('batch-name') === lastBatch;
                });
                if ($targetCard.length) {
                    $targetCard.addClass('is-open').find('.tes-batch-header').attr('aria-expanded', 'true');
                    $targetCard.find('.tes-batch-body').show();
                    var lastPhase = sessionStorage.getItem('tes_open_phase_' + lastBatch);
                    if (lastPhase) {
                        var $phaseTab = $targetCard.find('.tes-phase-tab[data-phase-tab="' + lastPhase + '"]');
                        if ($phaseTab.length) {
                            $phaseTab.trigger('click');
                        }
                    }
                }
            }
        } catch(e) {}
        <?php endif; ?>

        // Update Per-Phase Bulk Toolbar State
        function updatePhaseToolbar($panel) {
            var checked = $panel.find('.tes-row-cb:checked').length;
            $panel.find('.tes-selected-count').text(checked);
            $panel.find('.tes-bulk-shift-btn').prop('disabled', checked === 0 || !$panel.find('.tes-bulk-target-phase').val());
            $panel.find('.tes-export-phase-csv').prop('disabled', checked === 0);
            $panel.find('.tes-bulk-delete-btn').prop('disabled', checked === 0);
        }

        $(document).on('change', '.tes-row-cb', function() {
            var $panel = $(this).closest('.tes-phase-panel');
            var total = $panel.find('.tes-row-cb').length;
            var checked = $panel.find('.tes-row-cb:checked').length;
            $panel.find('.tes-phase-select-all').prop('checked', total > 0 && checked === total);
            updatePhaseToolbar($panel);
        });

        $(document).on('change', '.tes-phase-select-all', function() {
            var isChecked = this.checked;
            var $panel = $(this).closest('.tes-phase-panel');
            $panel.find('.tes-row-cb').prop('checked', isChecked);
            updatePhaseToolbar($panel);
        });

        $(document).on('change', '.tes-bulk-target-phase', function() {
            updatePhaseToolbar($(this).closest('.tes-phase-panel'));
        });

        // Recalculate all counts inside a Batch and Top Summary Stats
        function refreshCounts($card) {
            var batchTotal = 0;
            var extraTotal = 0;

            $card.find('.tes-phase-panel').each(function() {
                var $p = $(this);
                var pName = $p.data('phase-panel');
                var cnt = $p.find('tr.tes-student-row').length;
                batchTotal += cnt;

                $card.find('.tes-tab-count[data-count-phase="' + pName + '"]').text(cnt);
                var $pill = $card.find('.tes-mini-pill[data-pill-phase="' + pName + '"]');
                if ($pill.length) {
                    $pill.find('strong').text(cnt);
                    $pill.toggleClass('is-empty', cnt === 0);
                } else {
                    extraTotal += cnt;
                }

                // Toggle empty row
                $p.find('tr.tes-empty-row').toggle(cnt === 0);
                updatePhaseToolbar($p);
            });

            $card.find('.tes-batch-total-count').text(batchTotal);
            var $extraPill = $card.find('.tes-mini-pill[data-pill-extra="1"]');
            if ($extraPill.length) {
                $extraPill.find('strong').text(extraTotal);
                $extraPill.toggle(extraTotal > 0);
            }

            // Refresh global summary stats
            var sCounts = { 'Phase-I': 0, 'Phase-II': 0, 'Phase-III': 0, 'Phase-IV': 0 };
            var grandTotal = 0;
            $('.tes-phase-panel').each(function() {
                var pName = $(this).data('phase-panel');
                var cnt = $(this).find('tr.tes-student-row').length;
                grandTotal += cnt;
                if (Object.prototype.hasOwnProperty.call(sCounts, pName)) {
                    sCounts[pName] += cnt;
                }
            });
            $('#tes-stat-total').text(grandTotal);
            $('#tes-stat-phase-1').text(sCounts['Phase-I']);
            $('#tes-stat-phase-2').text(sCounts['Phase-II']);
            $('#tes-stat-phase-3').text(sCounts['Phase-III']);
            $('#tes-stat-phase-4').text(sCounts['Phase-IV']);
        }

        // Move a student row cleanly into target phase panel within same batch
        function moveRowToPhase($row, $card, targetPhase) {
            var $targetPanel = $card.find('.tes-phase-panel[data-phase-panel="' + targetPhase + '"]');
            if (!$targetPanel.length) return;

            var newSlug = phaseSlug(targetPhase);
            var studentId = $row.data('student-id');

            // Update row metadata & styles
            $row.attr('data-phase', targetPhase).data('phase', targetPhase);
            $row.find('.tes-row-cb').prop('checked', false);
            $row.find('.tes-avatar').removeClass('phase-1 phase-2 phase-3 phase-4 phase-other').addClass(newSlug);

            // Rebuild inline shift dropdown options excluding targetPhase
            var $sel = $row.find('.tes-row-shift-select');
            var opts = '';
            standardPhases.forEach(function(sp) {
                if (sp !== targetPhase) {
                    opts += '<option value="' + sp + '">' + sp + '</option>';
                }
            });
            $sel.html(opts);

            // Move row to target tbody
            $row.hide();
            $targetPanel.find('.tes-phase-tbody').append($row);
            $row.fadeIn(200).addClass('tes-row-highlight');
            setTimeout(function() { $row.removeClass('tes-row-highlight'); }, 2100);

            // Also update Flat Table View badge
            var $flatCell = $('tr[data-flat-student-id="' + studentId + '"] .tes-flat-phase-cell');
            if ($flatCell.length) {
                $flatCell.html('<span class="tes-mini-pill ' + newSlug + '">' + $('<div>').text(targetPhase).html() + '</span>');
            }
        }

        // Execute AJAX shift for 1 or more rows
        function executeShift($rows, targetPhase, $card, $triggerBtn) {
            var ids = [];
            $rows.each(function() {
                ids.push($(this).data('student-id'));
            });
            if (!ids.length || !targetPhase) return;

            var origText = $triggerBtn.text();
            $triggerBtn.prop('disabled', true).text('Shifting...');

            $.ajax({
                url: ajaxurl,
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'tes_shift_student_phase',
                    nonce: shiftNonce,
                    student_ids: ids,
                    target_phase: targetPhase
                },
                success: function(response) {
                    $triggerBtn.prop('disabled', false).text(origText);
                    if (response.success) {
                        $rows.each(function() {
                            moveRowToPhase($(this), $card, targetPhase);
                        });
                        $card.find('.tes-phase-select-all').prop('checked', false);
                        refreshCounts($card);
                        showToast(response.data.message || 'Student phase updated.', 'success');
                    } else {
                        showToast(response.data || 'Could not shift student phase.', 'error');
                    }
                },
                error: function() {
                    $triggerBtn.prop('disabled', false).text(origText);
                    showToast('Server error while shifting phase. Please try again.', 'error');
                }
            });
        }

        // Single Row Inline Shift Button
        $(document).on('click', '.tes-row-shift-btn', function() {
            var $btn = $(this);
            var $row = $btn.closest('tr.tes-student-row');
            var $card = $btn.closest('.tes-batch-card');
            var targetPhase = $row.find('.tes-row-shift-select').val();
            var studentName = $row.data('student-name');
            var currentPhase = $row.data('phase');

            if (!targetPhase || targetPhase === currentPhase) return;
            if (!confirm('Shift "' + studentName + '" from ' + currentPhase + ' to ' + targetPhase + '?')) return;

            executeShift($row, targetPhase, $card, $btn);
        });

        // Bulk Shift Selected Students inside a Phase
        $(document).on('click', '.tes-bulk-shift-btn', function() {
            var $btn = $(this);
            var $panel = $btn.closest('.tes-phase-panel');
            var $card = $btn.closest('.tes-batch-card');
            var targetPhase = $panel.find('.tes-bulk-target-phase').val();
            var currentPhase = $panel.data('phase-panel');
            var $checkedRows = $panel.find('.tes-row-cb:checked').closest('tr.tes-student-row');

            if (!$checkedRows.length || !targetPhase) {
                showToast('Select students and a target phase first.', 'error');
                return;
            }
            if (!confirm('Shift ' + $checkedRows.length + ' selected student(s) from ' + currentPhase + ' to ' + targetPhase + '?')) return;

            executeShift($checkedRows, targetPhase, $card, $btn);
            $panel.find('.tes-bulk-target-phase').val('');
        });

        // Helper: Export CSV from row data attributes
        function exportRowsCsv($rows, filename) {
            var csv = [];
            var header = ["Student Name", "Username", "Email", "Password", "Class", "Group", "Session", "Batch", "Phase", "Roll"];
            csv.push(header.join(","));

            $rows.each(function() {
                var $r = $(this);
                var rowData = [
                    $r.data('student-name'),
                    $r.data('username'),
                    $r.data('email'),
                    $r.data('password'),
                    $r.data('class'),
                    $r.data('group'),
                    $r.data('session'),
                    $r.data('batch'),
                    $r.data('phase'),
                    $r.data('roll')
                ].map(function(val) {
                    return '"' + String(val === undefined || val === null ? '' : val).replace(/"/g, '""') + '"';
                });
                csv.push(rowData.join(","));
            });

            var csvFile = new Blob(["\uFEFF" + csv.join("\r\n")], { type: "text/csv;charset=utf-8" });
            var link = document.createElement("a");
            link.download = filename;
            link.href = window.URL.createObjectURL(csvFile);
            link.style.display = "none";
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        // Export Selected CSV inside a Phase
        $(document).on('click', '.tes-export-phase-csv', function() {
            var $panel = $(this).closest('.tes-phase-panel');
            var $rows = $panel.find('.tes-row-cb:checked').closest('tr.tes-student-row');
            if (!$rows.length) {
                alert('Please select at least one student.');
                return;
            }
            var batchName = $(this).closest('.tes-batch-card').data('batch-name');
            var phaseName = $panel.data('phase-panel');
            var safeName = (batchName + '_' + phaseName).replace(/[^a-zA-Z0-9_-]/g, '_');
            exportRowsCsv($rows, 'students_' + safeName + '.csv');
        });

        // Flat Table View Controls
        function updateFlatToolbar() {
            var checked = $('.tes-flat-cb:checked').length;
            $('#tes-flat-selected-count').text(checked);
            $('#tes-download-students-csv').prop('disabled', checked === 0).text(checked > 0 ? 'Download Selected CSV (' + checked + ')' : 'Download Selected CSV');
            $('#tes-flat-delete-btn').prop('disabled', checked === 0);
            $('#tes-flat-shift-btn').prop('disabled', checked === 0 || !$('#tes-flat-target-phase').val());
        }
        $(document).on('change', '.tes-flat-cb', updateFlatToolbar);
        $(document).on('change', '#tes-flat-target-phase', updateFlatToolbar);
        $('#cb-select-all-1').on('click', function() {
            $('.tes-flat-cb').prop('checked', this.checked);
            updateFlatToolbar();
        });
        $('#tes-download-students-csv').on('click', function() {
            var csv = [];
            var header = ["Student Name", "Username", "Email", "Password", "Class", "Group", "Session", "Batch", "Phase", "Roll"];
            csv.push(header.join(","));
            $('#tes-students-table tbody tr').each(function() {
                var $row = $(this);
                if ($row.find('.tes-flat-cb').is(':checked')) {
                    var rowData = [];
                    $row.find('td').each(function(index) {
                        if (index > 0 && index <= header.length) {
                            rowData.push('"' + $(this).text().trim().replace(/"/g, '""') + '"');
                        }
                    });
                    csv.push(rowData.join(","));
                }
            });
            if (csv.length <= 1) {
                alert('Please select at least one student.');
                return;
            }
            var csvFile = new Blob(["\uFEFF" + csv.join("\r\n")], { type: "text/csv;charset=utf-8" });
            var downloadLink = document.createElement("a");
            downloadLink.download = "students_list.csv";
            downloadLink.href = window.URL.createObjectURL(csvFile);
            downloadLink.style.display = "none";
            document.body.appendChild(downloadLink);
            downloadLink.click();
            document.body.removeChild(downloadLink);
        });

        // CSV Import Form Handler
        $('#tes-import-form').on('submit', function(e) {
            e.preventDefault();
            var form = $(this);
            var formData = new FormData(this);
            formData.append('action', 'tes_import_students');

            form.find('.spinner').addClass('is-active');
            $('#tes-import-result').html('');

            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                success: function(response) {
                    form.find('.spinner').removeClass('is-active');
                    if (response.success) {
                        $('#tes-import-result').html('<span style="color:#15803d;">' + response.data + '</span>');
                        form[0].reset();
                        setTimeout(function() { location.reload(); }, 1800);
                    } else {
                        $('#tes-import-result').html('<span style="color:#b91c1c;">' + response.data + '</span>');
                    }
                },
                error: function() {
                    form.find('.spinner').removeClass('is-active');
                    $('#tes-import-result').html('<span style="color:#b91c1c;">Server error. Please try again.</span>');
                }
            });
        });

        // Auto-hide notices after 5 seconds
        setTimeout(function() {
            $('.notice.is-dismissible').fadeOut('slow');
        }, 5000);
    });
    </script>
    <?php
}
