<?php
if (!defined('ABSPATH')) exit;

if (!function_exists('tes_get_standard_phases')) {
    function tes_get_standard_phases() {
        return ['Phase-I', 'Phase-II', 'Phase-III', 'Phase-IV'];
    }
}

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

function tes_teachers_page() {
    global $wpdb;

    $table = $wpdb->prefix . 'tes_teachers';
    $standard_phases = tes_get_standard_phases();

    // Add/Edit teacher
    if (isset($_POST['tes_save_teacher']) && !empty($_POST['teacher_name'])) {
        if (!isset($_POST['tes_teacher_nonce']) || !wp_verify_nonce($_POST['tes_teacher_nonce'], 'tes_save_teacher_action')) {
            wp_die('Security check failed');
        }

        $teacher_name       = sanitize_text_field($_POST['teacher_name']);
        $teacher_department = sanitize_text_field($_POST['teacher_department']);
        $teacher_manual_id  = isset($_POST['teacher_manual_id']) ? sanitize_text_field($_POST['teacher_manual_id']) : '';
        $teacher_batch      = isset($_POST['teacher_batch']) ? sanitize_text_field($_POST['teacher_batch']) : '';
        $teacher_phase      = isset($_POST['teacher_phase']) ? sanitize_text_field($_POST['teacher_phase']) : '';
        $teacher_class      = isset($_POST['teacher_class']) ? sanitize_text_field($_POST['teacher_class']) : '';
        $teacher_group      = isset($_POST['teacher_group']) ? sanitize_text_field($_POST['teacher_group']) : '';
        $teacher_username   = isset($_POST['teacher_username']) ? sanitize_user(trim($_POST['teacher_username']), true) : '';
        $teacher_password   = isset($_POST['teacher_password']) ? $_POST['teacher_password'] : '';
        $teacher_id         = !empty($_POST['teacher_id']) ? intval($_POST['teacher_id']) : null;
        $teacher_role       = 'teacher';

        // Auto-generate username if empty
        if (empty($teacher_username)) {
            if (!empty($teacher_manual_id)) {
                $teacher_username = sanitize_user(strtolower($teacher_manual_id), true);
            } else {
                $teacher_username = sanitize_user(strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $teacher_name)), true);
            }
        }

        $has_form_error = false;

        // Validate username uniqueness
        if (!empty($teacher_username)) {
            $existing_user_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $table WHERE username = %s AND id != %d",
                $teacher_username,
                $teacher_id ?: 0
            ));

            if ($existing_user_count > 0) {
                echo '<div class="notice notice-error is-dismissible"><p>Username "' . esc_html($teacher_username) . '" is already taken. Please choose another username.</p></div>';
                $has_form_error = true;
            }
        } else {
            echo '<div class="notice notice-error is-dismissible"><p>Username is required.</p></div>';
            $has_form_error = true;
        }

        // Validate password for new teachers
        if (!$has_form_error && !$teacher_id && empty($teacher_password)) {
            echo '<div class="notice notice-error is-dismissible"><p>Password is required for new teacher.</p></div>';
            $has_form_error = true;
        }

        // Handle new department
        if (!$has_form_error && $teacher_department === 'new_department') {
            $teacher_department = sanitize_text_field($_POST['new_department']);
            if (empty($teacher_department)) {
                echo '<div class="notice notice-error is-dismissible"><p>Please enter a name for the new department.</p></div>';
                $has_form_error = true;
            }
        } elseif (!$has_form_error && $teacher_department === 'edit_current' && $teacher_id) {
            $new_dept_name = sanitize_text_field($_POST['edit_department']);
            if (empty($new_dept_name)) {
                echo '<div class="notice notice-error is-dismissible"><p>Please enter a new department name.</p></div>';
                $has_form_error = true;
            } else {
                $old_department = $wpdb->get_var($wpdb->prepare("SELECT department FROM $table WHERE id = %d", $teacher_id));

                $wpdb->update($table, ['department' => $new_dept_name], ['department' => $old_department]);
                $wpdb->update($wpdb->prefix . 'tes_students', ['department' => $new_dept_name], ['department' => $old_department]);

                $teacher_department = $new_dept_name;
                echo '<div class="notice notice-success is-dismissible"><p>Department renamed successfully. All teachers in "' . esc_html($old_department) . '" have been moved to "' . esc_html($new_dept_name) . '".</p></div>';
            }
        }

        // Handle new phase
        if (!$has_form_error && $teacher_phase === 'new_phase') {
            $teacher_phase = sanitize_text_field($_POST['new_phase']);
            if (empty($teacher_phase)) {
                echo '<div class="notice notice-error is-dismissible"><p>Please enter a name for the new phase.</p></div>';
                $has_form_error = true;
            }
        }

        // Handle new class
        if (!$has_form_error && $teacher_class === 'new_class') {
            $teacher_class = sanitize_text_field($_POST['new_class']);
            if (empty($teacher_class)) {
                echo '<div class="notice notice-error is-dismissible"><p>Please enter a name for the new class.</p></div>';
                $has_form_error = true;
            }
        }

        if (!$has_form_error) {
            // Check for duplicate teacher name in same department
            $existing_check = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $table WHERE name = %s AND department = %s AND id != %d AND (role != 'advisor' OR role IS NULL)",
                $teacher_name,
                $teacher_department,
                $teacher_id ?: 0
            ));

            if ($existing_check > 0) {
                echo '<div class="notice notice-error is-dismissible"><p>A teacher with this name already exists in the ' . esc_html($teacher_department) . ' department.</p></div>';
            } else {
                $data = [
                    'name'              => $teacher_name,
                    'department'        => $teacher_department,
                    'teacher_id_number' => $teacher_manual_id,
                    'batch_name'        => $teacher_batch,
                    'phase'             => $teacher_phase,
                    'class_name'        => $teacher_class,
                    'group'             => $teacher_group,
                    'username'          => $teacher_username,
                    'role'              => $teacher_role
                ];

                if (!empty($teacher_password)) {
                    $data['password'] = $teacher_password;
                }

                if ($teacher_id) {
                    $wpdb->update($table, $data, ['id' => $teacher_id]);
                    echo '<div class="notice notice-success is-dismissible"><p>Teacher updated successfully.</p></div>';
                } else {
                    $wpdb->insert($table, $data);
                    echo '<div class="notice notice-success is-dismissible"><p>Teacher added successfully.</p></div>';
                }
            }
        }
    }

    // Delete teacher
    if (isset($_GET['delete'])) {
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'tes_delete_teacher')) {
            wp_die('Security check failed');
        }
        $wpdb->delete($table, ['id' => intval($_GET['delete'])]);
        echo '<div class="notice notice-success is-dismissible"><p>Teacher deleted successfully.</p></div>';
    }

    // Bulk Delete or Bulk Shift Phase (POST fallback)
    if (isset($_POST['tes_bulk_action']) && !empty($_POST['teacher_ids'])) {
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'tes_bulk_delete_teachers')) {
            wp_die('Security check failed');
        }
        $ids = array_values(array_filter(array_map('intval', $_POST['teacher_ids']), function($id) { return $id > 0; }));
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            if ($_POST['tes_bulk_action'] === 'delete') {
                $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE id IN ($placeholders)", ...$ids));
                echo '<div class="notice notice-success is-dismissible"><p>' . count($ids) . ' teachers deleted successfully!</p></div>';
            } elseif ($_POST['tes_bulk_action'] === 'shift_phase' && !empty($_POST['bulk_target_phase'])) {
                $target_phase = sanitize_text_field(wp_unslash($_POST['bulk_target_phase']));
                $args = array_merge([$target_phase], $ids);
                $wpdb->query($wpdb->prepare("UPDATE $table SET phase = %s WHERE id IN ($placeholders)", ...$args));
                echo '<div class="notice notice-success is-dismissible"><p>' . count($ids) . ' teacher(s) shifted to ' . esc_html($target_phase) . ' successfully!</p></div>';
            }
        }
    }

    // Handle department operations
    if (isset($_POST['tes_rename_department']) && !empty($_POST['old_department']) && !empty($_POST['new_department_name'])) {
        $old_dept = sanitize_text_field($_POST['old_department']);
        $new_dept = sanitize_text_field($_POST['new_department_name']);

        if ($old_dept !== $new_dept) {
            $existing_count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE department = %s", $new_dept));

            if ($existing_count > 0) {
                echo '<div class="notice notice-error is-dismissible"><p>A department with the name "' . esc_html($new_dept) . '" already exists.</p></div>';
            } else {
                $updated = $wpdb->update($table, ['department' => $new_dept], ['department' => $old_dept]);
                $wpdb->update($wpdb->prefix . 'tes_students', ['department' => $new_dept], ['department' => $old_dept]);

                if ($updated !== false) {
                    echo '<div class="notice notice-success is-dismissible"><p>Department renamed successfully from "' . esc_html($old_dept) . '" to "' . esc_html($new_dept) . '".</p></div>';
                } else {
                    echo '<div class="notice notice-error is-dismissible"><p>Failed to rename department.</p></div>';
                }
            }
        }
    }

    if (isset($_GET['delete_department'])) {
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'tes_delete_department')) {
            wp_die('Security check failed');
        }
        $dept_to_delete = sanitize_text_field($_GET['delete_department']);

        $wpdb->update($table, ['department' => ''], ['department' => $dept_to_delete]);
        $wpdb->update($wpdb->prefix . 'tes_students', ['department' => ''], ['department' => $dept_to_delete]);

        echo '<div class="notice notice-success is-dismissible"><p>Department "' . esc_html($dept_to_delete) . '" deleted. Teachers and Students in this department are now unassigned.</p></div>';
    }

    // Bulk Delete Departments
    if (isset($_POST['tes_bulk_delete_departments']) && !empty($_POST['department_names'])) {
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'tes_bulk_delete_departments_nonce')) {
            wp_die('Security check failed');
        }

        $depts = array_map('sanitize_text_field', $_POST['department_names']);
        $count = 0;

        foreach ($depts as $dept) {
            $wpdb->update($table, ['department' => ''], ['department' => $dept]);
            $wpdb->update($wpdb->prefix . 'tes_students', ['department' => ''], ['department' => $dept]);
            $count++;
        }

        echo '<div class="notice notice-success is-dismissible"><p>' . $count . ' departments deleted. Teachers and Students unassigned.</p></div>';
    }

    // Get unique dropdown values
    $departments = $wpdb->get_col("
        SELECT DISTINCT department FROM (
            SELECT department FROM $table WHERE department != ''
            UNION
            SELECT department FROM {$wpdb->prefix}tes_students WHERE department != ''
        ) AS combined_departments ORDER BY department
    ");

    $batches_list = $wpdb->get_col("
        SELECT DISTINCT batch_name FROM (
            SELECT batch_name FROM $table WHERE batch_name IS NOT NULL AND batch_name != ''
            UNION
            SELECT batch_name FROM {$wpdb->prefix}tes_students WHERE batch_name IS NOT NULL AND batch_name != ''
        ) AS combined_batches ORDER BY batch_name ASC
    ");

    $db_phases = $wpdb->get_col("
        SELECT DISTINCT phase FROM (
            SELECT phase FROM $table WHERE phase != ''
            UNION
            SELECT phase FROM {$wpdb->prefix}tes_students WHERE phase != ''
        ) AS combined_phases ORDER BY phase
    ");

    $filter_phase_options = $standard_phases;
    foreach ($db_phases as $p) {
        $norm = tes_normalize_student_phase($p);
        if (!in_array($norm, $filter_phase_options, true) && $norm !== 'Unassigned') {
            $filter_phase_options[] = $norm;
        }
    }

    $classes = $wpdb->get_col("SELECT DISTINCT class_name FROM $table WHERE class_name != '' ORDER BY class_name");
    $groups  = $wpdb->get_col("SELECT DISTINCT `group` FROM $table WHERE `group` IS NOT NULL AND `group` != '' ORDER BY `group` ASC");

    // Handle Search and Filtering
    $search_term  = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
    $filter_batch = isset($_GET['filter_batch']) ? sanitize_text_field($_GET['filter_batch']) : '';
    $filter_phase = isset($_GET['filter_phase']) ? sanitize_text_field($_GET['filter_phase']) : '';
    $filter_class = isset($_GET['filter_class']) ? sanitize_text_field($_GET['filter_class']) : '';
    $filter_group = isset($_GET['filter_group']) ? sanitize_text_field($_GET['filter_group']) : '';
    $has_active_filter = ($search_term !== '' || $filter_batch !== '' || $filter_phase !== '' || $filter_class !== '' || $filter_group !== '');

    $sql = "SELECT * FROM $table";
    $where_clauses = ["(role != 'advisor' OR role IS NULL)"];
    $params = [];

    if (!empty($search_term)) {
        $like = '%' . $wpdb->esc_like($search_term) . '%';
        $where_clauses[] = "(name LIKE %s OR department LIKE %s OR teacher_id_number LIKE %s OR batch_name LIKE %s OR phase LIKE %s OR class_name LIKE %s OR `group` LIKE %s)";
        array_push($params, $like, $like, $like, $like, $like, $like, $like);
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

    $sql .= " ORDER BY batch_name ASC, name ASC";

    if (!empty($params)) {
        $raw_teachers = $wpdb->get_results($wpdb->prepare($sql, ...$params));
    } else {
        $raw_teachers = $wpdb->get_results($sql);
    }

    // Apply normalized phase filter in PHP so "Phase III" matches "Phase-III", etc.
    $teachers = [];
    if (!empty($raw_teachers)) {
        foreach ($raw_teachers as $t) {
            $norm_p = tes_normalize_student_phase($t->phase);
            if ($filter_phase !== '' && strcasecmp($norm_p, $filter_phase) !== 0 && strcasecmp(trim((string)$t->phase), $filter_phase) !== 0) {
                continue;
            }
            $t->normalized_phase = $norm_p;
            $teachers[] = $t;
        }
    }

    // Organize teachers hierarchically: Batch -> 4 Phases (plus extra/Unassigned if present)
    $batches_data = [];
    $summary_phase_counts = [
        'Phase-I'    => 0,
        'Phase-II'   => 0,
        'Phase-III'  => 0,
        'Phase-IV'   => 0,
        'Unassigned' => 0,
    ];

    foreach ($teachers as $t) {
        $batch_label = trim((string) (isset($t->batch_name) ? $t->batch_name : ''));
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

        $p_label = $t->normalized_phase;
        if (!isset($batches_data[$batch_label]['phases'][$p_label])) {
            $batches_data[$batch_label]['phases'][$p_label] = [];
            $batches_data[$batch_label]['extra_tabs'][] = $p_label;
        }

        $batches_data[$batch_label]['phases'][$p_label][] = $t;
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

    // Get teacher for editing
    $edit_teacher = null;
    if (isset($_GET['edit'])) {
        $edit_teacher = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", intval($_GET['edit'])));
    }
    $edit_phase_val = $edit_teacher ? tes_normalize_student_phase($edit_teacher->phase) : '';
    if ($edit_phase_val === 'Unassigned') {
        $edit_phase_val = '';
    }

    // Department stats
    $dept_stats = $wpdb->get_results("
        SELECT department, COUNT(*) as teacher_count
        FROM $table
        WHERE department != '' AND (role != 'advisor' OR role IS NULL)
        GROUP BY department
        ORDER BY department
    ");

    $shift_nonce = wp_create_nonce('tes_shift_teacher_phase');
    $bulk_nonce  = wp_create_nonce('tes_bulk_delete_teachers');
    $total_teachers_count = count($teachers);
    $total_batches_count  = count($batches_data);
    ?>

    <div class="wrap tes-teachers-wrap">
        <div class="tes-page-header">
            <div>
                <h1 class="tes-page-title">
                    <span class="dashicons dashicons-businessperson"></span>
                    Manage Teachers
                </h1>
                <p class="tes-page-subtitle">Organize teachers by Batch and 4 Phases, and shift teachers seamlessly between phases.</p>
            </div>
            <div class="tes-header-actions">
                <button type="button" class="tes-btn tes-btn-outline" id="tes-toggle-add-teacher">
                    <span class="dashicons dashicons-plus-alt2"></span>
                    <?php echo $edit_teacher ? 'Editing Teacher' : 'Add Teacher'; ?>
                </button>
                <button type="button" class="tes-btn tes-btn-outline" id="tes-toggle-import-teacher">
                    <span class="dashicons dashicons-upload"></span>
                    Import CSV
                </button>
                <button type="button" class="tes-btn tes-btn-outline" id="tes-toggle-departments">
                    <span class="dashicons dashicons-building"></span>
                    Departments (<?php echo intval(count($dept_stats)); ?>)
                </button>
            </div>
        </div>

        <!-- Summary Statistics -->
        <div class="tes-stats-grid">
            <div class="tes-stat-card tes-stat-total">
                <div class="tes-stat-label">Total Teachers</div>
                <div class="tes-stat-value" id="tes-stat-total"><?php echo intval($total_teachers_count); ?></div>
                <div class="tes-stat-sub"><?php echo intval($total_batches_count); ?> <?php echo $total_batches_count === 1 ? 'Batch' : 'Batches'; ?></div>
            </div>
            <div class="tes-stat-card tes-stat-phase-1">
                <div class="tes-stat-label"><span class="tes-dot dot-phase-1"></span>Phase-I</div>
                <div class="tes-stat-value" id="tes-stat-phase-1"><?php echo intval($summary_phase_counts['Phase-I']); ?></div>
                <div class="tes-stat-sub">Teachers</div>
            </div>
            <div class="tes-stat-card tes-stat-phase-2">
                <div class="tes-stat-label"><span class="tes-dot dot-phase-2"></span>Phase-II</div>
                <div class="tes-stat-value" id="tes-stat-phase-2"><?php echo intval($summary_phase_counts['Phase-II']); ?></div>
                <div class="tes-stat-sub">Teachers</div>
            </div>
            <div class="tes-stat-card tes-stat-phase-3">
                <div class="tes-stat-label"><span class="tes-dot dot-phase-3"></span>Phase-III</div>
                <div class="tes-stat-value" id="tes-stat-phase-3"><?php echo intval($summary_phase_counts['Phase-III']); ?></div>
                <div class="tes-stat-sub">Teachers</div>
            </div>
            <div class="tes-stat-card tes-stat-phase-4">
                <div class="tes-stat-label"><span class="tes-dot dot-phase-4"></span>Phase-IV</div>
                <div class="tes-stat-value" id="tes-stat-phase-4"><?php echo intval($summary_phase_counts['Phase-IV']); ?></div>
                <div class="tes-stat-sub">Teachers</div>
            </div>
        </div>

        <!-- Add / Edit Teacher Card -->
        <div class="tes-panel" id="tes-add-teacher-panel" style="<?php echo $edit_teacher ? '' : 'display:none;'; ?>">
            <div class="tes-panel-header">
                <h2><?php echo $edit_teacher ? 'Edit Teacher' : 'Add New Teacher'; ?></h2>
                <?php if ($edit_teacher): ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tes-teachers')); ?>" class="button">Cancel Edit</a>
                <?php endif; ?>
            </div>
            <form method="post" id="tes-save-teacher-form">
                <?php wp_nonce_field('tes_save_teacher_action', 'tes_teacher_nonce'); ?>
                <?php if ($edit_teacher): ?>
                    <input type="hidden" name="teacher_id" value="<?php echo esc_attr($edit_teacher->id); ?>">
                <?php endif; ?>

                <div class="tes-horizontal-form">
                    <div class="tes-form-group">
                        <label for="teacher_name">Teacher Name *</label>
                        <input type="text" name="teacher_name" id="teacher_name" placeholder="Teacher Name"
                               value="<?php echo $edit_teacher ? esc_attr($edit_teacher->name) : ''; ?>" required>
                    </div>

                    <div class="tes-form-group">
                        <label for="teacher_manual_id">Teacher ID</label>
                        <input type="text" name="teacher_manual_id" id="teacher_manual_id" placeholder="Teacher ID"
                               value="<?php echo $edit_teacher ? esc_attr($edit_teacher->teacher_id_number) : ''; ?>">
                    </div>

                    <div class="tes-form-group">
                        <label for="teacher_username">Username *</label>
                        <input type="text" name="teacher_username" id="teacher_username" placeholder="Username"
                               value="<?php echo $edit_teacher ? esc_attr($edit_teacher->username) : ''; ?>" required autocomplete="off">
                    </div>

                    <div class="tes-form-group">
                        <label for="teacher_password">Password <?php echo $edit_teacher ? '(Blank to keep)' : '*'; ?></label>
                        <input type="text" name="teacher_password" id="teacher_password"
                               placeholder="<?php echo $edit_teacher ? 'Leave blank to keep' : 'Password'; ?>"
                               value="<?php echo ($edit_teacher && !empty($edit_teacher->password) && strpos($edit_teacher->password, '$P$') !== 0 && strpos($edit_teacher->password, '$H$') !== 0) ? esc_attr($edit_teacher->password) : ''; ?>"
                               <?php echo $edit_teacher ? '' : 'required'; ?> autocomplete="new-password">
                    </div>

                    <div class="tes-form-group">
                        <label for="teacher_batch">Batch Name</label>
                        <input type="text" name="teacher_batch" id="teacher_batch" list="tes-teacher-batch-datalist" placeholder="e.g. Batch 17"
                               value="<?php echo ($edit_teacher && isset($edit_teacher->batch_name)) ? esc_attr($edit_teacher->batch_name) : ''; ?>">
                        <datalist id="tes-teacher-batch-datalist">
                            <?php foreach ($batches_list as $bl): ?>
                                <option value="<?php echo esc_attr($bl); ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    </div>

                    <div class="tes-form-group">
                        <label for="teacher_phase_select">Phase</label>
                        <select name="teacher_phase" id="teacher_phase_select">
                            <option value="">Select Phase</option>
                            <?php foreach ($standard_phases as $sp): ?>
                                <option value="<?php echo esc_attr($sp); ?>" <?php selected($edit_phase_val, $sp); ?>><?php echo esc_html($sp); ?></option>
                            <?php endforeach; ?>
                            <?php if ($edit_phase_val !== '' && !in_array($edit_phase_val, $standard_phases, true)): ?>
                                <option value="<?php echo esc_attr($edit_phase_val); ?>" selected><?php echo esc_html($edit_phase_val); ?></option>
                            <?php endif; ?>
                            <option value="new_phase">+ Add New Phase</option>
                        </select>
                        <input type="text" name="new_phase" id="new_phase_input" placeholder="Enter new phase" style="display:none; margin-top:5px;">
                    </div>

                    <div class="tes-form-group">
                        <label for="teacher_class_select">Class</label>
                        <select name="teacher_class" id="teacher_class_select">
                            <option value="">Select Class</option>
                            <?php foreach ($classes as $cls): ?>
                                <option value="<?php echo esc_attr($cls); ?>" <?php selected($edit_teacher ? $edit_teacher->class_name : '', $cls); ?>><?php echo esc_html($cls); ?></option>
                            <?php endforeach; ?>
                            <option value="new_class">+ Add New Class</option>
                        </select>
                        <input type="text" name="new_class" id="new_class_input" placeholder="Enter new class" style="display:none; margin-top:5px;">
                    </div>

                    <div class="tes-form-group">
                        <label for="teacher_group">Group</label>
                        <input type="text" name="teacher_group" id="teacher_group" placeholder="e.g. A, B"
                               value="<?php echo $edit_teacher ? esc_attr($edit_teacher->group) : ''; ?>">
                    </div>

                    <div class="tes-form-group">
                        <label for="teacher_department_select">Department *</label>
                        <select name="teacher_department" id="teacher_department_select" required>
                            <option value="">Select Department</option>
                            <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo esc_attr($dept); ?>" <?php selected($edit_teacher ? $edit_teacher->department : '', $dept); ?>><?php echo esc_html($dept); ?></option>
                            <?php endforeach; ?>
                            <option value="new_department">+ Add New Department</option>
                            <?php if ($edit_teacher): ?>
                                <option value="edit_current">Edit Current Department</option>
                            <?php endif; ?>
                        </select>
                        <input type="text" name="new_department" id="new_department_input" placeholder="Enter new department name" style="display:none; margin-top:5px;">
                        <input type="text" name="edit_department" id="edit_department_input" placeholder="Edit department name"
                               value="<?php echo $edit_teacher ? esc_attr($edit_teacher->department) : ''; ?>" style="display:none; margin-top:5px;">
                    </div>

                    <div class="tes-form-actions">
                        <button type="submit" name="tes_save_teacher" class="button button-primary button-large">
                            <?php echo $edit_teacher ? 'Update Teacher' : 'Add Teacher'; ?>
                        </button>
                        <?php if ($edit_teacher): ?>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=tes-teachers')); ?>" class="button button-large">Cancel</a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <!-- Import CSV Card -->
        <div class="tes-panel" id="tes-import-teacher-panel" style="display:none;">
            <div class="tes-panel-header">
                <h2>Import Teachers from CSV</h2>
            </div>
            <p class="description" style="margin-top:0;">
                Upload a CSV file with headers matching the database columns.<br>
                <strong>Allowed Columns:</strong> <code>Name, Department, Teacher ID, Batch, Phase, Class, Group, Username, Password</code>
            </p>
            <form id="tes-import-teacher-form" enctype="multipart/form-data" style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-top:10px;">
                <select name="import_department" style="min-width:240px;">
                    <option value="">Select Department (Optional - Overrides CSV)</option>
                    <?php foreach ($departments as $dept): ?>
                        <option value="<?php echo esc_attr($dept); ?>"><?php echo esc_html($dept); ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="file" name="import_file" accept=".csv" required>
                <button type="submit" class="button button-primary">Import Teachers</button>
                <span class="spinner" style="float:none; margin:0;"></span>
            </form>
            <div id="tes-import-result" style="margin-top:10px; font-weight:600;"></div>
        </div>

        <!-- Manage Departments Panel (Toggleable) -->
        <div class="tes-panel" id="tes-departments-panel" style="display:none;">
            <div class="tes-panel-header">
                <h2>Manage Departments</h2>
            </div>
            <?php if ($dept_stats): ?>
                <form method="post">
                    <?php wp_nonce_field('tes_bulk_delete_departments_nonce'); ?>
                    <div class="tes-phase-actionbar" style="padding:8px 0; border-bottom:none; background:transparent;">
                        <button type="submit" name="tes_bulk_delete_departments" value="delete" class="button tes-btn-danger-outline"
                                onclick="return confirm('Are you sure you want to delete selected departments? Teachers and Students will be unassigned.');">
                            Delete Selected Departments
                        </button>
                    </div>
                    <div class="tes-table-scroll">
                        <table class="tes-modern-table">
                            <thead>
                                <tr>
                                    <th class="col-check"><input type="checkbox" id="cb-select-all-depts"></th>
                                    <th>Department Name</th>
                                    <th>Number of Teachers</th>
                                    <th class="col-actions">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($dept_stats as $stat): ?>
                                    <tr>
                                        <td class="col-check"><input type="checkbox" name="department_names[]" value="<?php echo esc_attr($stat->department); ?>"></td>
                                        <td><strong><?php echo esc_html($stat->department); ?></strong></td>
                                        <td><span class="tes-roll-pill"><?php echo esc_html($stat->teacher_count); ?></span></td>
                                        <td class="col-actions">
                                            <button type="button" class="button button-small rename-dept-btn"
                                                    data-dept="<?php echo esc_attr($stat->department); ?>">Rename</button>
                                            <a class="button button-small tes-btn-danger-outline"
                                               href="<?php echo esc_url(wp_nonce_url('?page=tes-teachers&delete_department=' . urlencode($stat->department), 'tes_delete_department')); ?>"
                                               onclick="return confirm('Are you sure you want to delete this department? Teachers and Students will be unassigned.');">Delete</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </form>
            <?php else: ?>
                <p style="color:#64748b; margin:0;">No departments found.</p>
            <?php endif; ?>
        </div>

        <!-- Filter & View Toolbar -->
        <div class="tes-panel tes-toolbar-panel">
            <form method="get" class="tes-filter-form">
                <input type="hidden" name="page" value="tes-teachers">

                <div class="tes-search-box" style="position:relative;">
                    <span class="dashicons dashicons-search"></span>
                    <input type="text" name="s" id="tes_teacher_search_input" value="<?php echo esc_attr($search_term); ?>"
                           placeholder="Search name, ID, dept, batch, phase, class or group..." autocomplete="off">
                    <div id="tes_teacher_search_suggestions" style="display:none; position:absolute; top:100%; left:0; right:0; background:#fff; border:1px solid #cbd5e1; border-radius:6px; z-index:1000; max-height:300px; overflow-y:auto; box-shadow:0 6px 18px rgba(15,23,42,0.12);"></div>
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
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tes-teachers')); ?>" class="button">Reset</a>
                <?php endif; ?>
            </form>

            <div class="tes-view-controls">
                <div class="tes-segmented-control">
                    <button type="button" class="tes-seg-btn active" data-view="batch">
                        <span class="dashicons dashicons-networking"></span> Batch &amp; Phase View
                    </button>
                    <button type="button" class="tes-seg-btn" data-view="table">
                        <span class="dashicons dashicons-list-view"></span> All Teachers Table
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

        <?php if (!empty($teachers)): ?>

            <!-- BATCH & 4-PHASE HIERARCHICAL VIEW -->
            <div id="tes-batch-view" class="tes-view-section">
                <?php
                $b_idx = 0;
                foreach ($batches_data as $batch_label => $batch):
                    $batch_key = 't-batch-' . $b_idx;
                    $all_tabs = array_merge($standard_phases, $batch['extra_tabs']);

                    $default_phase = $standard_phases[0];
                    foreach ($all_tabs as $tab_phase) {
                        if (!empty($batch['phases'][$tab_phase])) {
                            $default_phase = $tab_phase;
                            break;
                        }
                    }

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

                        <div class="tes-batch-header" role="button" tabindex="0" aria-expanded="<?php echo $is_expanded ? 'true' : 'false'; ?>">
                            <div class="tes-batch-title-group">
                                <span class="tes-batch-icon"><span class="dashicons <?php echo $is_batch_archived ? 'dashicons-archive' : 'dashicons-businessperson'; ?>"></span></span>
                                <div>
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                        <h3 class="tes-batch-name"><?php echo esc_html($batch_label); ?></h3>
                                        <?php if ($is_batch_archived): ?>
                                            <span class="tes-arch-badge">Archived<?php echo $arch_date_str ? ' &middot; ' . esc_html($arch_date_str) : ''; ?></span>
                                        <?php elseif ($has_p4_items): ?>
                                            <span class="tes-p4-ready" title="This batch has Phase-IV teachers and can be archived manually">Phase-IV Ready</span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="tes-batch-meta">
                                        <strong class="tes-batch-total-count"><?php echo intval($batch['total']); ?></strong> Teachers across 4 Phases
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
                                <span class="tes-batch-chevron" aria-hidden="true">
                                    <span class="dashicons dashicons-arrow-down-alt2"></span>
                                </span>
                            </div>
                        </div>

                        <div class="tes-batch-body" style="<?php echo $is_expanded ? '' : 'display:none;'; ?>">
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

                            <?php foreach ($all_tabs as $tab_phase):
                                $p_slug = tes_get_phase_slug($tab_phase);
                                $phase_teachers = isset($batch['phases'][$tab_phase]) ? $batch['phases'][$tab_phase] : [];
                                $is_active_panel = ($tab_phase === $default_phase);
                            ?>
                                <div class="tes-phase-panel"
                                     data-phase-panel="<?php echo esc_attr($tab_phase); ?>"
                                     style="<?php echo $is_active_panel ? '' : 'display:none;'; ?>">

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
                                                        onclick="return confirm('Are you sure you want to delete the selected teachers?');">
                                                    Delete Selected
                                                </button>
                                            </div>
                                        </div>

                                        <div class="tes-table-scroll">
                                            <table class="tes-modern-table">
                                                <thead>
                                                    <tr>
                                                        <th class="col-check"><input type="checkbox" class="tes-phase-select-all"></th>
                                                        <th>Teacher</th>
                                                        <th>Teacher ID</th>
                                                        <th>Class</th>
                                                        <th>Group</th>
                                                        <th>Username</th>
                                                        <th>Password</th>
                                                        <th class="col-shift">Shift Phase</th>
                                                        <th class="col-actions">Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody class="tes-phase-tbody">
                                                    <tr class="tes-empty-row" style="<?php echo empty($phase_teachers) ? '' : 'display:none;'; ?>">
                                                        <td colspan="9">
                                                            <div class="tes-empty-state">
                                                                <span class="dashicons dashicons-id-alt"></span>
                                                                <div>No teachers in <strong><?php echo esc_html($tab_phase); ?></strong> of <strong><?php echo esc_html($batch_label); ?></strong>.</div>
                                                                <small>You can shift teachers here from another phase or add a new teacher above.</small>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                    <?php foreach ($phase_teachers as $t):
                                                        $initials = strtoupper(substr(trim($t->name), 0, 1));
                                                        if ($initials === '') $initials = 'T';
                                                        $is_hashed = (!empty($t->password) && (strpos($t->password, '$P$') === 0 || strpos($t->password, '$H$') === 0));
                                                        $display_pass = empty($t->password) ? '-' : ($is_hashed ? '(Hashed)' : $t->password);
                                                        $t_date = !empty($t->created_at) ? date('Y-m-d', strtotime($t->created_at)) : '-';
                                                    ?>
                                                        <tr class="tes-teacher-row"
                                                            data-teacher-id="<?php echo esc_attr($t->id); ?>"
                                                            data-teacher-name="<?php echo esc_attr($t->name); ?>"
                                                            data-batch-key="<?php echo esc_attr($batch_key); ?>"
                                                            data-phase="<?php echo esc_attr($tab_phase); ?>"
                                                            data-manual-id="<?php echo esc_attr($t->teacher_id_number); ?>"
                                                            data-department="<?php echo esc_attr($t->department); ?>"
                                                            data-class="<?php echo esc_attr($t->class_name); ?>"
                                                            data-group="<?php echo esc_attr($t->group); ?>"
                                                            data-batch="<?php echo esc_attr(isset($t->batch_name) ? $t->batch_name : ''); ?>"
                                                            data-username="<?php echo esc_attr($t->username); ?>"
                                                            data-password="<?php echo esc_attr($display_pass); ?>"
                                                            data-date="<?php echo esc_attr($t_date); ?>">
                                                            <td class="col-check">
                                                                <input type="checkbox" name="teacher_ids[]" class="tes-row-cb" value="<?php echo esc_attr($t->id); ?>">
                                                            </td>
                                                            <td>
                                                                <div class="tes-student-cell">
                                                                    <span class="tes-avatar <?php echo esc_attr($p_slug); ?>"><?php echo esc_html($initials); ?></span>
                                                                    <div>
                                                                        <div class="tes-student-name"><?php echo esc_html($t->name); ?></div>
                                                                        <?php if (!empty($t->department)): ?>
                                                                            <div class="tes-student-email"><?php echo esc_html($t->department); ?></div>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                </div>
                                                            </td>
                                                            <td><span class="tes-roll-pill"><?php echo esc_html($t->teacher_id_number ?: '-'); ?></span></td>
                                                            <td><?php echo esc_html($t->class_name ?: '-'); ?></td>
                                                            <td>
                                                                <?php if (!empty($t->group)): ?>
                                                                    <span class="tes-group-badge"><?php echo esc_html(stripos($t->group, 'group') === 0 ? $t->group : 'Group ' . $t->group); ?></span>
                                                                <?php else: ?>
                                                                    <span class="tes-muted">-</span>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td><code class="tes-code"><?php echo esc_html($t->username ?: '-'); ?></code></td>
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
                                                                    <button type="button" class="button button-small tes-row-shift-btn" title="Shift teacher to selected phase">
                                                                        Shift &rarr;
                                                                    </button>
                                                                </div>
                                                            </td>
                                                            <td class="col-actions">
                                                                <a href="<?php echo esc_url(admin_url('admin.php?page=tes-teachers&edit=' . $t->id)); ?>" class="button button-small">Edit</a>
                                                                <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=tes-teachers&delete=' . $t->id), 'tes_delete_teacher')); ?>"
                                                                   class="button button-small tes-btn-danger-outline"
                                                                   onclick="return confirm('Are you sure you want to delete this teacher?');">Delete</a>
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

            <!-- FLAT ALL TEACHERS TABLE VIEW -->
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
                                <button type="button" id="tes-download-teachers-csv" class="button" disabled>Download Selected CSV</button>
                                <button type="submit" name="tes_bulk_action" value="delete" class="button tes-btn-danger-outline" id="tes-flat-delete-btn" disabled
                                        onclick="return confirm('Are you sure you want to delete the selected teachers?');">Delete Selected</button>
                            </div>
                        </div>

                        <div class="tes-table-scroll">
                            <table class="tes-modern-table" id="tes-teachers-table">
                                <thead>
                                    <tr>
                                        <th class="col-check"><input type="checkbox" id="cb-select-all-1"></th>
                                        <th>Teacher ID</th>
                                        <th>Teacher Name</th>
                                        <th>Department</th>
                                        <th>Batch</th>
                                        <th>Phase</th>
                                        <th>Class</th>
                                        <th>Group</th>
                                        <th>Username</th>
                                        <th>Password</th>
                                        <th>Date</th>
                                        <th class="col-actions">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($teachers as $t):
                                        $p_label = $t->normalized_phase;
                                        $p_slug = tes_get_phase_slug($p_label);
                                        $is_hashed = (!empty($t->password) && (strpos($t->password, '$P$') === 0 || strpos($t->password, '$H$') === 0));
                                        $display_pass = empty($t->password) ? '-' : ($is_hashed ? '(Hashed)' : $t->password);
                                    ?>
                                        <tr data-flat-teacher-id="<?php echo esc_attr($t->id); ?>">
                                            <td class="col-check"><input type="checkbox" name="teacher_ids[]" class="tes-flat-cb" value="<?php echo esc_attr($t->id); ?>"></td>
                                            <td><span class="tes-roll-pill"><?php echo esc_html($t->teacher_id_number ?: '-'); ?></span></td>
                                            <td><strong><?php echo esc_html($t->name); ?></strong></td>
                                            <td><?php echo esc_html($t->department); ?></td>
                                            <td><?php echo esc_html(!empty($t->batch_name) ? $t->batch_name : 'Unassigned'); ?></td>
                                            <td class="tes-flat-phase-cell">
                                                <span class="tes-mini-pill <?php echo esc_attr($p_slug); ?>"><?php echo esc_html($p_label); ?></span>
                                            </td>
                                            <td><?php echo esc_html($t->class_name); ?></td>
                                            <td><strong><?php echo esc_html($t->group ?: '-'); ?></strong></td>
                                            <td><code class="tes-code"><?php echo esc_html($t->username ?: '-'); ?></code></td>
                                            <td><code class="tes-code"><?php echo esc_html($display_pass); ?></code></td>
                                            <td><?php echo !empty($t->created_at) ? esc_html(date('Y-m-d', strtotime($t->created_at))) : '-'; ?></td>
                                            <td class="col-actions">
                                                <a class="button button-small" href="<?php echo esc_url(admin_url('admin.php?page=tes-teachers&edit=' . $t->id)); ?>">Edit</a>
                                                <a class="button button-small tes-btn-danger-outline"
                                                   href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=tes-teachers&delete=' . $t->id), 'tes_delete_teacher')); ?>"
                                                   onclick="return confirm('Are you sure you want to delete this teacher?');">Delete</a>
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
                <span class="dashicons dashicons-businessperson" style="font-size:40px; width:40px; height:40px; color:#94a3b8; margin-bottom:10px;"></span>
                <h3 style="margin:0 0 6px; color:#1e293b;">No teachers found</h3>
                <p style="margin:0; color:#64748b;">
                    <?php echo $has_active_filter ? 'Try adjusting or resetting your filters above.' : 'Click "Add Teacher" or "Import CSV" to get started!'; ?>
                </p>
            </div>
        <?php endif; ?>

        <!-- Toast Notification -->
        <div id="tes-toast" class="tes-toast" role="status" aria-live="polite"></div>
    </div>

    <!-- Rename Department Modal -->
    <div id="rename-dept-modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.55); z-index:99999;">
        <div style="position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); background:#fff; padding:22px 24px; border-radius:12px; box-shadow:0 20px 40px rgba(15,23,42,0.25); min-width:380px; max-width:90%;">
            <h3 style="margin:0 0 12px; font-size:16px; color:#0f172a;">Rename Department</h3>
            <form method="post">
                <input type="hidden" name="old_department" id="old_dept_input">
                <p style="margin:0 0 10px; color:#475569;">Current Name: <strong id="current-dept-name"></strong></p>
                <p style="margin:0 0 14px;">
                    <label for="new_dept_name" style="font-weight:600; font-size:12px; color:#334155; display:block; margin-bottom:4px;">New Department Name:</label>
                    <input type="text" name="new_department_name" id="new_dept_name" required style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:6px;">
                </p>
                <div style="display:flex; gap:8px; justify-content:flex-end;">
                    <button type="button" id="cancel-rename" class="button">Cancel</button>
                    <button type="submit" name="tes_rename_department" class="button button-primary">Rename Department</button>
                </div>
            </form>
        </div>
    </div>

    <style>
        .tes-teachers-wrap {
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
            min-width: 240px;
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
            z-index: 2;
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

        /* Action Bar */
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

        /* Autocomplete Suggestions */
        .tes-suggestion-item {
            padding: 8px 10px;
            cursor: pointer;
            border-bottom: 1px solid #f0f0f0;
            font-size: 13px;
        }
        .tes-suggestion-item:hover {
            background-color: #f0f0f1;
            color: #2271b1;
        }
        .tes-suggestion-item:last-child {
            border-bottom: none;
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
    </style>

    <script type="text/javascript">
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

        // Toggle Panels
        $('#tes-toggle-add-teacher').on('click', function() {
            $('#tes-import-teacher-panel, #tes-departments-panel').slideUp(180);
            $('#tes-add-teacher-panel').slideToggle(200);
        });
        $('#tes-toggle-import-teacher').on('click', function() {
            $('#tes-add-teacher-panel, #tes-departments-panel').slideUp(180);
            $('#tes-import-teacher-panel').slideToggle(200);
        });
        $('#tes-toggle-departments').on('click', function() {
            $('#tes-add-teacher-panel, #tes-import-teacher-panel').slideUp(180);
            $('#tes-departments-panel').slideToggle(200);
        });

        // View Switcher (Batch & Phase View vs All Teachers Table vs Archive)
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
            try { sessionStorage.setItem('tes_teachers_view', view); } catch(e) {}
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

        try {
            var savedView = sessionStorage.getItem('tes_teachers_view');
            if (savedView === 'table') {
                $('.tes-seg-btn[data-view="table"]').trigger('click');
            }
        } catch(e) {}

        // Dynamic Department / Phase / Class Inputs
        function updateDepartmentInputs() {
            var val = $('select[name="teacher_department"]').val();
            $('#new_department_input, #edit_department_input').hide().removeAttr('required');
            if (val === 'new_department') {
                $('#new_department_input').show().attr('required', true);
            } else if (val === 'edit_current') {
                $('#edit_department_input').show().attr('required', true);
            }
        }
        function updatePhaseInputs() {
            var val = $('select[name="teacher_phase"]').val();
            $('#new_phase_input').hide().removeAttr('required');
            if (val === 'new_phase') {
                $('#new_phase_input').show().attr('required', true);
            }
        }
        function updateClassInputs() {
            var val = $('select[name="teacher_class"]').val();
            $('#new_class_input').hide().removeAttr('required');
            if (val === 'new_class') {
                $('#new_class_input').show().attr('required', true);
            }
        }
        $('select[name="teacher_department"]').on('change', updateDepartmentInputs);
        $('select[name="teacher_phase"]').on('change', updatePhaseInputs);
        $('select[name="teacher_class"]').on('change', updateClassInputs);
        updateDepartmentInputs();
        updatePhaseInputs();
        updateClassInputs();

        // Accordion: Click Batch Header to open/close Phases
        $(document).on('click', '.tes-batch-header', function() {
            var $card = $(this).closest('.tes-batch-card');
            var isOpen = $card.hasClass('is-open');
            $card.toggleClass('is-open', !isOpen);
            $(this).attr('aria-expanded', !isOpen ? 'true' : 'false');
            $card.find('.tes-batch-body').slideToggle(220);
            try {
                if (!isOpen) {
                    sessionStorage.setItem('tes_t_open_batch', $card.data('batch-name'));
                } else if (sessionStorage.getItem('tes_t_open_batch') === $card.data('batch-name')) {
                    sessionStorage.removeItem('tes_t_open_batch');
                }
            } catch(e) {}
        });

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

        // Phase Tab Switching
        $(document).on('click', '.tes-phase-tab', function() {
            var $tab = $(this);
            var targetPhase = $tab.data('phase-tab');
            var $card = $tab.closest('.tes-batch-card');

            $card.find('.tes-phase-tab').removeClass('active').attr('aria-selected', 'false');
            $tab.addClass('active').attr('aria-selected', 'true');

            $card.find('.tes-phase-panel').hide();
            $card.find('.tes-phase-panel[data-phase-panel="' + targetPhase + '"]').fadeIn(150);

            try {
                sessionStorage.setItem('tes_t_open_batch', $card.data('batch-name'));
                sessionStorage.setItem('tes_t_open_phase_' + $card.data('batch-name'), targetPhase);
            } catch(e) {}
        });

        // Restore last opened batch & phase if no active filter
        <?php if (!$has_active_filter): ?>
        try {
            var lastBatch = sessionStorage.getItem('tes_t_open_batch');
            if (lastBatch) {
                var $targetCard = $('.tes-batch-card').filter(function() {
                    return $(this).data('batch-name') === lastBatch;
                });
                if ($targetCard.length) {
                    $targetCard.addClass('is-open').find('.tes-batch-header').attr('aria-expanded', 'true');
                    $targetCard.find('.tes-batch-body').show();
                    var lastPhase = sessionStorage.getItem('tes_t_open_phase_' + lastBatch);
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

        // Per-Phase Bulk Toolbar State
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

        // Recalculate all counts inside Batch & Top Stats
        function refreshCounts($card) {
            var batchTotal = 0;
            var extraTotal = 0;

            $card.find('.tes-phase-panel').each(function() {
                var $p = $(this);
                var pName = $p.data('phase-panel');
                var cnt = $p.find('tr.tes-teacher-row').length;
                batchTotal += cnt;

                $card.find('.tes-tab-count[data-count-phase="' + pName + '"]').text(cnt);
                var $pill = $card.find('.tes-mini-pill[data-pill-phase="' + pName + '"]');
                if ($pill.length) {
                    $pill.find('strong').text(cnt);
                    $pill.toggleClass('is-empty', cnt === 0);
                } else {
                    extraTotal += cnt;
                }

                $p.find('tr.tes-empty-row').toggle(cnt === 0);
                updatePhaseToolbar($p);
            });

            $card.find('.tes-batch-total-count').text(batchTotal);
            var $extraPill = $card.find('.tes-mini-pill[data-pill-extra="1"]');
            if ($extraPill.length) {
                $extraPill.find('strong').text(extraTotal);
                $extraPill.toggle(extraTotal > 0);
            }

            var sCounts = { 'Phase-I': 0, 'Phase-II': 0, 'Phase-III': 0, 'Phase-IV': 0 };
            var grandTotal = 0;
            $('.tes-phase-panel').each(function() {
                var pName = $(this).data('phase-panel');
                var cnt = $(this).find('tr.tes-teacher-row').length;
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

        // Move Teacher Row into Target Phase Panel
        function moveRowToPhase($row, $card, targetPhase) {
            var $targetPanel = $card.find('.tes-phase-panel[data-phase-panel="' + targetPhase + '"]');
            if (!$targetPanel.length) return;

            var newSlug = phaseSlug(targetPhase);
            var teacherId = $row.data('teacher-id');

            $row.attr('data-phase', targetPhase).data('phase', targetPhase);
            $row.find('.tes-row-cb').prop('checked', false);
            $row.find('.tes-avatar').removeClass('phase-1 phase-2 phase-3 phase-4 phase-other').addClass(newSlug);

            var $sel = $row.find('.tes-row-shift-select');
            var opts = '';
            standardPhases.forEach(function(sp) {
                if (sp !== targetPhase) {
                    opts += '<option value="' + sp + '">' + sp + '</option>';
                }
            });
            $sel.html(opts);

            $row.hide();
            $targetPanel.find('.tes-phase-tbody').append($row);
            $row.fadeIn(200).addClass('tes-row-highlight');
            setTimeout(function() { $row.removeClass('tes-row-highlight'); }, 2100);

            var $flatCell = $('tr[data-flat-teacher-id="' + teacherId + '"] .tes-flat-phase-cell');
            if ($flatCell.length) {
                $flatCell.html('<span class="tes-mini-pill ' + newSlug + '">' + $('<div>').text(targetPhase).html() + '</span>');
            }
        }

        // Execute AJAX shift
        function executeShift($rows, targetPhase, $card, $triggerBtn) {
            var ids = [];
            $rows.each(function() {
                ids.push($(this).data('teacher-id'));
            });
            if (!ids.length || !targetPhase) return;

            var origText = $triggerBtn.text();
            $triggerBtn.prop('disabled', true).text('Shifting...');

            $.ajax({
                url: ajaxurl,
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'tes_shift_teacher_phase',
                    nonce: shiftNonce,
                    teacher_ids: ids,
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
                        showToast(response.data.message || 'Teacher phase updated.', 'success');
                    } else {
                        showToast(response.data || 'Could not shift teacher phase.', 'error');
                    }
                },
                error: function() {
                    $triggerBtn.prop('disabled', false).text(origText);
                    showToast('Server error while shifting phase. Please try again.', 'error');
                }
            });
        }

        // Single Row Shift Button
        $(document).on('click', '.tes-row-shift-btn', function() {
            var $btn = $(this);
            var $row = $btn.closest('tr.tes-teacher-row');
            var $card = $btn.closest('.tes-batch-card');
            var targetPhase = $row.find('.tes-row-shift-select').val();
            var teacherName = $row.data('teacher-name');
            var currentPhase = $row.data('phase');

            if (!targetPhase || targetPhase === currentPhase) return;
            if (!confirm('Shift "' + teacherName + '" from ' + currentPhase + ' to ' + targetPhase + '?')) return;

            executeShift($row, targetPhase, $card, $btn);
        });

        // Bulk Shift Selected inside a Phase
        $(document).on('click', '.tes-bulk-shift-btn', function() {
            var $btn = $(this);
            var $panel = $btn.closest('.tes-phase-panel');
            var $card = $btn.closest('.tes-batch-card');
            var targetPhase = $panel.find('.tes-bulk-target-phase').val();
            var currentPhase = $panel.data('phase-panel');
            var $checkedRows = $panel.find('.tes-row-cb:checked').closest('tr.tes-teacher-row');

            if (!$checkedRows.length || !targetPhase) {
                showToast('Select teachers and a target phase first.', 'error');
                return;
            }
            if (!confirm('Shift ' + $checkedRows.length + ' selected teacher(s) from ' + currentPhase + ' to ' + targetPhase + '?')) return;

            executeShift($checkedRows, targetPhase, $card, $btn);
            $panel.find('.tes-bulk-target-phase').val('');
        });

        // Export Selected CSV inside a Phase
        $(document).on('click', '.tes-export-phase-csv', function() {
            var $panel = $(this).closest('.tes-phase-panel');
            var $rows = $panel.find('.tes-row-cb:checked').closest('tr.tes-teacher-row');
            if (!$rows.length) {
                alert('Please select at least one teacher.');
                return;
            }
            var csv = [];
            var header = ["Teacher ID", "Teacher Name", "Department", "Batch", "Phase", "Class", "Group", "Username", "Password", "Date"];
            csv.push(header.join(","));

            $rows.each(function() {
                var $r = $(this);
                var rowData = [
                    $r.data('manual-id'),
                    $r.data('teacher-name'),
                    $r.data('department'),
                    $r.data('batch'),
                    $r.data('phase'),
                    $r.data('class'),
                    $r.data('group'),
                    $r.data('username'),
                    $r.data('password'),
                    $r.data('date')
                ].map(function(val) {
                    return '"' + String(val === undefined || val === null ? '' : val).replace(/"/g, '""') + '"';
                });
                csv.push(rowData.join(","));
            });

            var batchName = $(this).closest('.tes-batch-card').data('batch-name');
            var phaseName = $panel.data('phase-panel');
            var safeName = (batchName + '_' + phaseName).replace(/[^a-zA-Z0-9_-]/g, '_');
            var csvFile = new Blob(["\uFEFF" + csv.join("\r\n")], { type: "text/csv;charset=utf-8" });
            var link = document.createElement("a");
            link.download = 'teachers_' + safeName + '.csv';
            link.href = window.URL.createObjectURL(csvFile);
            link.style.display = "none";
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        });

        // Flat Table View Controls
        function updateFlatToolbar() {
            var checked = $('.tes-flat-cb:checked').length;
            $('#tes-flat-selected-count').text(checked);
            $('#tes-download-teachers-csv').prop('disabled', checked === 0).text(checked > 0 ? 'Download Selected CSV (' + checked + ')' : 'Download Selected CSV');
            $('#tes-flat-delete-btn').prop('disabled', checked === 0);
            $('#tes-flat-shift-btn').prop('disabled', checked === 0 || !$('#tes-flat-target-phase').val());
        }
        $(document).on('change', '.tes-flat-cb', updateFlatToolbar);
        $(document).on('change', '#tes-flat-target-phase', updateFlatToolbar);
        $('#cb-select-all-1').on('click', function() {
            $('.tes-flat-cb').prop('checked', this.checked);
            updateFlatToolbar();
        });
        $('#cb-select-all-depts').on('click', function() {
            $('input[name="department_names[]"]').prop('checked', this.checked);
        });

        $('#tes-download-teachers-csv').on('click', function() {
            var csv = [];
            var header = ["Teacher ID", "Teacher Name", "Department", "Batch", "Phase", "Class", "Group", "Username", "Password", "Date"];
            csv.push(header.join(","));

            $('#tes-teachers-table tbody tr').each(function() {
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
                alert('Please select at least one teacher.');
                return;
            }
            var csvFile = new Blob(["\uFEFF" + csv.join("\r\n")], { type: "text/csv;charset=utf-8" });
            var downloadLink = document.createElement("a");
            downloadLink.download = "teachers_list.csv";
            downloadLink.href = window.URL.createObjectURL(csvFile);
            downloadLink.style.display = "none";
            document.body.appendChild(downloadLink);
            downloadLink.click();
            document.body.removeChild(downloadLink);
        });

        // Import Teacher CSV Handler
        $('#tes-import-teacher-form').on('submit', function(e) {
            e.preventDefault();
            var form = $(this);
            var formData = new FormData(this);
            formData.append('action', 'tes_import_teachers');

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

        // Rename Department Modal
        $('.rename-dept-btn').on('click', function() {
            var deptName = $(this).data('dept');
            $('#old_dept_input').val(deptName);
            $('#current-dept-name').text(deptName);
            $('#new_dept_name').val(deptName);
            $('#rename-dept-modal').show();
        });
        $('#cancel-rename').on('click', function() {
            $('#rename-dept-modal').hide();
        });
        $('#rename-dept-modal').on('click', function(e) {
            if (e.target === this) $(this).hide();
        });

        // Teacher Search Autocomplete
        var searchInput = $('#tes_teacher_search_input');
        var suggestionsBox = $('#tes_teacher_search_suggestions');
        var timer;

        searchInput.on('input', function() {
            var term = $(this).val();
            clearTimeout(timer);
            if (term.length < 1) {
                suggestionsBox.hide().empty();
                return;
            }
            timer = setTimeout(function() {
                $.ajax({
                    url: ajaxurl,
                    data: { action: 'tes_teacher_search_autocomplete', term: term },
                    success: function(response) {
                        suggestionsBox.empty();
                        if (response.success && response.data.length > 0) {
                            $.each(response.data, function(i, item) {
                                var escapedName = $('<div>').text(item.name).html();
                                var escapedDept = $('<div>').text(item.department).html();
                                var escapedID = item.teacher_id_number ? $('<div>').text(item.teacher_id_number).html() : '';
                                var escapedPhase = item.phase ? $('<div>').text(item.phase).html() : '';
                                var escapedClass = item.class_name ? $('<div>').text(item.class_name).html() : '';
                                var escapedGroup = item.group ? $('<div>').text(item.group).html() : '';

                                var label = escapedName + (escapedID ? ' (' + escapedID + ')' : '');
                                var meta = escapedDept + (escapedPhase ? ' - ' + escapedPhase : '') + (escapedClass ? ' - ' + escapedClass : '') + (escapedGroup ? ' - Group ' + escapedGroup : '');

                                var $itemDiv = $('<div class="tes-suggestion-item"></div>');
                                $itemDiv.attr('data-value', item.name);
                                $itemDiv.html('<strong>' + label + '</strong><br><span style="color:#666; font-size:12px;">' + meta + '</span>');
                                suggestionsBox.append($itemDiv);
                            });
                            suggestionsBox.show();
                        } else {
                            suggestionsBox.hide();
                        }
                    }
                });
            }, 300);
        });

        $(document).on('click', '#tes_teacher_search_suggestions .tes-suggestion-item', function() {
            searchInput.val($(this).data('value'));
            suggestionsBox.hide();
            searchInput.closest('form').submit();
        });
        $(document).on('click', function(e) {
            if (!$(e.target).closest('#tes_teacher_search_input').length && !$(e.target).closest('#tes_teacher_search_suggestions').length) {
                suggestionsBox.hide();
            }
        });

        <?php if (!$edit_teacher): ?>
        // Auto-fill username & password suggestion for new teacher
        $('#teacher_name, #teacher_manual_id').on('input', function() {
            var manualId = $('#teacher_manual_id').val().trim();
            var name = $('#teacher_name').val().trim();
            var usernameField = $('#teacher_username');
            var passwordField = $('#teacher_password');

            if (usernameField.data('auto') !== false) {
                if (manualId !== '') {
                    usernameField.val(manualId.toLowerCase().replace(/[^a-z0-9_-]/g, ''));
                } else if (name !== '') {
                    usernameField.val(name.toLowerCase().replace(/[^a-z0-9]/g, ''));
                }
            }
            if (passwordField.data('auto') !== false && manualId !== '') {
                passwordField.val(manualId);
            }
        });
        $('#teacher_username').on('keydown', function() { $(this).data('auto', false); });
        $('#teacher_password').on('keydown', function() { $(this).data('auto', false); });
        <?php endif; ?>

        // Auto-hide notices after 5 seconds
        setTimeout(function() {
            $('.notice.is-dismissible').fadeOut('slow');
        }, 5000);
    });
    </script>
<?php
}
