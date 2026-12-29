<?php
if (!defined('ABSPATH')) exit;

function tes_questions_page() {
    global $wpdb;

    $surveys_table   = $wpdb->prefix . 'tes_surveys';
    $questions_table = $wpdb->prefix . 'tes_questions';
    $teachers_table  = $wpdb->prefix . 'tes_teachers';
    $standard_phases = function_exists('tes_get_standard_phases') ? tes_get_standard_phases() : ['Phase-I', 'Phase-II', 'Phase-III', 'Phase-IV'];

    /* -------------------------
       DELETE QUESTION
    --------------------------*/
    if (isset($_GET['delete'])) {
        $q_id = intval($_GET['delete']);
        $survey_id = $wpdb->get_var($wpdb->prepare("SELECT survey_id FROM $questions_table WHERE id = %d", $q_id));

        $wpdb->delete($questions_table, ['id' => $q_id]);

        if ($survey_id) {
            $wpdb->update($surveys_table, ['last_updated' => current_time('mysql')], ['id' => $survey_id]);
        }

        echo '<div class="notice notice-success is-dismissible"><p>Question deleted successfully.</p></div>';
    }

    /* -------------------------
       AUTO ASSIGN QUESTIONS
    --------------------------*/
    if (isset($_GET['auto_assign_questions'])) {
        $target_id = intval($_GET['auto_assign_questions']);
        if ($target_id > 0) {
            $inserted = tes_assign_default_questions_to_survey($target_id);
            echo '<div class="notice notice-success is-dismissible"><p>Successfully set ' . intval($inserted) . ' questions on survey from Survey Question Builder.</p></div>';
        }
    }

    /* -------------------------
       BULK DELETE QUESTIONS
    --------------------------*/
    if (isset($_POST['tes_bulk_delete_questions']) && !empty($_POST['question_ids'])) {
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'tes_bulk_delete_questions_nonce')) {
            wp_die('Security check failed');
        }
        $ids = array_values(array_filter(array_map('intval', $_POST['question_ids']), function($id) { return $id > 0; }));
        if (!empty($ids)) {
            $ids_string = implode(',', $ids);
            $survey_ids = $wpdb->get_col("SELECT DISTINCT survey_id FROM $questions_table WHERE id IN ($ids_string)");
            $wpdb->query("DELETE FROM $questions_table WHERE id IN ($ids_string)");

            if ($survey_ids) {
                $survey_ids_string = implode(',', array_map('intval', $survey_ids));
                $wpdb->query("UPDATE $surveys_table SET last_updated = NOW() WHERE id IN ($survey_ids_string)");
            }

            echo '<div class="notice notice-success is-dismissible"><p>' . count($ids) . ' questions deleted successfully.</p></div>';
        }
    }

    // Handle Search, Filters & Active Selection
    $search_term        = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
    $filter_batch       = isset($_GET['filter_batch']) ? sanitize_text_field($_GET['filter_batch']) : '';
    $filter_phase       = isset($_GET['filter_phase']) ? sanitize_text_field($_GET['filter_phase']) : '';
    $filter_qstatus     = isset($_GET['filter_qstatus']) ? sanitize_text_field($_GET['filter_qstatus']) : '';
    $selected_survey_id = isset($_GET['survey_id']) ? intval($_GET['survey_id']) : 0;
    $is_just_created    = !empty($_GET['survey_created']);
    $created_q_count    = isset($_GET['q_count']) ? intval($_GET['q_count']) : 0;
    $has_active_filter  = ($search_term !== '' || $filter_batch !== '' || $filter_phase !== '' || $filter_qstatus !== '');

    // Distinct batches across surveys, teachers, and students
    $batches_list = $wpdb->get_col("
        SELECT DISTINCT batch_name FROM (
            SELECT batch_name FROM $surveys_table WHERE batch_name IS NOT NULL AND batch_name != ''
            UNION
            SELECT batch_name FROM $teachers_table WHERE batch_name IS NOT NULL AND batch_name != ''
            UNION
            SELECT batch_name FROM {$wpdb->prefix}tes_students WHERE batch_name IS NOT NULL AND batch_name != ''
        ) AS combined_batches ORDER BY batch_name ASC
    ");

    // Fetch all surveys with resolved batch & teacher metadata
    $all_surveys = $wpdb->get_results("
        SELECT s.*,
               s.`group` AS survey_group,
               t.name AS teacher_name,
               t.department,
               t.phase,
               t.class_name,
               t.`group` AS teacher_group,
               COALESCE(NULLIF(TRIM(s.batch_name), ''), NULLIF(TRIM(t.batch_name), ''), '') AS resolved_batch
        FROM $surveys_table s
        LEFT JOIN $teachers_table t ON s.teacher_id = t.id
        ORDER BY s.id DESC
    ");

    $surveys_by_id = [];
    foreach ($all_surveys as $s) {
        $s->batch_label = trim((string) $s->resolved_batch) !== '' ? trim((string) $s->resolved_batch) : 'Unassigned Batch';
        $s->normalized_phase = function_exists('tes_normalize_student_phase')
            ? tes_normalize_student_phase($s->phase)
            : (trim((string) $s->phase) ?: 'Unassigned');
        $surveys_by_id[$s->id] = $s;
    }

    // Fetch all questions
    $all_questions = $wpdb->get_results("
        SELECT q.*, s.title AS survey_title
        FROM $questions_table q
        LEFT JOIN $surveys_table s ON q.survey_id = s.id
        ORDER BY s.id DESC, q.id ASC
    ");

    $grouped_questions = [];
    $total_explicit = 0;
    $total_implicit = 0;
    if ($all_questions) {
        foreach ($all_questions as $q) {
            $s_id = intval($q->survey_id);
            $grouped_questions[$s_id][] = $q;
            if (stripos((string) $q->question_type, 'implicit') !== false) {
                $total_implicit++;
            } else {
                $total_explicit++;
            }
        }
    }

    // Filter surveys based on toolbar filters
    $filtered_surveys = [];
    $empty_surveys_count = 0;
    foreach ($all_surveys as $s) {
        $q_cnt = isset($grouped_questions[$s->id]) ? count($grouped_questions[$s->id]) : 0;
        if ($q_cnt === 0) {
            $empty_surveys_count++;
        }

        if ($filter_batch !== '') {
            if ($filter_batch === '__unassigned__') {
                if ($s->batch_label !== 'Unassigned Batch') continue;
            } elseif (strcasecmp($s->batch_label, $filter_batch) !== 0) {
                continue;
            }
        }
        if ($filter_phase !== '' && strcasecmp($s->normalized_phase, $filter_phase) !== 0 && strcasecmp(trim((string) $s->phase), $filter_phase) !== 0) {
            continue;
        }
        if ($filter_qstatus === 'has' && $q_cnt === 0) continue;
        if ($filter_qstatus === 'empty' && $q_cnt > 0) continue;

        if ($search_term !== '') {
            $m_title   = stripos((string) $s->title, $search_term) !== false;
            $m_teacher = !empty($s->teacher_name) && stripos($s->teacher_name, $search_term) !== false;
            $m_dept    = !empty($s->department) && stripos($s->department, $search_term) !== false;
            $m_batch   = stripos($s->batch_label, $search_term) !== false;
            if (!$m_title && !$m_teacher && !$m_dept && !$m_batch) {
                continue;
            }
        }

        $filtered_surveys[] = $s;
    }

    // Organize filtered surveys hierarchically by Batch
    $batches_data = [];
    foreach ($filtered_surveys as $s) {
        $bl = $s->batch_label;
        if (!isset($batches_data[$bl])) {
            $batches_data[$bl] = [
                'name'       => $bl,
                'surveys'    => [],
                'q_total'    => 0,
                'empty_cnt'  => 0,
                'has_phase4' => false,
            ];
        }
        $q_cnt = isset($grouped_questions[$s->id]) ? count($grouped_questions[$s->id]) : 0;
        $batches_data[$bl]['surveys'][] = $s;
        $batches_data[$bl]['q_total'] += $q_cnt;
        if ($q_cnt === 0) $batches_data[$bl]['empty_cnt']++;
        if ($s->normalized_phase === 'Phase-IV') $batches_data[$bl]['has_phase4'] = true;
    }

    uksort($batches_data, function($a, $b) {
        if ($a === 'Unassigned Batch') return 1;
        if ($b === 'Unassigned Batch') return -1;
        return strnatcasecmp($a, $b);
    });

    // Partition Active vs Archived batches
    $active_batches = [];
    $archived_batches = [];
    foreach ($batches_data as $bl => $binfo) {
        $is_arch = function_exists('tes_is_batch_archived') ? tes_is_batch_archived($bl) : false;
        $binfo['is_archived'] = $is_arch;
        $binfo['archive_meta'] = ($is_arch && function_exists('tes_get_archived_batch_meta')) ? tes_get_archived_batch_meta($bl) : [];
        if ($is_arch) {
            $archived_batches[$bl] = $binfo;
        } else {
            $active_batches[$bl] = $binfo;
        }
    }

    // Selected survey's batch (for pre-selecting Batch dropdown in Add Question form)
    $selected_survey_batch = ($selected_survey_id > 0 && isset($surveys_by_id[$selected_survey_id]))
        ? $surveys_by_id[$selected_survey_id]->batch_label
        : '';

    $total_surveys_count   = count($all_surveys);
    $total_questions_count = count($all_questions);
    $bulk_nonce            = wp_create_nonce('tes_bulk_delete_questions_nonce');
    $archive_nonce         = wp_create_nonce('tes_batch_archive_nonce');
    ?>

    <div class="wrap tes-qb-wrap">
        <!-- Header -->
        <div class="tes-qb-header">
            <div>
                <h1 class="tes-qb-title">
                    <span class="dashicons dashicons-editor-help"></span>
                    Survey Question Builder
                </h1>
                <p class="tes-qb-subtitle">
                    Organize and build Explicit &amp; Implicit evaluation questions Batch-wise across all surveys.
                </p>
            </div>
            <div class="tes-qb-header-actions">
                <a href="<?php echo esc_url(admin_url('admin.php?page=tes-surveys')); ?>" class="tes-qb-btn tes-qb-btn-outline">
                    <span class="dashicons dashicons-plus-alt"></span> Create Teacher Survey
                </a>
                <button type="button" class="tes-qb-btn tes-qb-btn-primary" id="tes-qb-toggle-form">
                    <span class="dashicons dashicons-plus-alt2"></span> Add Question
                </button>
            </div>
        </div>

        <?php if ($is_just_created && $selected_survey_id > 0):
            $created_survey = isset($surveys_by_id[$selected_survey_id]) ? $surveys_by_id[$selected_survey_id] : null;
        ?>
            <div class="tes-qb-banner">
                <div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <span class="dashicons dashicons-yes-alt" style="color:#0284c7; font-size:22px; width:22px; height:22px;"></span>
                        <h3 style="margin:0; font-size:15.5px; font-weight:700; color:#0f172a;">Survey Automatically Set with Questions!</h3>
                    </div>
                    <p style="margin:5px 0 0; font-size:13.5px; color:#475569;">
                        Survey <strong>"<?php echo esc_html($created_survey ? $created_survey->title : 'New Survey'); ?>"</strong>
                        <?php if ($created_survey && $created_survey->batch_label !== 'Unassigned Batch'): ?>
                            (Batch: <strong><?php echo esc_html($created_survey->batch_label); ?></strong>)
                        <?php endif; ?>
                        <?php if ($created_survey && $created_survey->teacher_name): ?>
                            &bull; Teacher: <strong><?php echo esc_html($created_survey->teacher_name); ?></strong>
                        <?php endif; ?>
                        has been populated with <strong><?php echo $created_q_count > 0 ? $created_q_count : 'all'; ?> standard questions</strong>.
                    </p>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tes-surveys')); ?>" class="button">Create Another Survey</a>
                    <a href="#tes-survey-section-<?php echo esc_attr($selected_survey_id); ?>" class="button button-primary">View Questions Below &darr;</a>
                </div>
            </div>
        <?php endif; ?>

        <!-- Summary Statistics -->
        <div class="tes-qb-stats-grid">
            <div class="tes-qb-stat accent-blue">
                <div class="tes-qb-stat-label">Total Surveys</div>
                <div class="tes-qb-stat-value"><?php echo intval($total_surveys_count); ?></div>
                <div class="tes-qb-stat-sub"><?php echo intval(count($active_batches)); ?> Active &middot; <?php echo intval(count($archived_batches)); ?> Archived</div>
            </div>
            <div class="tes-qb-stat accent-indigo">
                <div class="tes-qb-stat-label">Total Questions</div>
                <div class="tes-qb-stat-value" id="tes-qb-stat-total"><?php echo intval($total_questions_count); ?></div>
                <div class="tes-qb-stat-sub">Across All Batches</div>
            </div>
            <div class="tes-qb-stat accent-teal">
                <div class="tes-qb-stat-label">Explicit Issues</div>
                <div class="tes-qb-stat-value" id="tes-qb-stat-explicit"><?php echo intval($total_explicit); ?></div>
                <div class="tes-qb-stat-sub">Teaching &amp; Core Subject</div>
            </div>
            <div class="tes-qb-stat accent-purple">
                <div class="tes-qb-stat-label">Implicit Issues</div>
                <div class="tes-qb-stat-value" id="tes-qb-stat-implicit"><?php echo intval($total_implicit); ?></div>
                <div class="tes-qb-stat-sub">Values &amp; Role Model</div>
            </div>
            <div class="tes-qb-stat accent-amber">
                <div class="tes-qb-stat-label">Empty Surveys</div>
                <div class="tes-qb-stat-value" id="tes-qb-stat-empty"><?php echo intval($empty_surveys_count); ?></div>
                <div class="tes-qb-stat-sub">Need Questions Assigned</div>
            </div>
        </div>

        <!-- Add Question Builder Form Panel -->
        <div class="tes-qb-panel" id="tes-qb-add-panel">
            <div class="tes-qb-panel-head">
                <h2>Add Question to Survey</h2>
                <span class="tes-qb-hint">Filter by Batch to quickly pick a survey and auto-load builder sub-questions.</span>
            </div>

            <form id="tes-add-question-form">
                <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('tes_add_question')); ?>">

                <div class="tes-qb-form-grid">
                    <div class="tes-qb-field">
                        <label for="tes_qb_form_batch">Batch Filter</label>
                        <select id="tes_qb_form_batch">
                            <option value="">All Batches</option>
                            <?php foreach ($batches_list as $bl): ?>
                                <option value="<?php echo esc_attr($bl); ?>" <?php selected($selected_survey_batch, $bl); ?>><?php echo esc_html($bl); ?></option>
                            <?php endforeach; ?>
                            <option value="Unassigned Batch" <?php selected($selected_survey_batch, 'Unassigned Batch'); ?>>Unassigned Batch</option>
                        </select>
                    </div>

                    <div class="tes-qb-field span-2">
                        <label for="survey_id">Target Survey *</label>
                        <select name="survey_id" id="survey_id" required>
                            <option value="">Select Survey</option>
                            <?php foreach ($all_surveys as $s): ?>
                                <option value="<?php echo esc_attr($s->id); ?>"
                                        data-batch="<?php echo esc_attr($s->batch_label); ?>"
                                        <?php selected($selected_survey_id, $s->id); ?>>
                                    <?php
                                    $label = $s->title;
                                    if (!empty($s->teacher_name)) $label .= ' (' . $s->teacher_name . ')';
                                    if ($s->batch_label !== 'Unassigned Batch') $label .= ' [' . $s->batch_label . ']';
                                    echo esc_html($label);
                                    ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="tes-qb-field">
                        <label for="question_type">Question Type *</label>
                        <select name="question_type" id="question_type" required>
                            <option value="Explicit Issues">Explicit Issues</option>
                            <option value="Implicit Issues">Implicit Issues</option>
                        </select>
                    </div>

                    <div class="tes-qb-field span-2">
                        <label for="question_text">Question Title *</label>
                        <input type="text" name="question_text" id="question_text" placeholder="Question Title" required>
                    </div>

                    <div class="tes-qb-field span-3">
                        <label for="sub_question_title">Sub Question *</label>
                        <select name="sub_question_title" id="sub_question_title" required>
                            <option value="">Select Sub Question</option>
                        </select>
                    </div>
                </div>

                <!-- Standard Answer Options Preview (Fixed) -->
                <div class="tes-qb-options-bar">
                    <span class="tes-qb-options-label">Standard Answer Scale:</span>
                    <?php
                    $std_options = ['Never', 'Once in a while', 'Sometimes', 'Most of the times', 'Almost always'];
                    foreach ($std_options as $idx => $opt):
                    ?>
                        <span class="tes-qb-opt-pill"><strong><?php echo intval($idx + 1); ?>.</strong> <?php echo esc_html($opt); ?></span>
                        <input type="hidden" name="options[]" value="<?php echo esc_attr($opt); ?>">
                    <?php endforeach; ?>
                </div>

                <div style="display:flex; justify-content:flex-end; align-items:center; gap:10px; margin-top:14px;">
                    <span class="spinner" id="tes-qb-spinner" style="float:none; margin:0;"></span>
                    <button type="submit" class="button button-primary button-large tes-qb-submit-btn">
                        + Add Question to Survey
                    </button>
                </div>
            </form>
        </div>

        <!-- Filter & View Toolbar -->
        <div class="tes-qb-panel tes-qb-toolbar">
            <form method="get" class="tes-qb-filter-form">
                <input type="hidden" name="page" value="tes-questions">

                <div class="tes-qb-search-wrap">
                    <span class="dashicons dashicons-search"></span>
                    <input type="text" name="s" id="tes_question_search_input" value="<?php echo esc_attr($search_term); ?>"
                           placeholder="Search survey, teacher, dept or batch..." autocomplete="off">
                    <div id="tes_question_search_suggestions" class="tes-qb-suggestions"></div>
                </div>

                <select name="filter_batch">
                    <option value="">All Batches</option>
                    <?php foreach ($batches_list as $bl): ?>
                        <option value="<?php echo esc_attr($bl); ?>" <?php selected($filter_batch, $bl); ?>><?php echo esc_html($bl); ?></option>
                    <?php endforeach; ?>
                    <option value="__unassigned__" <?php selected($filter_batch, '__unassigned__'); ?>>Unassigned Batch</option>
                </select>

                <select name="filter_phase">
                    <option value="">All Phases</option>
                    <?php foreach ($standard_phases as $sp): ?>
                        <option value="<?php echo esc_attr($sp); ?>" <?php selected($filter_phase, $sp); ?>><?php echo esc_html($sp); ?></option>
                    <?php endforeach; ?>
                </select>

                <select name="filter_qstatus">
                    <option value="">All Surveys</option>
                    <option value="has" <?php selected($filter_qstatus, 'has'); ?>>Has Questions</option>
                    <option value="empty" <?php selected($filter_qstatus, 'empty'); ?>>0 Questions (Empty)</option>
                </select>

                <button type="submit" class="button button-primary">Apply Filter</button>
                <?php if ($has_active_filter): ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tes-questions')); ?>" class="button">Reset</a>
                <?php endif; ?>
            </form>

            <div class="tes-qb-viewbar">
                <div class="tes-qb-seg">
                    <button type="button" class="tes-qb-seg-btn active" data-view="batch">
                        <span class="dashicons dashicons-networking"></span> Batch Wise (<span id="tes-qb-active-cnt"><?php echo intval(count($active_batches)); ?></span>)
                    </button>
                    <button type="button" class="tes-qb-seg-btn" data-view="all">
                        <span class="dashicons dashicons-list-view"></span> All Surveys
                    </button>
                    <button type="button" class="tes-qb-seg-btn" data-view="archive">
                        <span class="dashicons dashicons-archive"></span> Archive (<span id="tes-qb-archive-cnt"><?php echo intval(count($archived_batches)); ?></span>)
                    </button>
                </div>
                <div style="display:flex; gap:6px; align-items:center;">
                    <button type="button" class="button button-small" id="tes-qb-expand-all">Expand All</button>
                    <button type="button" class="button button-small" id="tes-qb-collapse-all">Collapse All</button>
                </div>
            </div>
        </div>

        <?php
        // Helper closure to render a single survey accordion card
        $render_survey_block = function($s_info, $is_selected_survey, $auto_expand) use ($grouped_questions, $selected_survey_id) {
            $s_id = intval($s_info->id);
            $questions_in_survey = isset($grouped_questions[$s_id]) ? $grouped_questions[$s_id] : [];
            $q_count = count($questions_in_survey);
            $teacher_info = !empty($s_info->teacher_name)
                ? $s_info->teacher_name . (!empty($s_info->department) ? ' (' . $s_info->department . ')' : '')
                : '';
            $disp_group = !empty($s_info->survey_group) ? $s_info->survey_group : (!empty($s_info->teacher_group) ? $s_info->teacher_group : '');
            $is_open = ($auto_expand || $is_selected_survey);
            $p_slug = function_exists('tes_get_phase_slug') ? tes_get_phase_slug($s_info->normalized_phase) : 'phase-other';
        ?>
            <div class="tes-survey-section <?php echo $is_selected_survey ? 'is-selected' : ''; ?>"
                 id="tes-survey-section-<?php echo esc_attr($s_id); ?>"
                 data-survey-id="<?php echo esc_attr($s_id); ?>"
                 data-batch-name="<?php echo esc_attr($s_info->batch_label); ?>">
                <div class="tes-survey-title <?php echo $is_open ? 'active' : ''; ?>" role="button" tabindex="0">
                    <div class="tes-survey-title-left">
                        <span class="tes-s-name"><?php echo esc_html($s_info->title); ?></span>
                        <?php if ($teacher_info): ?>
                            <span class="tes-s-teacher">&bull; <?php echo esc_html($teacher_info); ?></span>
                        <?php endif; ?>
                        <span class="tes-qb-badge phase <?php echo esc_attr($p_slug); ?>"><?php echo esc_html($s_info->normalized_phase); ?></span>
                        <?php if (!empty($s_info->class_name)): ?>
                            <span class="tes-qb-badge neutral"><?php echo esc_html($s_info->class_name); ?></span>
                        <?php endif; ?>
                        <?php if (!empty($disp_group) && strcasecmp($disp_group, 'all') !== 0): ?>
                            <span class="tes-qb-badge group"><?php echo esc_html(stripos($disp_group, 'group') === 0 ? $disp_group : 'Group ' . $disp_group); ?></span>
                        <?php endif; ?>
                        <span class="tes-qb-badge <?php echo $q_count > 0 ? 'count' : 'warn'; ?>" data-qcount-badge="<?php echo esc_attr($s_id); ?>">
                            <strong><?php echo intval($q_count); ?></strong> <?php echo $q_count === 1 ? 'question' : 'questions'; ?>
                        </span>
                        <?php if ($is_selected_survey): ?>
                            <span class="tes-qb-badge active-tag">Active / Set</span>
                        <?php endif; ?>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <a href="<?php echo esc_url(admin_url('admin.php?page=tes-dashboard&survey_id=' . $s_id)); ?>"
                           class="button button-small tes-stop-prop" title="View Results">Results</a>
                        <span class="dashicons dashicons-arrow-down-alt2 toggle-icon"></span>
                    </div>
                </div>

                <div class="tes-questions-table-container" style="<?php echo $is_open ? 'display:block;' : 'display:none;'; ?>">
                    <?php if ($q_count > 0): ?>
                        <div class="tes-qb-bulkbar">
                            <span class="tes-qb-bulk-label">Manage questions for this survey</span>
                            <button type="submit" name="tes_bulk_delete_questions" class="button button-small tes-qb-danger-btn"
                                    onclick="return confirm('Are you sure you want to delete the selected questions?');">
                                Delete Selected
                            </button>
                        </div>
                        <div style="overflow-x:auto;">
                            <table class="tes-qb-table">
                                <thead>
                                    <tr>
                                        <th class="col-check"><input type="checkbox" class="select-all-survey-questions"></th>
                                        <th>Type</th>
                                        <th>Question</th>
                                        <th>Sub Question</th>
                                        <th>Options</th>
                                        <th>Date</th>
                                        <th style="text-align:right;">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="tes-survey-tbody-<?php echo esc_attr($s_id); ?>">
                                    <?php foreach ($questions_in_survey as $q):
                                        $is_imp = stripos((string) $q->question_type, 'implicit') !== false;
                                    ?>
                                        <tr>
                                            <td class="col-check"><input type="checkbox" name="question_ids[]" value="<?php echo esc_attr($q->id); ?>"></td>
                                            <td>
                                                <span class="tes-qb-type-badge <?php echo $is_imp ? 'implicit' : 'explicit'; ?>">
                                                    <?php echo esc_html($q->question_type); ?>
                                                </span>
                                            </td>
                                            <td><?php echo esc_html($q->question_text); ?></td>
                                            <td><strong><?php echo esc_html($q->sub_question_title); ?></strong></td>
                                            <td><span class="tes-qb-opts-text"><?php echo esc_html($q->options); ?></span></td>
                                            <td style="white-space:nowrap; color:#64748b; font-size:12px;"><?php echo esc_html($q->created_at); ?></td>
                                            <td style="text-align:right; white-space:nowrap;">
                                                <a class="button button-small tes-qb-danger-btn"
                                                   href="<?php echo esc_url(admin_url('admin.php?page=tes-questions&delete=' . $q->id . ($selected_survey_id ? '&survey_id=' . $selected_survey_id : ''))); ?>"
                                                   onclick="return confirm('Are you sure you want to delete this question?');">
                                                   Delete
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="tes-qb-empty-survey" id="tes-survey-empty-<?php echo esc_attr($s_id); ?>">
                            <div style="color:#92400e; font-size:13.5px;">
                                This survey has <strong>0 questions</strong> assigned yet.
                            </div>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=tes-questions&auto_assign_questions=' . $s_id . '&survey_id=' . $s_id)); ?>"
                               class="button button-primary button-small">
                                &#9889; Set Questions Automatically from Builder
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php }; ?>

        <form method="post">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr($bulk_nonce); ?>">

            <!-- BATCH WISE VIEW (ACTIVE) -->
            <div id="tes-qb-batch-view">
                <div id="tes-qb-active-empty" class="tes-qb-panel" style="text-align:center; padding:38px 20px; <?php echo empty($active_batches) ? '' : 'display:none;'; ?>">
                    <span class="dashicons dashicons-editor-help" style="font-size:36px; width:36px; height:36px; color:#94a3b8; margin-bottom:8px;"></span>
                    <h3 style="margin:0 0 6px; color:#1e293b;">No Active Batches Found</h3>
                    <p style="margin:0; color:#64748b;"><?php echo $has_active_filter ? 'Try adjusting or resetting your filters above.' : 'Create a Teacher Survey or check the Archive tab.'; ?></p>
                </div>

                <?php
                $b_idx = 0;
                foreach ($active_batches as $batch_label => $batch):
                    $contains_selected = ($selected_survey_id > 0 && $selected_survey_batch === $batch_label);
                    $is_batch_open = ($has_active_filter || $contains_selected || count($active_batches) === 1 || $b_idx === 0);
                ?>
                    <div class="tes-qb-batch-card <?php echo $is_batch_open ? 'is-open' : ''; ?>"
                         data-batch-name="<?php echo esc_attr($batch_label); ?>"
                         data-archived="0">
                        <div class="tes-qb-batch-header" role="button" tabindex="0">
                            <div class="tes-qb-batch-title">
                                <span class="tes-qb-batch-icon"><span class="dashicons dashicons-portfolio"></span></span>
                                <div>
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                        <h3><?php echo esc_html($batch_label); ?></h3>
                                        <?php if ($batch['has_phase4']): ?>
                                            <span class="tes-qb-p4-ready">Phase-IV Ready</span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="tes-qb-batch-meta">
                                        <strong><?php echo intval(count($batch['surveys'])); ?></strong> Surveys &middot;
                                        <strong class="tes-qb-batch-qtotal"><?php echo intval($batch['q_total']); ?></strong> Questions
                                        <?php if ($batch['empty_cnt'] > 0): ?>
                                            &middot; <span style="color:#b45309; font-weight:600;"><?php echo intval($batch['empty_cnt']); ?> empty</span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </div>

                            <div style="display:flex; align-items:center; gap:8px;">
                                <button type="button" class="button button-small tes-archive-batch-btn" data-batch-name="<?php echo esc_attr($batch_label); ?>">
                                    Archive
                                </button>
                                <span class="tes-qb-chevron"><span class="dashicons dashicons-arrow-down-alt2"></span></span>
                            </div>
                        </div>

                        <div class="tes-qb-batch-body" style="<?php echo $is_batch_open ? '' : 'display:none;'; ?>">
                            <?php foreach ($batch['surveys'] as $s_info):
                                $is_sel = ($selected_survey_id > 0 && intval($s_info->id) === $selected_survey_id);
                                $render_survey_block($s_info, $is_sel, !empty($search_term));
                            endforeach; ?>
                        </div>
                    </div>
                <?php
                    $b_idx++;
                endforeach;
                ?>
            </div>

            <!-- ALL SURVEYS FLAT ACCORDION VIEW -->
            <div id="tes-qb-all-view" style="display:none;">
                <?php if (!empty($filtered_surveys)): ?>
                    <?php foreach ($filtered_surveys as $s_info):
                        $is_sel = ($selected_survey_id > 0 && intval($s_info->id) === $selected_survey_id);
                        $render_survey_block($s_info, $is_sel, !empty($search_term));
                    endforeach; ?>
                <?php else: ?>
                    <div class="tes-qb-panel" style="text-align:center; padding:36px 20px;">
                        <p style="margin:0; color:#64748b;">No surveys match your filter criteria.</p>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ARCHIVE VIEW -->
            <div id="tes-qb-archive-view" style="display:none;">
                <div class="tes-qb-archive-banner">
                    <span class="dashicons dashicons-archive"></span>
                    <div>
                        <strong>Archived Batches</strong>
                        <span>Batches manually archived after completing Phase-IV. Questions remain accessible and batches can be restored anytime.</span>
                    </div>
                </div>
                <div id="tes-qb-archive-empty" class="tes-qb-panel" style="text-align:center; padding:38px 20px; <?php echo empty($archived_batches) ? '' : 'display:none;'; ?>">
                    <span class="dashicons dashicons-archive" style="font-size:36px; width:36px; height:36px; color:#94a3b8; margin-bottom:8px;"></span>
                    <h3 style="margin:0 0 6px; color:#1e293b;">No Archived Batches</h3>
                    <p style="margin:0; color:#64748b;">Click <strong>Archive</strong> on any active batch card to move it here.</p>
                </div>
                <?php foreach ($archived_batches as $batch_label => $batch):
                    $arch_date = !empty($batch['archive_meta']['archived_at']) ? date('M j, Y', strtotime($batch['archive_meta']['archived_at'])) : '';
                ?>
                    <div class="tes-qb-batch-card is-archived"
                         data-batch-name="<?php echo esc_attr($batch_label); ?>"
                         data-archived="1">
                        <div class="tes-qb-batch-header" role="button" tabindex="0">
                            <div class="tes-qb-batch-title">
                                <span class="tes-qb-batch-icon is-archived"><span class="dashicons dashicons-archive"></span></span>
                                <div>
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                        <h3><?php echo esc_html($batch_label); ?></h3>
                                        <span class="tes-qb-arch-badge">Archived<?php echo $arch_date ? ' &middot; ' . esc_html($arch_date) : ''; ?></span>
                                    </div>
                                    <span class="tes-qb-batch-meta">
                                        <strong><?php echo intval(count($batch['surveys'])); ?></strong> Surveys &middot;
                                        <strong class="tes-qb-batch-qtotal"><?php echo intval($batch['q_total']); ?></strong> Questions
                                    </span>
                                </div>
                            </div>

                            <div style="display:flex; align-items:center; gap:8px;">
                                <button type="button" class="button button-small tes-restore-batch-btn" data-batch-name="<?php echo esc_attr($batch_label); ?>">&#8634; Restore</button>
                                <span class="tes-qb-chevron"><span class="dashicons dashicons-arrow-down-alt2"></span></span>
                            </div>
                        </div>

                        <div class="tes-qb-batch-body" style="display:none;">
                            <?php foreach ($batch['surveys'] as $s_info):
                                $render_survey_block($s_info, false, false);
                            endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </form>

        <div id="tes-qb-toast" class="tes-qb-toast" role="status" aria-live="polite"></div>
    </div>

    <style>
        .tes-qb-wrap {
            max-width: 1360px;
            margin-top: 16px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
        }
        .tes-qb-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 18px;
        }
        .tes-qb-title {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 4px;
            padding: 0;
            font-size: 24px;
            font-weight: 700;
            color: #0f172a;
        }
        .tes-qb-title .dashicons {
            color: #0284c7;
            font-size: 26px;
            width: 26px;
            height: 26px;
        }
        .tes-qb-subtitle { margin: 0; color: #64748b; font-size: 13.5px; }
        .tes-qb-header-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .tes-qb-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: all 0.15s;
        }
        .tes-qb-btn .dashicons { font-size: 16px; width: 16px; height: 16px; }
        .tes-qb-btn-outline { background: #fff; border: 1px solid #cbd5e1; color: #1e293b; }
        .tes-qb-btn-outline:hover { border-color: #0284c7; color: #0284c7; }
        .tes-qb-btn-primary { background: #0284c7; border: 1px solid #0284c7; color: #fff; }
        .tes-qb-btn-primary:hover { background: #0369a1; border-color: #0369a1; color: #fff; }

        .tes-qb-banner {
            border-left: 4px solid #0284c7;
            background: #fff;
            border: 1px solid #bae6fd;
            border-left-width: 4px;
            border-left-color: #0284c7;
            padding: 16px 20px;
            margin-bottom: 18px;
            border-radius: 10px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }

        /* Stats */
        .tes-qb-stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }
        .tes-qb-stat {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 14px 16px;
            border-top: 3px solid #cbd5e1;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
        }
        .tes-qb-stat.accent-blue   { border-top-color: #0284c7; }
        .tes-qb-stat.accent-indigo { border-top-color: #4f46e5; }
        .tes-qb-stat.accent-teal   { border-top-color: #0d9488; }
        .tes-qb-stat.accent-purple { border-top-color: #7c3aed; }
        .tes-qb-stat.accent-amber  { border-top-color: #d97706; }
        .tes-qb-stat-label { font-size: 11.5px; font-weight: 700; color: #475569; text-transform: uppercase; letter-spacing: 0.4px; }
        .tes-qb-stat-value { font-size: 25px; font-weight: 700; color: #0f172a; margin: 4px 0 2px; line-height: 1.2; }
        .tes-qb-stat-sub { font-size: 12px; color: #94a3b8; }

        /* Panels */
        .tes-qb-panel {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 18px 20px;
            margin-bottom: 16px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
        }
        .tes-qb-panel-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 14px;
            padding-bottom: 10px;
            border-bottom: 1px solid #f1f5f9;
        }
        .tes-qb-panel-head h2 { margin: 0; font-size: 16px; font-weight: 700; color: #0f172a; }
        .tes-qb-hint { font-size: 12.5px; color: #64748b; }

        /* Form Grid */
        .tes-qb-form-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px 14px;
        }
        .tes-qb-field { display: flex; flex-direction: column; }
        .tes-qb-field.span-2 { grid-column: span 2; }
        .tes-qb-field.span-3 { grid-column: span 3; }
        .tes-qb-field label { font-size: 12px; font-weight: 600; color: #334155; margin-bottom: 5px; }
        .tes-qb-field input,
        .tes-qb-field select {
            width: 100%;
            max-width: 100%;
            height: 36px;
            padding: 6px 10px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            font-size: 13px;
            box-sizing: border-box;
        }
        @media (max-width: 900px) {
            .tes-qb-form-grid { grid-template-columns: 1fr; }
            .tes-qb-field.span-2, .tes-qb-field.span-3 { grid-column: span 1; }
        }

        .tes-qb-options-bar {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 7px;
            margin-top: 14px;
            padding: 10px 12px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
        }
        .tes-qb-options-label { font-size: 12px; font-weight: 700; color: #475569; margin-right: 4px; }
        .tes-qb-opt-pill {
            font-size: 12px;
            color: #334155;
            background: #fff;
            border: 1px solid #cbd5e1;
            padding: 3px 10px;
            border-radius: 999px;
        }
        .tes-qb-submit-btn {
            background: #0284c7 !important;
            border-color: #0284c7 !important;
            font-weight: 600 !important;
            border-radius: 7px !important;
        }

        /* Toolbar */
        .tes-qb-toolbar { padding: 14px 16px; display: flex; flex-direction: column; gap: 12px; }
        .tes-qb-filter-form { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .tes-qb-search-wrap { position: relative; flex: 1; min-width: 220px; }
        .tes-qb-search-wrap .dashicons {
            position: absolute;
            left: 10px;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            font-size: 16px;
            width: 16px;
            height: 16px;
        }
        .tes-qb-search-wrap input {
            width: 100%;
            height: 34px;
            padding: 6px 10px 6px 32px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 13px;
        }
        .tes-qb-filter-form select { height: 34px; border-radius: 6px; border-color: #cbd5e1; font-size: 13px; min-width: 130px; }
        .tes-qb-suggestions {
            display: none;
            position: absolute;
            top: calc(100% + 4px);
            left: 0;
            right: 0;
            background: #fff;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            z-index: 1000;
            max-height: 280px;
            overflow-y: auto;
            box-shadow: 0 8px 20px rgba(15, 23, 42, 0.12);
        }
        .tes-suggestion-item { padding: 8px 12px; cursor: pointer; border-bottom: 1px solid #f1f5f9; font-size: 13px; }
        .tes-suggestion-item:hover { background: #f0f9ff; color: #0284c7; }
        .tes-suggestion-item:last-child { border-bottom: none; }

        .tes-qb-viewbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            padding-top: 10px;
            border-top: 1px solid #f1f5f9;
        }
        .tes-qb-seg { display: inline-flex; background: #f1f5f9; padding: 3px; border-radius: 8px; gap: 2px; }
        .tes-qb-seg-btn {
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
        }
        .tes-qb-seg-btn .dashicons { font-size: 15px; width: 15px; height: 15px; }
        .tes-qb-seg-btn.active { background: #fff; color: #0f172a; box-shadow: 0 1px 2px rgba(0,0,0,0.08); }

        /* Batch Cards */
        .tes-qb-batch-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            margin-bottom: 14px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
        }
        .tes-qb-batch-card.is-open { border-color: #7dd3fc; box-shadow: 0 4px 12px rgba(2, 132, 199, 0.07); }
        .tes-qb-batch-card.is-archived { border-color: #cbd5e1; background: #fcfcfd; }
        .tes-qb-batch-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            padding: 14px 18px;
            cursor: pointer;
            user-select: none;
            background: #fff;
            flex-wrap: wrap;
        }
        .tes-qb-batch-header:hover { background: #f8fafc; }
        .tes-qb-batch-card.is-open .tes-qb-batch-header { background: #f8fafc; border-bottom: 1px solid #e2e8f0; }
        .tes-qb-batch-title { display: flex; align-items: center; gap: 12px; }
        .tes-qb-batch-icon {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            background: linear-gradient(135deg, #0284c7, #0369a1);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .tes-qb-batch-icon.is-archived { background: linear-gradient(135deg, #64748b, #475569); }
        .tes-qb-batch-title h3 { margin: 0; font-size: 16px; font-weight: 700; color: #0f172a; }
        .tes-qb-batch-meta { font-size: 12.5px; color: #64748b; }
        .tes-qb-chevron {
            width: 28px;
            height: 28px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f1f5f9;
            color: #475569;
            transition: transform 0.2s;
        }
        .tes-qb-batch-card.is-open .tes-qb-chevron { transform: rotate(180deg); background: #e0f2fe; color: #0284c7; }
        .tes-qb-batch-body { padding: 14px 16px 6px; background: #f8fafc; }

        /* Survey Accordion inside Batch */
        .tes-survey-section {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            margin-bottom: 10px;
            overflow: hidden;
        }
        .tes-survey-section.is-selected {
            border: 2px solid #0284c7;
            box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.12);
        }
        .tes-survey-title {
            padding: 12px 14px;
            cursor: pointer;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .tes-survey-title:hover { background: #f8fafc; }
        .tes-survey-title-left { display: flex; align-items: center; gap: 7px; flex-wrap: wrap; }
        .tes-s-name { font-weight: 700; color: #0f172a; font-size: 14px; }
        .tes-s-teacher { color: #64748b; font-size: 12.5px; }
        .tes-survey-title .toggle-icon { color: #64748b; transition: transform 0.2s; }
        .tes-survey-title.active .toggle-icon { transform: rotate(180deg); color: #0284c7; }
        .tes-questions-table-container { border-top: 1px solid #e2e8f0; background: #fff; }

        /* Badges */
        .tes-qb-badge {
            display: inline-flex;
            align-items: center;
            font-size: 11px;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 999px;
            border: 1px solid transparent;
            white-space: nowrap;
        }
        .tes-qb-badge.phase.phase-1 { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; }
        .tes-qb-badge.phase.phase-2 { background: #f5f3ff; color: #6d28d9; border-color: #ddd6fe; }
        .tes-qb-badge.phase.phase-3 { background: #f0fdfa; color: #0f766e; border-color: #99f6e4; }
        .tes-qb-badge.phase.phase-4 { background: #fffbeb; color: #b45309; border-color: #fde68a; }
        .tes-qb-badge.phase.phase-other { background: #f1f5f9; color: #475569; border-color: #cbd5e1; }
        .tes-qb-badge.neutral { background: #f1f5f9; color: #475569; border-color: #e2e8f0; }
        .tes-qb-badge.group { background: #e0f2fe; color: #0369a1; border-color: #bae6fd; }
        .tes-qb-badge.count { background: #e2e8f0; color: #1e293b; }
        .tes-qb-badge.warn { background: #fef3c7; color: #b45309; border-color: #fde68a; }
        .tes-qb-badge.active-tag { background: #0284c7; color: #fff; }

        .tes-qb-p4-ready { background:#dcfce7; color:#15803d; border:1px solid #86efac; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; }
        .tes-qb-arch-badge { background:#e2e8f0; color:#334155; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; }
        .tes-archive-batch-btn { color:#92400e !important; border-color:#fcd34d !important; background:#fffbeb !important; font-weight:600 !important; }
        .tes-archive-batch-btn:hover { background:#d97706 !important; color:#fff !important; border-color:#d97706 !important; }
        .tes-restore-batch-btn { color:#15803d !important; border-color:#86efac !important; background:#f0fdf4 !important; font-weight:600 !important; }
        .tes-restore-batch-btn:hover { background:#16a34a !important; color:#fff !important; border-color:#16a34a !important; }
        .tes-qb-archive-banner {
            display: flex;
            align-items: center;
            gap: 12px;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-left: 4px solid #64748b;
            border-radius: 10px;
            padding: 12px 16px;
            margin-bottom: 14px;
            color: #334155;
            font-size: 13px;
        }
        .tes-qb-archive-banner strong { display: block; color: #0f172a; margin-bottom: 2px; }

        /* Question Table */
        .tes-qb-bulkbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 14px;
            background: #fcfcfd;
            border-bottom: 1px solid #f1f5f9;
        }
        .tes-qb-bulk-label { font-size: 12px; font-weight: 600; color: #64748b; }
        .tes-qb-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .tes-qb-table thead th {
            background: #f8fafc;
            color: #475569;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 9px 12px;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
        }
        .tes-qb-table tbody td {
            padding: 10px 12px;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
        }
        .tes-qb-table tbody tr:hover { background: #f8fafc; }
        .tes-qb-table .col-check { width: 34px; text-align: center; }
        .tes-qb-type-badge {
            display: inline-block;
            font-size: 11px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 5px;
            white-space: nowrap;
        }
        .tes-qb-type-badge.explicit { background: #ccfbf1; color: #0f766e; border: 1px solid #99f6e4; }
        .tes-qb-type-badge.implicit { background: #ede9fe; color: #6d28d9; border: 1px solid #ddd6fe; }
        .tes-qb-opts-text { font-size: 11.5px; color: #64748b; }
        .tes-qb-danger-btn { color: #b91c1c !important; border-color: #fca5a5 !important; background: #fff !important; }
        .tes-qb-danger-btn:hover { background: #dc2626 !important; color: #fff !important; border-color: #dc2626 !important; }
        .tes-qb-empty-survey {
            padding: 16px 18px;
            background: #fffbeb;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }

        /* Toast */
        .tes-qb-toast {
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
        .tes-qb-toast.show { opacity: 1; transform: translateY(0); }
        .tes-qb-toast.success { background: #15803d; }
        .tes-qb-toast.error { background: #b91c1c; }
    </style>

    <script>
    var ajaxurl = '<?php echo esc_url(admin_url('admin-ajax.php')); ?>';
    var explicitQuestions = <?php echo wp_json_encode(tes_get_builder_subquestions('Explicit Issues')); ?>;
    var implicitQuestions = <?php echo wp_json_encode(tes_get_builder_subquestions('Implicit Issues')); ?>;

    jQuery(document).ready(function($) {
        var archiveNonce = <?php echo wp_json_encode($archive_nonce); ?>;
        var toastTimer = null;

        function showToast(msg, type) {
            var $t = $('#tes-qb-toast');
            $t.removeClass('success error').addClass(type || 'success').text(msg).addClass('show');
            if (toastTimer) clearTimeout(toastTimer);
            toastTimer = setTimeout(function() { $t.removeClass('show'); }, 3500);
        }

        // Toggle Add Question Panel
        $('#tes-qb-toggle-form').on('click', function() {
            $('#tes-qb-add-panel').slideToggle(200);
        });

        // Batch -> Target Survey dynamic filter inside Add Question form
        var $formBatch = $('#tes_qb_form_batch');
        var $formSurvey = $('#survey_id');
        function filterFormSurveysByBatch() {
            var selectedBatch = $formBatch.val();
            $formSurvey.find('option').each(function() {
                var $opt = $(this);
                if (!$opt.val()) { $opt.show(); return; }
                var optBatch = $opt.data('batch') || 'Unassigned Batch';
                if (!selectedBatch || optBatch === selectedBatch) {
                    $opt.show();
                } else {
                    $opt.hide();
                }
            });
            var cur = $formSurvey.val();
            if (cur && $formSurvey.find('option[value="' + cur + '"]').is(':hidden')) {
                $formSurvey.val('');
            }
        }
        $formBatch.on('change', filterFormSurveysByBatch);
        filterFormSurveysByBatch();

        // View Switcher (Batch Wise / All Surveys / Archive)
        $('.tes-qb-seg-btn').on('click', function() {
            var view = $(this).data('view');
            $('.tes-qb-seg-btn').removeClass('active');
            $(this).addClass('active');
            $('#tes-qb-batch-view, #tes-qb-all-view, #tes-qb-archive-view').hide();
            if (view === 'batch') {
                $('#tes-qb-batch-view').show();
            } else if (view === 'archive') {
                $('#tes-qb-archive-view').show();
            } else {
                $('#tes-qb-all-view').show();
            }
            try { sessionStorage.setItem('tes_qb_view', view); } catch(e) {}
        });

        try {
            var savedQbView = sessionStorage.getItem('tes_qb_view');
            if (savedQbView === 'all' || savedQbView === 'archive') {
                $('.tes-qb-seg-btn[data-view="' + savedQbView + '"]').trigger('click');
            }
        } catch(e) {}

        // Batch Card Accordion
        $(document).on('click', '.tes-qb-batch-header', function(e) {
            if ($(e.target).closest('.tes-archive-batch-btn, .tes-restore-batch-btn').length) return;
            var $card = $(this).closest('.tes-qb-batch-card');
            $card.toggleClass('is-open');
            $card.find('.tes-qb-batch-body').slideToggle(200);
        });

        // Survey Accordion
        $(document).on('click', '.tes-survey-title', function(e) {
            if ($(e.target).closest('.tes-stop-prop').length) return;
            $(this).toggleClass('active');
            $(this).next('.tes-questions-table-container').slideToggle(180);
        });

        // Expand / Collapse All
        $('#tes-qb-expand-all').on('click', function() {
            $('.tes-qb-batch-card').addClass('is-open').find('.tes-qb-batch-body').slideDown(180);
        });
        $('#tes-qb-collapse-all').on('click', function() {
            $('.tes-qb-batch-card').removeClass('is-open').find('.tes-qb-batch-body').slideUp(180);
        });

        // Select All inside a survey table
        $(document).on('click', '.select-all-survey-questions', function() {
            $(this).closest('.tes-questions-table-container').find('tbody input[name="question_ids[]"]').prop('checked', this.checked);
        });

        // Archive / Restore Batch
        function refreshQbArchiveCounts() {
            var aCnt = $('#tes-qb-batch-view .tes-qb-batch-card').length;
            var arCnt = $('#tes-qb-archive-view .tes-qb-batch-card').length;
            $('#tes-qb-active-cnt').text(aCnt);
            $('#tes-qb-archive-cnt').text(arCnt);
            $('#tes-qb-active-empty').toggle(aCnt === 0);
            $('#tes-qb-archive-empty').toggle(arCnt === 0);
        }

        $(document).on('click', '.tes-archive-batch-btn', function(e) {
            e.stopPropagation();
            var $btn = $(this), batchName = $btn.data('batch-name'), $card = $btn.closest('.tes-qb-batch-card');
            if (!batchName || !confirm('Move batch "' + batchName + '" to Archive?\nYou can view and restore it anytime.')) return;
            $btn.prop('disabled', true).text('Archiving...');
            $.post(ajaxurl, { action: 'tes_archive_batch', nonce: archiveNonce, batch_name: batchName }, function(res) {
                if (res.success) {
                    $card.slideUp(200, function() {
                        $card.addClass('is-archived').removeClass('is-open');
                        $card.find('.tes-qb-batch-body').hide();
                        $card.find('.tes-qb-batch-icon').addClass('is-archived').html('<span class="dashicons dashicons-archive"></span>');
                        $card.find('.tes-qb-p4-ready').remove();
                        $card.find('.tes-qb-batch-title h3').after('<span class="tes-qb-arch-badge">Archived &middot; ' + $('<div>').text(res.data.archived_at || '').html() + '</span>');
                        $btn.replaceWith('<button type="button" class="button button-small tes-restore-batch-btn" data-batch-name="' + $('<div>').text(batchName).html() + '">&#8634; Restore</button>');
                        $('#tes-qb-archive-view').append($card);
                        $card.show();
                        refreshQbArchiveCounts();
                    });
                    showToast(res.data.message || 'Batch archived.', 'success');
                } else {
                    $btn.prop('disabled', false).text('Archive');
                    showToast(res.data || 'Could not archive batch.', 'error');
                }
            }, 'json');
        });

        $(document).on('click', '.tes-restore-batch-btn', function(e) {
            e.stopPropagation();
            var $btn = $(this), batchName = $btn.data('batch-name'), $card = $btn.closest('.tes-qb-batch-card');
            if (!batchName || !confirm('Restore batch "' + batchName + '" back to Active?')) return;
            $btn.prop('disabled', true).text('Restoring...');
            $.post(ajaxurl, { action: 'tes_restore_batch', nonce: archiveNonce, batch_name: batchName }, function(res) {
                if (res.success) {
                    $card.slideUp(200, function() {
                        $card.removeClass('is-archived is-open');
                        $card.find('.tes-qb-batch-body').hide();
                        $card.find('.tes-qb-batch-icon').removeClass('is-archived').html('<span class="dashicons dashicons-portfolio"></span>');
                        $card.find('.tes-qb-arch-badge').remove();
                        $btn.replaceWith('<button type="button" class="button button-small tes-archive-batch-btn" data-batch-name="' + $('<div>').text(batchName).html() + '">Archive</button>');
                        $('#tes-qb-batch-view').append($card);
                        $card.show();
                        refreshQbArchiveCounts();
                    });
                    showToast(res.data.message || 'Batch restored.', 'success');
                } else {
                    $btn.prop('disabled', false).html('&#8634; Restore');
                    showToast(res.data || 'Could not restore batch.', 'error');
                }
            }, 'json');
        });

        // Auto-scroll to newly created/selected survey
        <?php if ($selected_survey_id > 0): ?>
        var $targetSec = $('#tes-survey-section-<?php echo intval($selected_survey_id); ?>');
        if ($targetSec.length) {
            setTimeout(function() {
                $('html, body').animate({ scrollTop: $targetSec.offset().top - 80 }, 350);
            }, 150);
        }
        <?php endif; ?>

        // Add Question AJAX
        $('#tes-add-question-form').on('submit', function(e) {
            e.preventDefault();
            var $spinner = $('#tes-qb-spinner');
            var formData = new FormData(this);
            formData.append('action', 'tes_add_question');
            $spinner.addClass('is-active');

            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                success: function(response) {
                    $spinner.removeClass('is-active');
                    if (response.success) {
                        var data = response.data;
                        var sId = data.survey_id || $('#survey_id').val();
                        var isImp = String(data.question_type || '').toLowerCase().indexOf('implicit') !== -1;
                        var badgeCls = isImp ? 'implicit' : 'explicit';
                        var newRow = '<tr>' +
                            '<td class="col-check"><input type="checkbox" name="question_ids[]" value="' + data.id + '"></td>' +
                            '<td><span class="tes-qb-type-badge ' + badgeCls + '">' + $('<div>').text(data.question_type).html() + '</span></td>' +
                            '<td>' + $('<div>').text(data.question_text).html() + '</td>' +
                            '<td><strong>' + $('<div>').text(data.sub_question_title || '').html() + '</strong></td>' +
                            '<td><span class="tes-qb-opts-text">' + $('<div>').text(data.options).html() + '</span></td>' +
                            '<td style="white-space:nowrap; color:#64748b; font-size:12px;">' + $('<div>').text(data.created_at).html() + '</td>' +
                            '<td style="text-align:right;"><a class="button button-small tes-qb-danger-btn" href="?page=tes-questions&delete=' + data.id + '">Delete</a></td>' +
                            '</tr>';

                        var $targetTbody = $('#tes-survey-tbody-' + sId);
                        if ($targetTbody.length) {
                            $targetTbody.prepend(newRow);
                            var $section = $('#tes-survey-section-' + sId);
                            $section.find('.tes-questions-table-container').slideDown('fast');
                            $section.find('.tes-survey-title').addClass('active');

                            var $cntBadge = $('[data-qcount-badge="' + sId + '"]');
                            var newCnt = $targetTbody.find('tr').length;
                            $cntBadge.removeClass('warn').addClass('count').html('<strong>' + newCnt + '</strong> ' + (newCnt === 1 ? 'question' : 'questions'));

                            // Update top summary counters
                            $('#tes-qb-stat-total').text(parseInt($('#tes-qb-stat-total').text(), 10) + 1);
                            if (isImp) {
                                $('#tes-qb-stat-implicit').text(parseInt($('#tes-qb-stat-implicit').text(), 10) + 1);
                            } else {
                                $('#tes-qb-stat-explicit').text(parseInt($('#tes-qb-stat-explicit').text(), 10) + 1);
                            }
                            showToast('Question added to survey successfully!', 'success');
                        } else {
                            showToast('Question added! Reloading...', 'success');
                            setTimeout(function() { location.reload(); }, 900);
                        }

                        $("#sub_question_title option:selected").remove();
                        $('#sub_question_title').val('');
                    } else {
                        showToast(response.data || 'Could not add question.', 'error');
                    }
                },
                error: function() {
                    $spinner.removeClass('is-active');
                    showToast('Server error while adding question.', 'error');
                }
            });
        });

        // Search Autocomplete
        var searchInput = $('#tes_question_search_input');
        var suggestionsBox = $('#tes_question_search_suggestions');
        var timer;

        searchInput.on('input', function() {
            var term = $(this).val();
            clearTimeout(timer);
            if (term.length < 1) { suggestionsBox.hide().empty(); return; }
            timer = setTimeout(function() {
                $.ajax({
                    url: ajaxurl,
                    data: { action: 'tes_question_search_autocomplete', term: term },
                    success: function(response) {
                        suggestionsBox.empty();
                        if (response.success && response.data.length > 0) {
                            $.each(response.data, function(i, item) {
                                var $itemDiv = $('<div class="tes-suggestion-item"></div>')
                                    .attr('data-value', item.survey_title)
                                    .html('<strong>' + $('<div>').text(item.survey_title).html() + '</strong>');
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

        $(document).on('click', '#tes_question_search_suggestions .tes-suggestion-item', function() {
            searchInput.val($(this).data('value'));
            suggestionsBox.hide();
            searchInput.closest('form').submit();
        });
        $(document).on('click', function(e) {
            if (!$(e.target).closest('#tes_question_search_input, #tes_question_search_suggestions').length) {
                suggestionsBox.hide();
            }
        });

        // Populate Sub Questions
        function populateSubQuestions() {
            var type = $('#question_type').val();
            var $subQ = $('#sub_question_title');
            $subQ.empty().append('<option value="">Select Sub Question</option>');
            var list = (type === 'Explicit Issues') ? explicitQuestions : (type === 'Implicit Issues' ? implicitQuestions : []);
            $.each(list, function(i, value) {
                $subQ.append($('<option></option>').attr('value', value).text(value));
            });
        }

        $('#question_type').on('change', function() {
            var type = $(this).val();
            var $qText = $('#question_text');
            if (type === 'Explicit Issues') {
                $qText.val('How well does the teacher teach the core subject?');
            } else if (type === 'Implicit Issues') {
                $qText.val('How well does the teacher model the core values through how he/she behaves with students and with other staff persons?');
            }
            populateSubQuestions();
        });

        $('#survey_id').on('change', populateSubQuestions);
        $('#question_type').trigger('change');
    });
    </script>
<?php
}
