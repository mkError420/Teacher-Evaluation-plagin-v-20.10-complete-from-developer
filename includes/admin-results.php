<?php
if (!defined('ABSPATH')) exit;

function tes_results_page() {
    global $wpdb;

    $surveys_table     = $wpdb->prefix . 'tes_surveys';
    $questions_table   = $wpdb->prefix . 'tes_questions';
    $submissions_table = $wpdb->prefix . 'tes_submissions';

    $selected_survey = isset($_GET['survey_id']) ? intval($_GET['survey_id']) : 0;
    $search_term     = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
    $filter_batch    = isset($_GET['filter_batch']) ? sanitize_text_field($_GET['filter_batch']) : '';
    $filter_phase    = isset($_GET['filter_phase']) ? sanitize_text_field($_GET['filter_phase']) : '';
    $filter_status   = isset($_GET['filter_status']) ? sanitize_text_field($_GET['filter_status']) : '';
    $standard_phases = function_exists('tes_get_standard_phases') ? tes_get_standard_phases() : ['Phase-I', 'Phase-II', 'Phase-III', 'Phase-IV'];

    // Fetch distinct batches across surveys, teachers, and students for filter dropdown
    $batches_list = $wpdb->get_col("
        SELECT DISTINCT batch_name FROM (
            SELECT batch_name FROM $surveys_table WHERE batch_name IS NOT NULL AND batch_name != ''
            UNION
            SELECT batch_name FROM {$wpdb->prefix}tes_teachers WHERE batch_name IS NOT NULL AND batch_name != ''
            UNION
            SELECT batch_name FROM {$wpdb->prefix}tes_students WHERE batch_name IS NOT NULL AND batch_name != ''
        ) AS combined_batches ORDER BY batch_name ASC
    ");

    $query = "SELECT s.*,
                     s.`group` as survey_group,
                     s.batch_name as survey_batch,
                     t.name as teacher_name,
                     t.department,
                     t.phase,
                     t.class_name,
                     t.`group` as teacher_group,
                     t.batch_name as teacher_batch,
                     COALESCE(NULLIF(TRIM(s.batch_name), ''), NULLIF(TRIM(t.batch_name), ''), '') as resolved_batch,
                     (SELECT COUNT(*) FROM $submissions_table sub WHERE sub.survey_id = s.id) as submission_count
              FROM $surveys_table s
              LEFT JOIN {$wpdb->prefix}tes_teachers t ON s.teacher_id = t.id";

    $where_clauses = [];
    $params = [];

    if (!empty($search_term)) {
        $like = '%' . $wpdb->esc_like($search_term) . '%';
        $where_clauses[] = "(s.title LIKE %s OR t.name LIKE %s OR t.department LIKE %s OR s.batch_name LIKE %s OR t.batch_name LIKE %s)";
        array_push($params, $like, $like, $like, $like, $like);
    }
    if (!empty($filter_batch)) {
        if ($filter_batch === '__unassigned__') {
            $where_clauses[] = "(COALESCE(NULLIF(TRIM(s.batch_name), ''), NULLIF(TRIM(t.batch_name), ''), '') = '')";
        } else {
            $where_clauses[] = "COALESCE(NULLIF(TRIM(s.batch_name), ''), NULLIF(TRIM(t.batch_name), ''), '') = %s";
            $params[] = $filter_batch;
        }
    }
    if (!empty($filter_status)) {
        if ($filter_status === 'paused') {
            $where_clauses[] = "s.status = 'paused'";
        } else {
            $where_clauses[] = "(s.status = 'active' OR s.status IS NULL OR s.status = '')";
        }
    }

    if (!empty($where_clauses)) {
        $query .= " WHERE " . implode(' AND ', $where_clauses);
    }
    $query .= " ORDER BY resolved_batch ASC, s.id DESC";

    $raw_surveys = !empty($params) ? $wpdb->get_results($wpdb->prepare($query, ...$params)) : $wpdb->get_results($query);

    // Apply normalized phase filter and normalize phase labels
    $surveys = [];
    foreach ($raw_surveys as $sv) {
        $norm_phase = function_exists('tes_normalize_student_phase') ? tes_normalize_student_phase($sv->phase) : (trim((string)$sv->phase) ?: 'Unassigned');
        if ($filter_phase !== '' && strcasecmp($norm_phase, $filter_phase) !== 0 && strcasecmp(trim((string)$sv->phase), $filter_phase) !== 0) {
            continue;
        }
        $sv->normalized_phase = $norm_phase;
        $sv->batch_label = trim((string)$sv->resolved_batch) !== '' ? trim((string)$sv->resolved_batch) : 'Unassigned Batch';
        $surveys[] = $sv;
    }

    // All surveys for the top dropdown (unfiltered by phase/batch/status so selection always works)
    $all_surveys_dropdown = $wpdb->get_results("
        SELECT s.id, s.title, s.teacher_id, COALESCE(NULLIF(TRIM(s.batch_name), ''), NULLIF(TRIM(t.batch_name), ''), '') as resolved_batch
        FROM $surveys_table s
        LEFT JOIN {$wpdb->prefix}tes_teachers t ON s.teacher_id = t.id
        ORDER BY s.id DESC
    ");

    $survey_list_per_page = 15;
    $survey_list_total = count($surveys);
    $survey_list_total_pages = max(1, (int) ceil($survey_list_total / $survey_list_per_page));
    $survey_list_page = isset($_GET['survey_page']) ? max(1, absint($_GET['survey_page'])) : 1;
    $survey_list_page = min($survey_list_page, $survey_list_total_pages);
    $survey_list_offset = ($survey_list_page - 1) * $survey_list_per_page;
    $surveys_for_list = array_slice($surveys, $survey_list_offset, $survey_list_per_page);
    $survey_list_first = $survey_list_total > 0 ? $survey_list_offset + 1 : 0;
    $survey_list_last = min($survey_list_offset + $survey_list_per_page, $survey_list_total);

    $has_active_filter = ($search_term !== '' || $filter_batch !== '' || $filter_phase !== '' || $filter_status !== '');

    // Get all teachers for filter
    $teachers = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}tes_teachers WHERE (role != 'advisor' OR role IS NULL) ORDER BY name ASC");
    $selected_teacher = 0;
    if ($selected_survey) {
        $selected_teacher = $wpdb->get_var($wpdb->prepare("SELECT teacher_id FROM $surveys_table WHERE id = %d", $selected_survey));
    }

    // Helper: compute average score for a single survey (used in both Batch view and Table view)
    $compute_survey_stats = function($survey_id) use ($wpdb, $questions_table, $submissions_table) {
        $survey_questions = $wpdb->get_results($wpdb->prepare("SELECT id, options FROM $questions_table WHERE survey_id = %d", $survey_id));
        $survey_submissions = $wpdb->get_results($wpdb->prepare("SELECT answers FROM $submissions_table WHERE survey_id = %d", $survey_id));

        $score_map = [
            'Never'             => 1,
            'Once in a while'   => 2,
            'Sometimes'         => 3,
            'Most of the times' => 4,
            'Almost always'     => 5
        ];

        $total_sum = 0;
        $total_count = 0;

        if ($survey_questions && $survey_submissions) {
            $questions_map = [];
            foreach ($survey_questions as $q) {
                $questions_map[$q->id] = $q;
            }
            foreach ($survey_submissions as $sub) {
                $answers = maybe_unserialize($sub->answers);
                if (!is_array($answers)) continue;
                foreach ($answers as $q_id => $answer) {
                    if (!isset($questions_map[$q_id])) continue;
                    if ((string) $q_id === 'fixed_implicit_role_model') continue;

                    $value = 0;
                    if (isset($score_map[$answer])) {
                        $value = $score_map[$answer];
                    } else {
                        $q_options = array_map('trim', explode(',', $questions_map[$q_id]->options));
                        $num_options = count($q_options);
                        $index = array_search($answer, $q_options);
                        if ($index !== false && $num_options > 0) {
                            $value = (($num_options - $index) / $num_options) * 5;
                        }
                    }

                    if ($value > 0) {
                        $total_sum += $value;
                        $total_count++;
                    }
                }
            }
        }

        return [
            'avg'         => $total_count > 0 ? $total_sum / $total_count : 0,
            'score_count' => $total_count,
            'sub_count'   => $survey_submissions ? count($survey_submissions) : 0,
        ];
    };
    ?>

    <div class="wrap tes-results-dashboard-wrap" style="max-width: 1320px; margin-top: 18px; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">

        <!-- Header Section -->
        <div class="tes-rd-hero tes-no-print">
            <div class="tes-rd-hero-left">
                <div class="tes-rd-hero-icon">
                    <span class="dashicons dashicons-chart-pie"></span>
                </div>
                <div>
                    <div class="tes-rd-hero-kicker">Teacher Evaluation Analytics</div>
                    <h1 class="tes-rd-title">Survey Results Dashboard</h1>
                    <p class="tes-rd-subtitle">
                        Batch-wise evaluation analytics, teacher performance metrics, student reports, and CSV exports.
                    </p>
                </div>
            </div>
            <div class="tes-rd-hero-actions">
                <?php if ($selected_survey): ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=tes-dashboard')); ?>" class="tes-rd-hero-btn">
                        &larr; Back to All Batches
                    </a>
                <?php else: ?>
                    <button type="button" class="tes-rd-hero-btn" id="tes-rd-export-all-csv">
                        <span class="dashicons dashicons-download"></span> Download All CSV
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($search_term) && empty($surveys)): ?>
            <div class="notice notice-warning is-dismissible" style="margin-bottom: 16px;">
                <p>No surveys found matching "<strong><?php echo esc_html($search_term); ?></strong>".</p>
            </div>
        <?php endif; ?>

        <!-- Filter & Search Toolbar (Unified, Modern) -->
        <div class="tes-filter-card">
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="tes-rd-filter-form">
                <input type="hidden" name="page" value="tes-dashboard">

                <!-- Autocomplete Search Input -->
                <div class="tes-rd-search-wrap">
                    <span class="dashicons dashicons-search"></span>
                    <input type="text" name="s" id="tes_survey_search_input" value="<?php echo esc_attr($search_term); ?>" placeholder="Search survey, teacher, dept or batch..." autocomplete="off">
                    <div id="tes_survey_search_suggestions" style="display:none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid #cbd5e1; border-radius: 8px; z-index: 1000; max-height: 280px; overflow-y: auto; box-shadow: 0 8px 20px rgba(15,23,42,0.12);"></div>
                </div>

                <!-- Batch Filter -->
                <select name="filter_batch" class="tes-rd-select">
                    <option value="">All Batches</option>
                    <?php foreach ($batches_list as $b_opt): ?>
                        <option value="<?php echo esc_attr($b_opt); ?>" <?php selected($filter_batch, $b_opt); ?>><?php echo esc_html($b_opt); ?></option>
                    <?php endforeach; ?>
                    <option value="__unassigned__" <?php selected($filter_batch, '__unassigned__'); ?>>Unassigned Batch</option>
                </select>

                <!-- Phase Filter -->
                <select name="filter_phase" class="tes-rd-select">
                    <option value="">All Phases</option>
                    <?php foreach ($standard_phases as $sp): ?>
                        <option value="<?php echo esc_attr($sp); ?>" <?php selected($filter_phase, $sp); ?>><?php echo esc_html($sp); ?></option>
                    <?php endforeach; ?>
                </select>

                <!-- Status Filter -->
                <select name="filter_status" class="tes-rd-select">
                    <option value="">All Status</option>
                    <option value="active" <?php selected($filter_status, 'active'); ?>>Active</option>
                    <option value="paused" <?php selected($filter_status, 'paused'); ?>>Paused</option>
                </select>

                <!-- Teacher Filter -->
                <select id="tes_dashboard_teacher_filter" class="tes-rd-select" style="min-width:170px;">
                    <option value="">All Teachers</option>
                    <?php foreach ($teachers as $t): ?>
                        <option value="<?php echo esc_attr($t->id); ?>" <?php selected($selected_teacher, $t->id); ?>>
                            <?php echo esc_html($t->name . ' (' . $t->department . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <!-- Survey Quick Jump Dropdown -->
                <select name="survey_id" id="tes_dashboard_survey_select" class="tes-rd-select" style="min-width:190px; flex:1;">
                    <option value="">Quick Jump: Select Survey</option>
                    <?php foreach ($all_surveys_dropdown as $s): ?>
                        <option value="<?php echo esc_attr($s->id); ?>" data-teacher-id="<?php echo esc_attr($s->teacher_id); ?>"
                            <?php selected($selected_survey, $s->id); ?>>
                            <?php echo esc_html($s->title . (!empty($s->resolved_batch) ? ' [' . $s->resolved_batch . ']' : '')); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <!-- Action Buttons -->
                <div style="display:flex; gap:6px; align-items:center;">
                    <button type="submit" class="button button-primary tes-rd-primary-btn">
                        Apply / View
                    </button>
                    <?php if ($has_active_filter || !empty($selected_survey)): ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=tes-dashboard')); ?>" class="button tes-rd-reset-btn">
                            Reset
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <?php
        if ($selected_survey):

            // Get survey details including teacher name
            $survey_details = $wpdb->get_row($wpdb->prepare(
                "SELECT s.title, s.`group` as survey_group, t.name, t.class_name, t.phase, t.department, t.`group` as teacher_group 
                 FROM $surveys_table s 
                 LEFT JOIN {$wpdb->prefix}tes_teachers t ON s.teacher_id = t.id 
                 WHERE s.id = %d", 
                $selected_survey
            ));

            // Get questions
            $all_questions = $wpdb->get_results(
                $wpdb->prepare("SELECT * FROM $questions_table WHERE survey_id = %d", $selected_survey)
            );

            // Add fixed question for results display
            $fixed_question = new stdClass();
            $fixed_question->id = 'fixed_implicit_role_model';
            $fixed_question->survey_id = $selected_survey;
            $fixed_question->question_type = 'Implicit Issues';
            $fixed_question->question_text = 'How well does the teacher model the core values through how he/she behaves with students and with other staff persons?';
            $fixed_question->sub_question_title = 'I follow the teacher as my role model ';
            $fixed_question->options = 'Too much extent,All Most,Yes  ';
            if (!$all_questions) {
                $all_questions = [];
            }
            $all_questions[] = $fixed_question;

            // Get submissions
            $submissions = $wpdb->get_results(
                $wpdb->prepare("SELECT s.id, s.student_id, s.student_name, s.answers, s.comment, s.submission_date,
                                       st.roll, st.phase as student_phase, st.class_name as student_class, st.batch_name, st.session, st.department as student_dept, st.`group` as student_group
                                FROM $submissions_table s
                                LEFT JOIN {$wpdb->prefix}tes_students st ON (s.student_id = st.id OR (s.student_id IS NULL AND s.student_name = st.student_name))
                                WHERE s.survey_id = %d
                                ORDER BY s.id DESC", $selected_survey)
            );

            if (!$all_questions || !$submissions): ?>
                <div style="background: #fff; padding: 30px; border-radius: 12px; border: 1px solid #e2e8f0; text-align: center; color: #64748b;">
                    <div style="font-size: 18px; font-weight: 600; color: #1e293b; margin-bottom: 6px;">No Submissions Found</div>
                    <p style="margin: 0 0 16px 0;">No student evaluation submissions have been recorded for this survey yet.</p>
                    <a href="<?php echo admin_url('admin.php?page=tes-dashboard'); ?>" class="button button-secondary">
                        &larr; Back to All Surveys
                    </a>
                </div>
            <?php else:
                // Process Questions & Submissions
                $questions_by_id = [];
                foreach ($all_questions as $q) {
                    $questions_by_id[$q->id] = $q;
                }

                $answer_counts = [];
                $averages = [];
                $student_averages = [];
                $comments = [];
                $total_sum = 0;
                $total_count = 0;

                $score_map = [
                    'Never'             => 1,
                    'Once in a while'   => 2,
                    'Sometimes'         => 3,
                    'Most of the times' => 4,
                    'Almost always'     => 5
                ];

                foreach ($submissions as $sub_idx => $sub) {
                    if (!empty($sub->comment)) {
                        $comments[] = [
                            'student' => $sub->student_name,
                            'text' => $sub->comment
                        ];
                    }
                    $answers = maybe_unserialize($sub->answers);
                    if (!is_array($answers)) continue;

                    $student_sum = 0;
                    $student_count = 0;
                    $student_details_list = [];

                    foreach ($all_questions as $q) {
                        $q_id = $q->id;
                        $q_ans = isset($answers[$q_id]) ? $answers[$q_id] : null;

                        $value = 0;
                        if ($q_ans !== null) {
                            if (!isset($answer_counts[$q_id])) $answer_counts[$q_id] = [];
                            if (!isset($answer_counts[$q_id][$q_ans])) $answer_counts[$q_id][$q_ans] = 0;
                            $answer_counts[$q_id][$q_ans]++;

                            if ((string) $q_id !== 'fixed_implicit_role_model') {
                                if (isset($score_map[$q_ans])) {
                                    $value = $score_map[$q_ans];
                                } else {
                                    $q_options = array_map('trim', explode(',', $q->options));
                                    $num_options = count($q_options);
                                    $index = array_search($q_ans, $q_options);
                                    if ($index !== false && $num_options > 0) {
                                        $value = (($num_options - $index) / $num_options) * 5;
                                    }
                                }
                            }

                            if ($value > 0) {
                                if (!isset($averages[$q_id])) $averages[$q_id] = ['sum' => 0, 'count' => 0];
                                $averages[$q_id]['sum'] += $value;
                                $averages[$q_id]['count']++;
                                $student_sum += $value;
                                $student_count++;
                                $total_sum += $value;
                                $total_count++;
                            }
                        }

                        $student_details_list[] = [
                            'q_id'   => $q_id,
                            'type'   => isset($q->question_type) ? $q->question_type : 'General',
                            'title'  => !empty($q->sub_question_title) ? $q->sub_question_title : $q->question_text,
                            'text'   => $q->question_text,
                            'answer' => $q_ans,
                            'score'  => (string) $q_id !== 'fixed_implicit_role_model' && $value > 0 ? number_format($value, 1) : null
                        ];
                    }

                    if ($student_count > 0 && !empty($sub->student_name)) {
                        $sub_key = !empty($sub->id) ? 'sub_' . $sub->id : 'sub_idx_' . $sub_idx;
                        $student_averages[$sub_key] = [
                            'key'            => $sub_key,
                            'student_name'   => $sub->student_name,
                            'avg'            => $student_sum / $student_count,
                            'date'           => $sub->submission_date,
                            'formatted_date' => date('F j, Y, g:i a', strtotime($sub->submission_date)),
                            'comment'        => !empty($sub->comment) ? $sub->comment : '',
                            'roll'           => !empty($sub->roll) ? $sub->roll : '',
                            'class'          => !empty($sub->student_class) ? $sub->student_class : (!empty($survey_details->class_name) ? $survey_details->class_name : ''),
                            'phase'          => !empty($sub->student_phase) ? $sub->student_phase : (!empty($survey_details->phase) ? $survey_details->phase : ''),
                            'batch'          => !empty($sub->batch_name) ? $sub->batch_name : '',
                            'session'        => !empty($sub->session) ? $sub->session : '',
                            'group'          => !empty($sub->student_group) ? $sub->student_group : '',
                            'details'        => $student_details_list
                        ];
                    }
                }

                $overall_avg = $total_count > 0 ? $total_sum / $total_count : null;

                // Calculate eligible students
                $total_eligible = 0;
                $eff_group = !empty($survey_details->survey_group) ? trim($survey_details->survey_group) : (!empty($survey_details->teacher_group) ? trim($survey_details->teacher_group) : '');
                if ($survey_details && !empty($survey_details->class_name)) {
                    $eligible_query = "SELECT COUNT(*) FROM {$wpdb->prefix}tes_students WHERE class_name = %s";
                    $e_params = [$survey_details->class_name];
                    if (!empty($survey_details->phase)) {
                        $eligible_query .= " AND phase = %s";
                        $e_params[] = $survey_details->phase;
                    }
                    if (!empty($eff_group) && strcasecmp($eff_group, 'all') !== 0) {
                        $eligible_query .= " AND `group` = %s";
                        $e_params[] = $eff_group;
                    }
                    $total_eligible = $wpdb->get_var($wpdb->prepare($eligible_query, ...$e_params));
                }
                $submission_count = count($submissions);
                $palette_colors = ['#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#64748b', '#6366f1'];
            ?>

            <!-- Results View Actions Bar -->
            <div class="tes-no-print" style="margin-bottom: 18px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                <a href="<?php echo esc_url(admin_url('admin.php?page=tes-dashboard')); ?>" class="button" style="text-decoration: none; background: #fff; color: #334155; padding: 7px 15px; border-radius: 7px; border: 1px solid #cbd5e1; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; height: auto;">
                    &larr; Back to All Batches
                </a>
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <button type="button" id="tes-rd-export-detail-summary-csv" class="tes-rd-csv-btn">
                        <span class="dashicons dashicons-media-spreadsheet"></span> Download Summary CSV
                    </button>
                    <button type="button" id="tes-rd-export-detail-students-csv" class="tes-rd-csv-btn secondary">
                        <span class="dashicons dashicons-download"></span> Download Student Responses CSV
                    </button>
                    <button type="button" id="tes-admin-download-pdf" class="tes-rd-print-btn" style="background: #dc2626; border-color: #b91c1c;">
                        <span class="dashicons dashicons-pdf"></span> Download PDF (2 Pages)
                    </button>
                    <button type="button" onclick="window.print();" class="tes-rd-print-btn">
                        <span class="dashicons dashicons-printer"></span> Print / Save Report
                    </button>
                </div>
            </div>

            <!-- Print Area Container -->
            <div id="tes-admin-print-area">
            <div id="tes-admin-pdf-content">
                
                <!-- Executive Summary / KPI Cards -->
                <div class="tes-tp-summary-card">
                    
                    <!-- College Branding Header -->
                    <div class="tes-tp-brand-header">
                        <div class="tes-tp-brand-pill">
                            Rangpur Community Medical College Hospital (RCMCH)
                        </div>
                        <div class="tes-tp-brand-sub">
                            Category of The Medical College: Non govt.
                        </div>
                        <h2 class="tes-tp-report-title">
                            <?php echo esc_html($survey_details->title); ?> &mdash; Evaluation Report
                        </h2>
                        <div class="tes-tp-report-date">
                            <strong>Report Date:</strong> <?php echo date('F j, Y'); ?>
                        </div>
                    </div>

                    <!-- 3 KPI Scorecard Grid -->
                    <div class="tes-tp-kpi-grid">
                        
                        <!-- KPI 1: Overall Average Rating -->
                        <div class="tes-tp-kpi-box tes-tp-kpi-score">
                            <div class="tes-tp-kpi-label">Overall Average Rating</div>
                            <div class="tes-tp-kpi-big">
                                <?php echo number_format($overall_avg, 2); ?> <span>/ 5.0</span>
                            </div>
                            <?php
                            $rating_label = $overall_avg >= 4.5 ? 'Excellent' : ($overall_avg >= 3.5 ? 'Good' : ($overall_avg >= 2.5 ? 'Average' : 'Needs Improvement'));
                            $badge_bg = $overall_avg >= 3.5 ? '#ecfdf5' : ($overall_avg >= 2.5 ? '#fef3c7' : '#fee2e2');
                            $badge_color = $overall_avg >= 3.5 ? '#047857' : ($overall_avg >= 2.5 ? '#b45309' : '#dc2626');
                            ?>
                            <span class="tes-tp-rating-pill" style="background: <?php echo $badge_bg; ?>; color: <?php echo $badge_color; ?>;">
                                ★ <?php echo $rating_label; ?>
                            </span>
                        </div>

                        <!-- KPI 2: Teacher & Academic Information -->
                        <div class="tes-tp-kpi-box tes-tp-kpi-teacher">
                            <div class="tes-tp-kpi-label">Teacher Details</div>
                            <div class="tes-tp-teacher-name">
                                <?php echo esc_html($survey_details->name); ?>
                            </div>
                            <div class="tes-tp-teacher-meta">
                                <div><strong>Dept:</strong> <?php echo esc_html($survey_details->department); ?></div>
                                <div>
                                    <strong>Class:</strong> <?php echo esc_html($survey_details->class_name); ?>
                                    &nbsp;|&nbsp; <strong>Phase:</strong> <?php echo esc_html($survey_details->phase); ?>
                                    <?php if (!empty($eff_group) && strcasecmp($eff_group, 'all') !== 0): ?>
                                        &nbsp;|&nbsp; <strong>Group:</strong> <?php echo esc_html($eff_group); ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- KPI 3: Participation & Submissions -->
                        <div class="tes-tp-kpi-box tes-tp-kpi-resp">
                            <div class="tes-tp-kpi-label">Student Responses</div>
                            <div class="tes-tp-resp-num">
                                <?php echo intval($submission_count); ?>
                                <?php if ($total_eligible > 0): ?>
                                    <span>/ <?php echo intval($total_eligible); ?> Students</span>
                                <?php else: ?>
                                    <span>Submissions</span>
                                <?php endif; ?>
                            </div>
                            <?php if ($total_eligible > 0):
                                $resp_rate = round(($submission_count / $total_eligible) * 100, 1);
                            ?>
                                <div class="tes-tp-progress-wrap">
                                    <div class="tes-tp-progress-meta">
                                        <span>Response Rate</span>
                                        <strong><?php echo $resp_rate; ?>%</strong>
                                    </div>
                                    <div class="tes-tp-progress-track">
                                        <div class="tes-tp-progress-fill" style="width: <?php echo min(100, $resp_rate); ?>%;"></div>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="tes-tp-resp-sub">Total eligible students not configured</div>
                            <?php endif; ?>
                        </div>

                    </div>
                </div>

                <!-- Group Questions by Type -->
                <?php
                $grouped_questions = [];
                foreach ($all_questions as $q) {
                    $type = isset($q->question_type) ? $q->question_type : 'General';
                    if (!isset($grouped_questions[$type])) {
                        $grouped_questions[$type] = [];
                    }
                    $grouped_questions[$type][] = $q;
                }

                $type_order = ['Explicit Issues', 'Implicit Issues'];
                foreach (array_keys($grouped_questions) as $type) {
                    if (!in_array($type, $type_order)) {
                        $type_order[] = $type;
                    }
                }

                $global_q_idx = 0;
                foreach ($type_order as $type):
                    if (empty($grouped_questions[$type])) continue;
                    $is_implicit_sec = stripos($type, 'implicit') !== false;
                    ?>
                    
                    <!-- Section Header -->
                    <div class="tes-teacher-pdf-section-header <?php echo $is_implicit_sec ? 'is-implicit' : 'is-explicit'; ?>">
                        <h2><?php echo esc_html($type); ?></h2>
                        <span class="tes-tp-sec-badge"><?php echo count($grouped_questions[$type]); ?> Questions</span>
                    </div>

                    <div class="tes-tp-questions-grid">
                    <?php
                    foreach ($grouped_questions[$type] as $q):
                        $global_q_idx++;
                        $options = array_map('trim', explode(',', $q->options));
                        $avg = isset($averages[$q->id]) && $averages[$q->id]['count'] > 0 ? $averages[$q->id]['sum'] / $averages[$q->id]['count'] : null;
                        $chart_data = [];
                        foreach ($options as $opt) {
                            $chart_data[] = isset($answer_counts[$q->id][$opt]) ? intval($answer_counts[$q->id][$opt]) : 0;
                        }
                        $q_total_resp = array_sum($chart_data);
                        $safe_cid = preg_replace('/[^a-zA-Z0-9_]/', '_', $q->id);
                    ?>
                        <div class="tes-teacher-question-container">
                            
                            <!-- Question Title & Rating Header -->
                            <div class="tes-tp-q-header">
                                <div class="tes-tp-q-title-wrap">
                                    <span class="tes-tp-q-num"><?php echo intval($global_q_idx); ?></span>
                                    <div>
                                        <div class="tes-tp-q-title">
                                            <?php echo esc_html($q->sub_question_title ? $q->sub_question_title : $q->question_text); ?>
                                        </div>
                                        <?php if ($q->sub_question_title && $q->question_text && $q->sub_question_title !== $q->question_text): ?>
                                            <div class="tes-tp-q-sub">
                                                <?php echo esc_html($q->question_text); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php if ($avg !== null):
                                    $q_badge_bg = $avg >= 3.5 ? '#ecfdf5' : ($avg >= 2.5 ? '#fef3c7' : '#fee2e2');
                                    $q_badge_color = $avg >= 3.5 ? '#047857' : ($avg >= 2.5 ? '#b45309' : '#dc2626');
                                ?>
                                    <span class="tes-tp-q-badge" style="background: <?php echo $q_badge_bg; ?>; color: <?php echo $q_badge_color; ?>;">
                                        <?php echo number_format($avg, 2); ?> / 5
                                    </span>
                                <?php endif; ?>
                            </div>

                            <!-- Body: Table + Doughnut Chart -->
                            <div class="tes-tp-q-body">
                                <div class="tes-teacher-table-wrapper">
                                    <table class="tes-tp-opt-table">
                                        <thead>
                                            <tr>
                                                <th>Option</th>
                                                <th style="text-align:center; width:42px;">Qty</th>
                                                <th style="width:92px;">Dist.</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($options as $opt_idx => $opt):
                                                $opt_count = isset($answer_counts[$q->id][$opt]) ? intval($answer_counts[$q->id][$opt]) : 0;
                                                $opt_pct = $q_total_resp > 0 ? round(($opt_count / $q_total_resp) * 100, 1) : 0;
                                                $color = $palette_colors[$opt_idx % count($palette_colors)];
                                            ?>
                                                <tr>
                                                    <td class="tes-tp-opt-name">
                                                        <span class="tes-tp-opt-dot" style="background-color: <?php echo esc_attr($color); ?>;"></span>
                                                        <?php echo esc_html($opt); ?>
                                                    </td>
                                                    <td class="tes-tp-opt-count"><?php echo $opt_count; ?></td>
                                                    <td>
                                                        <div class="tes-tp-bar-row">
                                                            <div class="tes-tp-bar-track">
                                                                <div class="tes-tp-bar-fill" style="width: <?php echo $opt_pct; ?>%; background: <?php echo esc_attr($color); ?>;"></div>
                                                            </div>
                                                            <span class="tes-tp-bar-pct"><?php echo $opt_pct; ?>%</span>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>

                                <div class="tes-teacher-chart-wrapper">
                                    <canvas id="chart-<?php echo esc_attr($q->id); ?>" width="120" height="120"></canvas>
                                </div>
                            </div>

                            <script>
                            (function() {
                                function renderAdminChart_<?php echo esc_js($safe_cid); ?>() {
                                    if (typeof Chart === 'undefined') return;
                                    var canvasEl = document.getElementById('chart-<?php echo esc_js($q->id); ?>');
                                    if (!canvasEl || canvasEl.dataset.rendered) return;
                                    canvasEl.dataset.rendered = '1';
                                    var ctx = canvasEl.getContext('2d');
                                    var colors = <?php echo wp_json_encode($palette_colors); ?>;
                                    new Chart(ctx, {
                                        type: 'doughnut',
                                        data: {
                                            labels: <?php echo wp_json_encode($options); ?>,
                                            datasets: [{
                                                data: <?php echo wp_json_encode($chart_data); ?>,
                                                backgroundColor: colors.slice(0, <?php echo count($options); ?>),
                                                borderColor: '#ffffff',
                                                borderWidth: 1.5
                                            }]
                                        },
                                        options: {
                                            responsive: true,
                                            maintainAspectRatio: false,
                                            animation: false,
                                            cutout: '52%',
                                            plugins: {
                                                legend: { display: false },
                                                tooltip: { enabled: true }
                                            }
                                        }
                                    });
                                }
                                if (document.readyState === 'loading') {
                                    document.addEventListener('DOMContentLoaded', renderAdminChart_<?php echo esc_js($safe_cid); ?>);
                                } else {
                                    renderAdminChart_<?php echo esc_js($safe_cid); ?>();
                                }
                                window.addEventListener('load', renderAdminChart_<?php echo esc_js($safe_cid); ?>);
                            })();
                            </script>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div><!-- End #tes-admin-pdf-content -->

            <!-- 2-Page Crisp PDF Download Script -->
            <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
            <script>
            (function() {
                var btn = document.getElementById('tes-admin-download-pdf');
                if (!btn) return;
                btn.addEventListener('click', function() {
                    var source = document.getElementById('tes-admin-pdf-content');
                    if (!source) return;

                    var originalBtnText = btn.innerHTML;
                    btn.innerHTML = 'Preparing 2-Page PDF...';
                    btn.disabled = true;

                    var origScrollX = window.scrollX || window.pageXOffset || 0;
                    var origScrollY = window.scrollY || window.pageYOffset || 0;
                    window.scrollTo(0, 0);

                    var clone = source.cloneNode(true);
                    clone.id = 'tes-admin-pdf-clone';
                    clone.classList.add('tes-pdf-2page-mode');
                    clone.style.position = 'static';
                    clone.style.width = '780px';
                    clone.style.maxWidth = '780px';
                    clone.style.margin = '0';
                    clone.style.padding = '12px 14px';
                    clone.style.background = '#ffffff';
                    clone.style.boxSizing = 'border-box';
                    clone.style.display = 'block';

                    var origCanvases = source.querySelectorAll('canvas');
                    var cloneCanvases = clone.querySelectorAll('canvas');
                    var imgPromises = [];

                    cloneCanvases.forEach(function(cCanvas, idx) {
                        var oCanvas = origCanvases[idx];
                        if (!oCanvas || oCanvas.width === 0 || oCanvas.height === 0 || oCanvas.dataset.rendered !== '1') {
                            if (cCanvas.parentNode) cCanvas.parentNode.style.display = 'none';
                            return;
                        }
                        var p = new Promise(function(resolve) {
                            var img = new Image();
                            img.onload = resolve;
                            img.onerror = resolve;
                            img.src = oCanvas.toDataURL('image/png');
                            img.style.width = '84px';
                            img.style.height = '84px';
                            img.style.display = 'block';
                            img.style.margin = '0 auto';
                            cCanvas.parentNode.replaceChild(img, cCanvas);
                        });
                        imgPromises.push(p);
                    });

                    clone.querySelectorAll('script').forEach(function(s) { s.remove(); });

                    function cleanup() {
                        window.scrollTo(origScrollX, origScrollY);
                        btn.innerHTML = originalBtnText;
                        btn.disabled = false;
                    }

                    Promise.all(imgPromises).then(function() {
                        setTimeout(function() {
                            var worker = html2pdf().set({
                                margin: [0, 0, 0, 0],
                                html2canvas: {
                                    scale: 2,
                                    useCORS: true,
                                    logging: false,
                                    backgroundColor: '#ffffff',
                                    scrollX: 0,
                                    scrollY: 0
                                },
                                jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
                            }).from(clone);

                            worker.toCanvas().get('canvas').then(function(fullCanvas) {
                                var pdf = null;
                                if (window.jspdf && window.jspdf.jsPDF) {
                                    pdf = new window.jspdf.jsPDF('p', 'mm', 'a4');
                                } else if (typeof window.jsPDF === 'function') {
                                    pdf = new window.jsPDF('p', 'mm', 'a4');
                                }

                                if (!pdf) {
                                    worker.save('<?php echo esc_js(sanitize_file_name($survey_details->title)); ?>_evaluation_2pages.pdf').then(cleanup).catch(cleanup);
                                    return;
                                }

                                var pageW = pdf.internal.pageSize.getWidth();
                                var pageH = pdf.internal.pageSize.getHeight();
                                var marginX = 6;
                                var marginY = 6;
                                var usableW = pageW - marginX * 2;
                                var usableH = pageH - marginY * 2;

                                var totalPxH = fullCanvas.height;
                                var totalPxW = fullCanvas.width;
                                var splitY = Math.floor(totalPxH / 2);

                                var fullCtx = fullCanvas.getContext('2d');
                                if (fullCtx && totalPxH > 400) {
                                    var searchRange = Math.min(260, Math.floor(totalPxH * 0.14));
                                    var minY = Math.max(100, splitY - searchRange);
                                    var maxY = Math.min(totalPxH - 100, splitY + searchRange);
                                    var sampleStep = Math.max(4, Math.floor(totalPxW / 120));
                                    var bestY = splitY;
                                    var bestWhite = -1;

                                    for (var y = minY; y <= maxY; y += 2) {
                                        var rowData = fullCtx.getImageData(0, y, totalPxW, 1).data;
                                        var whiteCount = 0;
                                        for (var x = 0; x < totalPxW; x += sampleStep) {
                                            var i = x * 4;
                                            if (rowData[i] > 248 && rowData[i + 1] > 248 && rowData[i + 2] > 248) {
                                                whiteCount++;
                                            }
                                        }
                                        if (whiteCount > bestWhite) {
                                            bestWhite = whiteCount;
                                            bestY = y;
                                        }
                                    }
                                    splitY = bestY;
                                }

                                var sliceCanvas = document.createElement('canvas');
                                var sCtx = sliceCanvas.getContext('2d');

                                function drawSlice(startY, sliceH, addNewPage) {
                                    sliceCanvas.width = totalPxW;
                                    sliceCanvas.height = sliceH;
                                    sCtx.fillStyle = '#ffffff';
                                    sCtx.fillRect(0, 0, totalPxW, sliceH);
                                    sCtx.drawImage(fullCanvas, 0, startY, totalPxW, sliceH, 0, 0, totalPxW, sliceH);

                                    var imgData = sliceCanvas.toDataURL('image/jpeg', 0.96);
                                    var renderW = usableW;
                                    var renderH = (sliceH * renderW) / totalPxW;

                                    if (renderH > usableH) {
                                        var ratio = usableH / renderH;
                                        renderH = usableH;
                                        renderW = renderW * ratio;
                                    }
                                    var offsetX = marginX + (usableW - renderW) / 2;

                                    if (addNewPage) pdf.addPage();
                                    pdf.addImage(imgData, 'JPEG', offsetX, marginY, renderW, renderH);
                                }

                                if (totalPxH <= (totalPxW * (usableH / usableW))) {
                                    drawSlice(0, totalPxH, false);
                                } else {
                                    drawSlice(0, splitY, false);
                                    drawSlice(splitY, totalPxH - splitY, true);
                                }

                                pdf.save('<?php echo esc_js(sanitize_file_name($survey_details->title)); ?>_evaluation_2pages.pdf');
                                cleanup();
                            }).catch(function(err) {
                                console.error('PDF generation error:', err);
                                alert('Could not generate PDF. Please try again.');
                                cleanup();
                            });
                        }, 150);
                    });
                });
            })();
            </script>

                <!-- Student-wise Average Ratings -->
                <?php if (!empty($student_averages)): ?>
                    <div style="background: #ffffff; padding: 22px; margin-top: 25px; border: 1px solid #e2e8f0; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.03); page-break-inside: avoid;">
                        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px;">
                            <div>
                                <h3 style="margin: 0; font-size: 17px; font-weight: 700; color: #0f172a;">Student-wise Average Ratings</h3>
                                <p style="margin: 3px 0 0; font-size: 12.5px; color: #64748b;">Click on any student name to view that student's complete detailed survey responses</p>
                            </div>
                            <span style="background: #e2e8f0; color: #334155; font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 999px;">
                                <?php echo count($student_averages); ?> Students
                            </span>
                        </div>
                        <div style="overflow-x: auto;">
                            <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
                                <thead>
                                    <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                                        <th style="padding: 10px 14px; text-align: left; color: #475569; font-weight: 600;">Student Name</th>
                                        <th style="padding: 10px 14px; text-align: left; color: #475569; font-weight: 600;">Submission Date</th>
                                        <th style="padding: 10px 14px; text-align: right; color: #475569; font-weight: 600;">Average Rating</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($student_averages as $key => $data): 
                                        $s_avg = $data['avg'];
                                        $s_badge_bg = $s_avg >= 3.5 ? '#ecfdf5' : ($s_avg >= 2.5 ? '#fef3c7' : '#fee2e2');
                                        $s_badge_color = $s_avg >= 3.5 ? '#047857' : ($s_avg >= 2.5 ? '#b45309' : '#dc2626');
                                    ?>
                                        <tr style="border-bottom: 1px solid #f1f5f9; transition: background 0.15s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                            <td style="padding: 10px 14px;">
                                                <button type="button" class="tes-student-click-name" data-target="<?php echo esc_attr($key); ?>" style="background: none; border: none; padding: 0; margin: 0; font-family: inherit; font-size: 13.5px; font-weight: 600; color: #0284c7; cursor: pointer; text-align: left; display: inline-flex; align-items: center; gap: 8px;" title="Click to view detailed survey">
                                                    <span style="text-decoration: underline;"><?php echo esc_html($data['student_name']); ?></span>
                                                    <span style="font-size: 11px; font-weight: 600; background: #e0f2fe; color: #0284c7; padding: 2px 7px; border-radius: 4px; border: 1px solid #bae6fd;">
                                                        View Survey &#128065;
                                                    </span>
                                                </button>
                                            </td>
                                            <td style="padding: 10px 14px; color: #64748b;">
                                                <?php echo esc_html(date('F j, Y', strtotime($data['date']))); ?>
                                            </td>
                                            <td style="padding: 10px 14px; text-align: right;">
                                                <span style="background: <?php echo $s_badge_bg; ?>; color: <?php echo $s_badge_color; ?>; font-weight: 700; padding: 3px 10px; border-radius: 999px; display: inline-block;">
                                                    ★ <?php echo number_format($s_avg, 2); ?> / 5
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Student Comments Section -->
                <?php if (!empty($comments)): ?>
                    <div style="background: #ffffff; padding: 22px; margin-top: 25px; border: 1px solid #e2e8f0; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.03); page-break-inside: avoid;">
                        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 16px; border-bottom: 1px solid #f1f5f9; padding-bottom: 12px;">
                            <div>
                                <h3 style="margin: 0; font-size: 17px; font-weight: 700; color: #0f172a;">Student Feedback & Comments</h3>
                                <span style="font-size: 13px; color: #64748b;"><?php echo count($comments); ?> remarks submitted</span>
                            </div>
                            <input type="text" id="tes-comment-search" placeholder="Search comments by student..." style="width: 100%; max-width: 280px; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px;">
                        </div>

                        <div id="tes-comments-list" style="display: flex; flex-direction: column; gap: 12px;">
                            <?php foreach ($comments as $c): ?>
                                <div class="tes-comment-item" style="padding: 14px 18px; border: 1px solid #f1f5f9; background: #f8fafc; border-radius: 8px; border-left: 4px solid #0284c7;">
                                    <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px;">
                                        <span style="background: #e2e8f0; color: #334155; font-size: 12px; font-weight: 700; padding: 2px 8px; border-radius: 4px;">
                                            <?php echo esc_html($c['student']); ?>
                                        </span>
                                    </div>
                                    <div class="tes-comment-body" style="font-size: 13.5px; color: #334155; line-height: 1.5;">
                                        <?php echo nl2br(esc_html($c['text'])); ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <script>
                    jQuery(document).ready(function($) {
                        $('#tes-comment-search').on('keyup', function() {
                            var value = $(this).val().toLowerCase();
                            $('#tes-comments-list .tes-comment-item').filter(function() {
                                var text = $(this).text().toLowerCase();
                                $(this).toggle(text.indexOf(value) > -1);
                            });
                        });
                    });
                    </script>
                <?php endif; ?>

            </div><!-- End Print Area -->

            <!-- Student Detailed Survey Modal Section -->
            <div id="tes-student-survey-modal" style="display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(15, 23, 42, 0.65); z-index: 999999; align-items: center; justify-content: center; backdrop-filter: blur(3px); padding: 20px; box-sizing: border-box;">
                <div class="tes-student-modal-dialog" style="background: #ffffff; width: 100%; max-width: 820px; max-height: 88vh; border-radius: 14px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.25), 0 8px 10px -6px rgba(0, 0, 0, 0.25); display: flex; flex-direction: column; overflow: hidden; animation: tesModalFadeIn 0.2s ease-out;">
                    
                    <!-- Modal Header -->
                    <div style="display: flex; justify-content: space-between; align-items: center; padding: 18px 24px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <span style="font-size: 24px; color: #0284c7;">&#128221;</span>
                            <div>
                                <h3 id="tes-modal-student-name" style="margin: 0; font-size: 18px; font-weight: 700; color: #0f172a;">Student Survey Details</h3>
                                <div style="font-size: 12.5px; color: #64748b; margin-top: 2px;">
                                    Evaluation survey response for <strong id="tes-modal-survey-title"><?php echo esc_html($survey_details->title); ?></strong>
                                </div>
                            </div>
                        </div>
                        <button type="button" class="tes-close-modal-btn" style="background: none; border: none; font-size: 26px; line-height: 1; color: #64748b; cursor: pointer; padding: 4px 8px; border-radius: 6px; transition: color 0.15s;" title="Close (Esc)">
                            &times;
                        </button>
                    </div>

                    <!-- Modal Body (Scrollable) -->
                    <div id="tes-modal-body" style="padding: 22px 24px; overflow-y: auto; flex: 1;">
                        <!-- Content dynamically loaded from JSON -->
                    </div>

                    <!-- Modal Footer -->
                    <div style="display: flex; justify-content: space-between; align-items: center; padding: 14px 24px; border-top: 1px solid #e2e8f0; background: #f8fafc;">
                        <button type="button" id="tes-print-student-modal" class="button" style="background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; padding: 8px 16px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                            <span class="dashicons dashicons-printer" style="font-size: 16px; width: 16px; height: 16px; line-height: 1;"></span> Print Student Survey
                        </button>
                        <button type="button" class="tes-close-modal-btn button button-primary" style="background: #0284c7; color: #fff; border: none; padding: 8px 20px; border-radius: 6px; font-size: 13.5px; font-weight: 600; cursor: pointer;">
                            Close
                        </button>
                    </div>
                </div>
            </div>

            <!-- Pre-rendered JSON for Instant Modal Display -->
            <script type="application/json" id="tes-student-submissions-data">
            <?php echo json_encode($student_averages, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>
            </script>

            <!-- Pre-rendered JSON for Individual Survey CSV Exports -->
            <?php
            $detail_export_questions = [];
            foreach ($all_questions as $eq) {
                $eq_opts = array_map('trim', explode(',', $eq->options));
                $eq_counts = [];
                $eq_total = 0;
                foreach ($eq_opts as $eo) {
                    $c = isset($answer_counts[$eq->id][$eo]) ? intval($answer_counts[$eq->id][$eo]) : 0;
                    $eq_counts[$eo] = $c;
                    $eq_total += $c;
                }
                $eq_avg = (isset($averages[$eq->id]) && $averages[$eq->id]['count'] > 0)
                    ? round($averages[$eq->id]['sum'] / $averages[$eq->id]['count'], 2)
                    : '';
                $detail_export_questions[] = [
                    'type'    => $eq->question_type,
                    'title'   => $eq->sub_question_title ? $eq->sub_question_title : $eq->question_text,
                    'text'    => $eq->question_text,
                    'avg'     => $eq_avg,
                    'total'   => $eq_total,
                    'options' => $eq_counts,
                ];
            }
            $detail_export_payload = [
                'survey_title' => $survey_details ? $survey_details->title : ('Survey #' . $selected_survey),
                'teacher'      => $survey_details ? $survey_details->name : '',
                'department'   => $survey_details ? $survey_details->department : '',
                'class_name'   => $survey_details ? $survey_details->class_name : '',
                'phase'        => $survey_details ? $survey_details->phase : '',
                'group'        => isset($eff_group) ? $eff_group : '',
                'overall_avg'  => round($overall_avg, 2),
                'submissions'  => intval($submission_count),
                'eligible'     => intval($total_eligible),
                'questions'    => $detail_export_questions,
            ];
            ?>
            <script type="application/json" id="tes-detail-export-data">
            <?php echo wp_json_encode($detail_export_payload); ?>
            </script>

        <?php endif; ?>

        <?php else:
            // Precompute stats per survey & organize hierarchically: Batch -> 4 Phases
            $batches_data = [];
            $total_surveys_all = count($surveys);
            $total_submissions_all = 0;
            $active_surveys_all = 0;
            $paused_surveys_all = 0;
            $overall_score_sum = 0;
            $overall_score_cnt = 0;

            foreach ($surveys as $sv) {
                $st = $compute_survey_stats($sv->id);
                $sv->_avg = $st['avg'];
                $sv->_score_count = $st['score_count'];
                $sv->_sub_count = $st['sub_count'];

                $total_submissions_all += $sv->_sub_count;
                if (!empty($sv->status) && $sv->status === 'paused') {
                    $paused_surveys_all++;
                } else {
                    $active_surveys_all++;
                }
                if ($sv->_score_count > 0) {
                    $overall_score_sum += $sv->_avg;
                    $overall_score_cnt++;
                }

                $bl = $sv->batch_label;
                if (!isset($batches_data[$bl])) {
                    $batches_data[$bl] = [
                        'name'        => $bl,
                        'total'       => 0,
                        'submissions' => 0,
                        'score_sum'   => 0,
                        'score_cnt'   => 0,
                        'phases'      => [],
                        'extra_tabs'  => [],
                    ];
                    foreach ($standard_phases as $sp) {
                        $batches_data[$bl]['phases'][$sp] = [];
                    }
                }

                $pl = $sv->normalized_phase;
                if (!isset($batches_data[$bl]['phases'][$pl])) {
                    $batches_data[$bl]['phases'][$pl] = [];
                    $batches_data[$bl]['extra_tabs'][] = $pl;
                }

                $batches_data[$bl]['phases'][$pl][] = $sv;
                $batches_data[$bl]['total']++;
                $batches_data[$bl]['submissions'] += $sv->_sub_count;
                if ($sv->_score_count > 0) {
                    $batches_data[$bl]['score_sum'] += $sv->_avg;
                    $batches_data[$bl]['score_cnt']++;
                }
            }

            uksort($batches_data, function($a, $b) {
                if ($a === 'Unassigned Batch') return 1;
                if ($b === 'Unassigned Batch') return -1;
                return strnatcasecmp($a, $b);
            });

            $overall_avg = $overall_score_cnt > 0 ? $overall_score_sum / $overall_score_cnt : 0;
            $total_batches_count = count($batches_data);

            // Partition batches into Active vs Archived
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
            $archive_nonce = wp_create_nonce('tes_batch_archive_nonce');
        ?>

            <!-- Summary Statistics Cards -->
            <div class="tes-rd-stats-grid">
                <div class="tes-rd-stat-card accent-blue">
                    <div class="tes-rd-stat-label">Total Surveys</div>
                    <div class="tes-rd-stat-value"><?php echo intval($total_surveys_all); ?></div>
                    <div class="tes-rd-stat-sub"><?php echo intval(count($active_batches)); ?> Active &middot; <?php echo intval(count($archived_batches)); ?> Archived</div>
                </div>
                <div class="tes-rd-stat-card accent-indigo">
                    <div class="tes-rd-stat-label">Total Submissions</div>
                    <div class="tes-rd-stat-value"><?php echo intval($total_submissions_all); ?></div>
                    <div class="tes-rd-stat-sub">Student Responses</div>
                </div>
                <div class="tes-rd-stat-card accent-green">
                    <div class="tes-rd-stat-label"><span class="tes-rd-dot green"></span>Active Surveys</div>
                    <div class="tes-rd-stat-value"><?php echo intval($active_surveys_all); ?></div>
                    <div class="tes-rd-stat-sub">Currently Open</div>
                </div>
                <div class="tes-rd-stat-card accent-amber">
                    <div class="tes-rd-stat-label"><span class="tes-rd-dot amber"></span>Paused Surveys</div>
                    <div class="tes-rd-stat-value"><?php echo intval($paused_surveys_all); ?></div>
                    <div class="tes-rd-stat-sub">Temporarily Closed</div>
                </div>
                <div class="tes-rd-stat-card accent-teal">
                    <div class="tes-rd-stat-label">Overall Average</div>
                    <div class="tes-rd-stat-value">
                        <?php echo $overall_score_cnt > 0 ? number_format($overall_avg, 2) : '—'; ?>
                        <?php if ($overall_score_cnt > 0): ?><span style="font-size:14px; font-weight:500; color:#94a3b8;">/ 5</span><?php endif; ?>
                    </div>
                    <div class="tes-rd-stat-sub"><?php echo intval($overall_score_cnt); ?> Rated Surveys</div>
                </div>
            </div>

            <!-- View Switcher Bar -->
            <div class="tes-rd-viewbar">
                <div class="tes-rd-seg">
                    <button type="button" class="tes-rd-seg-btn active" data-view="batch">
                        <span class="dashicons dashicons-networking"></span> Batch Wise View (<span id="tes-rd-active-count"><?php echo intval(count($active_batches)); ?></span>)
                    </button>
                    <button type="button" class="tes-rd-seg-btn" data-view="table">
                        <span class="dashicons dashicons-list-view"></span> All Surveys Table
                    </button>
                    <button type="button" class="tes-rd-seg-btn" data-view="archive">
                        <span class="dashicons dashicons-archive"></span> Archive (<span id="tes-rd-archive-count"><?php echo intval(count($archived_batches)); ?></span>)
                    </button>
                </div>
                <div class="tes-rd-global-btns" id="tes-rd-batch-controls">
                    <button type="button" class="tes-rd-csv-btn small" id="tes-rd-export-visible-csv">
                        <span class="dashicons dashicons-download"></span> Export CSV
                    </button>
                    <button type="button" class="button button-small" id="tes-rd-expand-all">Expand All</button>
                    <button type="button" class="button button-small" id="tes-rd-collapse-all">Collapse All</button>
                </div>
            </div>

            <?php if (!empty($surveys)): ?>

                <!-- BATCH WISE & 4-PHASE ACCORDION VIEW (ACTIVE + ARCHIVE) -->
                <?php
                $render_batch_card = function($batch_label, $batch, $is_open, $is_archived_card) use ($standard_phases) {
                    $all_tabs = array_merge($standard_phases, $batch['extra_tabs']);
                    $default_phase = $standard_phases[0];
                    foreach ($all_tabs as $tp) {
                        if (!empty($batch['phases'][$tp])) {
                            $default_phase = $tp;
                            break;
                        }
                    }
                    $batch_avg = $batch['score_cnt'] > 0 ? $batch['score_sum'] / $batch['score_cnt'] : 0;
                    $has_phase_4 = !empty($batch['phases']['Phase-IV']);
                    $archived_date = (!empty($batch['archive_meta']['archived_at']))
                        ? date('M j, Y', strtotime($batch['archive_meta']['archived_at']))
                        : '';
                ?>
                    <div class="tes-rd-batch-card <?php echo $is_open ? 'is-open' : ''; ?> <?php echo $is_archived_card ? 'is-archived' : ''; ?>"
                         data-batch-name="<?php echo esc_attr($batch_label); ?>">
                        <div class="tes-rd-batch-header" role="button" tabindex="0" aria-expanded="<?php echo $is_open ? 'true' : 'false'; ?>">
                            <div class="tes-rd-batch-title">
                                <span class="tes-rd-batch-icon <?php echo $is_archived_card ? 'is-archived' : ''; ?>">
                                    <span class="dashicons <?php echo $is_archived_card ? 'dashicons-archive' : 'dashicons-portfolio'; ?>"></span>
                                </span>
                                <div>
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                        <h3><?php echo esc_html($batch_label); ?></h3>
                                        <?php if ($is_archived_card): ?>
                                            <span class="tes-rd-arch-badge">Archived<?php echo $archived_date ? ' &middot; ' . esc_html($archived_date) : ''; ?></span>
                                        <?php elseif ($has_phase_4): ?>
                                            <span class="tes-rd-p4-ready" title="This batch has Phase-IV surveys and can be archived manually">Phase-IV Ready</span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="tes-rd-batch-meta">
                                        <strong><?php echo intval($batch['total']); ?></strong> Surveys &middot;
                                        <strong><?php echo intval($batch['submissions']); ?></strong> Submissions
                                        <?php if ($batch['score_cnt'] > 0): ?>
                                            &middot; Avg: <strong style="color:#0284c7;">★ <?php echo number_format($batch_avg, 2); ?>/5</strong>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </div>

                            <div class="tes-rd-phase-pills">
                                <?php foreach ($standard_phases as $sp):
                                    $p_slug = function_exists('tes_get_phase_slug') ? tes_get_phase_slug($sp) : 'phase-other';
                                    $p_cnt = isset($batch['phases'][$sp]) ? count($batch['phases'][$sp]) : 0;
                                ?>
                                    <span class="tes-rd-pill <?php echo esc_attr($p_slug); ?> <?php echo $p_cnt === 0 ? 'is-empty' : ''; ?>">
                                        <?php echo esc_html($sp); ?>: <strong><?php echo intval($p_cnt); ?></strong>
                                    </span>
                                <?php endforeach; ?>
                                <?php if (!empty($batch['extra_tabs'])):
                                    $ex_cnt = 0;
                                    foreach ($batch['extra_tabs'] as $et) $ex_cnt += count($batch['phases'][$et]);
                                ?>
                                    <span class="tes-rd-pill phase-other">Other: <strong><?php echo intval($ex_cnt); ?></strong></span>
                                <?php endif; ?>
                            </div>

                            <div class="tes-rd-header-actions">
                                <button type="button" class="button button-small tes-batch-csv-btn" data-batch-name="<?php echo esc_attr($batch_label); ?>" title="Download CSV for this batch">
                                    <span class="dashicons dashicons-download" style="font-size:13px; width:13px; height:13px; vertical-align:middle; margin-top:-2px;"></span> CSV
                                </button>
                                <?php if ($is_archived_card): ?>
                                    <button type="button" class="button button-small tes-restore-batch-btn" data-batch-name="<?php echo esc_attr($batch_label); ?>" title="Restore batch back to Active">
                                        &#8634; Restore
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="button button-small tes-archive-batch-btn" data-batch-name="<?php echo esc_attr($batch_label); ?>" title="Move this batch to Archive manually">
                                        <span class="dashicons dashicons-archive" style="font-size:14px; width:14px; height:14px; vertical-align:middle; margin-top:-2px;"></span> Archive
                                    </button>
                                <?php endif; ?>
                                <span class="tes-rd-chevron"><span class="dashicons dashicons-arrow-down-alt2"></span></span>
                            </div>
                        </div>

                        <div class="tes-rd-batch-body" style="<?php echo $is_open ? '' : 'display:none;'; ?>">
                            <div class="tes-rd-phase-tabs" role="tablist">
                                <?php foreach ($all_tabs as $tp):
                                    $p_slug = function_exists('tes_get_phase_slug') ? tes_get_phase_slug($tp) : 'phase-other';
                                    $p_cnt = isset($batch['phases'][$tp]) ? count($batch['phases'][$tp]) : 0;
                                    $is_active_tab = ($tp === $default_phase);
                                ?>
                                    <button type="button"
                                            class="tes-rd-phase-tab <?php echo esc_attr($p_slug); ?> <?php echo $is_active_tab ? 'active' : ''; ?>"
                                            data-phase-tab="<?php echo esc_attr($tp); ?>"
                                            role="tab"
                                            aria-selected="<?php echo $is_active_tab ? 'true' : 'false'; ?>">
                                        <span class="tes-rd-dot dot-<?php echo esc_attr($p_slug); ?>"></span>
                                        <span><?php echo esc_html($tp); ?></span>
                                        <span class="tes-rd-tab-count"><?php echo intval($p_cnt); ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>

                            <?php foreach ($all_tabs as $tp):
                                $phase_surveys = isset($batch['phases'][$tp]) ? $batch['phases'][$tp] : [];
                                $is_active_panel = ($tp === $default_phase);
                            ?>
                                <div class="tes-rd-phase-panel" data-phase-panel="<?php echo esc_attr($tp); ?>" style="<?php echo $is_active_panel ? '' : 'display:none;'; ?>">
                                    <?php if (!empty($phase_surveys)): ?>
                                        <div style="overflow-x:auto;">
                                            <table class="tes-rd-table">
                                                <thead>
                                                    <tr>
                                                        <th>Survey Title</th>
                                                        <th>Teacher &amp; Department</th>
                                                        <th>Class</th>
                                                        <th>Group</th>
                                                        <th style="text-align:center;">Status</th>
                                                        <th style="text-align:center;">Submissions</th>
                                                        <th style="text-align:center;">Average Score</th>
                                                        <th style="text-align:right;">Action</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($phase_surveys as $survey): ?>
                                                        <tr>
                                                            <td>
                                                                <div style="font-weight:600; color:#0f172a; font-size:13.5px;"><?php echo esc_html($survey->title); ?></div>
                                                                <?php if (!empty($survey->created_at)): ?>
                                                                    <div style="font-size:11.5px; color:#94a3b8; margin-top:2px;"><?php echo esc_html(date('F j, Y', strtotime($survey->created_at))); ?></div>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td>
                                                                <div style="font-weight:600; color:#1e293b;"><?php echo esc_html($survey->teacher_name ?: 'N/A'); ?></div>
                                                                <div style="font-size:11.5px; color:#64748b;"><?php echo esc_html($survey->department ?: 'N/A'); ?></div>
                                                            </td>
                                                            <td><span class="tes-rd-chip"><?php echo esc_html($survey->class_name ?: 'N/A'); ?></span></td>
                                                            <td>
                                                                <?php
                                                                $s_grp = !empty($survey->survey_group) ? $survey->survey_group : (!empty($survey->teacher_group) ? $survey->teacher_group : '');
                                                                if (!empty($s_grp) && strcasecmp($s_grp, 'all') !== 0): ?>
                                                                    <span class="tes-rd-group-badge"><?php echo esc_html(stripos($s_grp, 'group') === 0 ? $s_grp : 'Group ' . $s_grp); ?></span>
                                                                <?php else: ?>
                                                                    <span style="color:#94a3b8; font-size:12px;">All Groups</span>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td style="text-align:center;">
                                                                <?php if (!empty($survey->status) && $survey->status === 'paused'): ?>
                                                                    <span class="tes-rd-status paused"><span class="tes-rd-dot amber"></span> Paused</span>
                                                                <?php else: ?>
                                                                    <span class="tes-rd-status active"><span class="tes-rd-dot green"></span> Active</span>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td style="text-align:center;">
                                                                <span class="tes-rd-sub-count"><?php echo intval($survey->_sub_count); ?></span>
                                                            </td>
                                                            <td style="text-align:center;">
                                                                <?php if ($survey->_score_count > 0):
                                                                    $badge_bg = $survey->_avg >= 3.5 ? '#ecfdf5' : ($survey->_avg >= 2.5 ? '#fef3c7' : '#fee2e2');
                                                                    $badge_color = $survey->_avg >= 3.5 ? '#047857' : ($survey->_avg >= 2.5 ? '#b45309' : '#dc2626');
                                                                ?>
                                                                    <span class="tes-rd-score" style="background:<?php echo $badge_bg; ?>; color:<?php echo $badge_color; ?>;">
                                                                        ★ <?php echo number_format($survey->_avg, 2); ?> <span style="font-weight:400; font-size:11px; opacity:.85;">/ 5</span>
                                                                    </span>
                                                                <?php else: ?>
                                                                    <span class="tes-rd-score nodata">No Data</span>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td style="text-align:right;">
                                                                <a href="<?php echo esc_url(admin_url('admin.php?page=tes-dashboard&survey_id=' . $survey->id)); ?>" class="tes-rd-view-btn">
                                                                    View Results &rarr;
                                                                </a>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php else: ?>
                                        <div class="tes-rd-empty">
                                            <span class="dashicons dashicons-chart-bar"></span>
                                            <div>No surveys in <strong><?php echo esc_html($tp); ?></strong> of <strong><?php echo esc_html($batch_label); ?></strong>.</div>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php }; ?>

                <div id="tes-rd-batch-view">
                    <div id="tes-rd-active-empty" class="tes-rd-card" style="text-align:center; padding:40px 20px; <?php echo empty($active_batches) ? '' : 'display:none;'; ?>">
                        <span class="dashicons dashicons-yes-alt" style="font-size:36px; width:36px; height:36px; color:#16a34a; margin-bottom:8px;"></span>
                        <h3 style="margin:0 0 6px; color:#1e293b;">No Active Batches</h3>
                        <p style="margin:0; color:#64748b;">All batches are currently in the Archive section. Open the Archive tab to view or restore them.</p>
                    </div>
                    <?php
                    $b_idx = 0;
                    foreach ($active_batches as $batch_label => $batch) {
                        $is_open = ($has_active_filter || count($active_batches) === 1 || $b_idx === 0);
                        $render_batch_card($batch_label, $batch, $is_open, false);
                        $b_idx++;
                    }
                    ?>
                </div>

                <!-- ARCHIVED BATCHES VIEW -->
                <div id="tes-rd-archive-view" style="display:none;">
                    <div class="tes-rd-archive-banner">
                        <span class="dashicons dashicons-archive"></span>
                        <div>
                            <strong>Archived Batches</strong>
                            <span>Batches that completed Phase-IV and were manually moved to Archive. You can view all historical results or restore any batch back to Active.</span>
                        </div>
                    </div>
                    <div id="tes-rd-archive-empty" class="tes-rd-card" style="text-align:center; padding:40px 20px; <?php echo empty($archived_batches) ? '' : 'display:none;'; ?>">
                        <span class="dashicons dashicons-archive" style="font-size:36px; width:36px; height:36px; color:#94a3b8; margin-bottom:8px;"></span>
                        <h3 style="margin:0 0 6px; color:#1e293b;">No Archived Batches Yet</h3>
                        <p style="margin:0; color:#64748b;">When a batch completes Phase-IV, click the <strong>Archive</strong> button on that batch card to move it here.</p>
                    </div>
                    <?php
                    foreach ($archived_batches as $batch_label => $batch) {
                        $render_batch_card($batch_label, $batch, false, true);
                    }
                    ?>
                </div>

                <!-- ALL SURVEYS FLAT TABLE VIEW (Paginated) -->
                <div id="tes-rd-table-view" style="display:none;">
                    <div class="tes-rd-card">
                        <div class="tes-rd-card-head">
                            <div>
                                <h3>All Surveys List</h3>
                                <p>Showing <?php echo esc_html($survey_list_first); ?>–<?php echo esc_html($survey_list_last); ?> of <?php echo esc_html($survey_list_total); ?> surveys</p>
                            </div>
                            <div style="display:flex; align-items:center; gap:8px;">
                                <button type="button" class="tes-rd-csv-btn small" id="tes-rd-export-table-csv">
                                    <span class="dashicons dashicons-download"></span> Download CSV
                                </button>
                                <span class="tes-rd-chip"><?php echo count($surveys); ?> Surveys</span>
                            </div>
                        </div>

                        <div style="overflow-x:auto;">
                            <table class="tes-rd-table">
                                <thead>
                                    <tr>
                                        <th>Survey Title</th>
                                        <th>Teacher &amp; Department</th>
                                        <th>Batch</th>
                                        <th>Phase</th>
                                        <th>Class</th>
                                        <th>Group</th>
                                        <th style="text-align:center;">Status</th>
                                        <th style="text-align:center;">Submissions</th>
                                        <th style="text-align:center;">Average Score</th>
                                        <th style="text-align:right;">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($surveys_for_list as $survey): ?>
                                        <tr>
                                            <td>
                                                <div style="font-weight:600; color:#0f172a; font-size:13.5px;"><?php echo esc_html($survey->title); ?></div>
                                                <?php if (!empty($survey->created_at)): ?>
                                                    <div style="font-size:11.5px; color:#94a3b8; margin-top:2px;"><?php echo esc_html(date('F j, Y', strtotime($survey->created_at))); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div style="font-weight:600; color:#1e293b;"><?php echo esc_html($survey->teacher_name ?: 'N/A'); ?></div>
                                                <div style="font-size:11.5px; color:#64748b;"><?php echo esc_html($survey->department ?: 'N/A'); ?></div>
                                            </td>
                                            <td><span class="tes-rd-batch-chip"><?php echo esc_html($survey->batch_label); ?></span></td>
                                            <td><span class="tes-rd-chip"><?php echo esc_html($survey->normalized_phase); ?></span></td>
                                            <td><span class="tes-rd-chip"><?php echo esc_html($survey->class_name ?: 'N/A'); ?></span></td>
                                            <td>
                                                <?php
                                                $s_grp = !empty($survey->survey_group) ? $survey->survey_group : (!empty($survey->teacher_group) ? $survey->teacher_group : '');
                                                if (!empty($s_grp) && strcasecmp($s_grp, 'all') !== 0): ?>
                                                    <span class="tes-rd-group-badge"><?php echo esc_html(stripos($s_grp, 'group') === 0 ? $s_grp : 'Group ' . $s_grp); ?></span>
                                                <?php else: ?>
                                                    <span style="color:#94a3b8; font-size:12px;">All</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align:center;">
                                                <?php if (!empty($survey->status) && $survey->status === 'paused'): ?>
                                                    <span class="tes-rd-status paused"><span class="tes-rd-dot amber"></span> Paused</span>
                                                <?php else: ?>
                                                    <span class="tes-rd-status active"><span class="tes-rd-dot green"></span> Active</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align:center;"><span class="tes-rd-sub-count"><?php echo intval($survey->_sub_count); ?></span></td>
                                            <td style="text-align:center;">
                                                <?php if ($survey->_score_count > 0):
                                                    $badge_bg = $survey->_avg >= 3.5 ? '#ecfdf5' : ($survey->_avg >= 2.5 ? '#fef3c7' : '#fee2e2');
                                                    $badge_color = $survey->_avg >= 3.5 ? '#047857' : ($survey->_avg >= 2.5 ? '#b45309' : '#dc2626');
                                                ?>
                                                    <span class="tes-rd-score" style="background:<?php echo $badge_bg; ?>; color:<?php echo $badge_color; ?>;">
                                                        ★ <?php echo number_format($survey->_avg, 2); ?> <span style="font-weight:400; font-size:11px; opacity:.85;">/ 5</span>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="tes-rd-score nodata">No Data</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align:right;">
                                                <a href="<?php echo esc_url(admin_url('admin.php?page=tes-dashboard&survey_id=' . $survey->id)); ?>" class="tes-rd-view-btn">
                                                    View Results &rarr;
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($survey_list_total_pages > 1): ?>
                            <?php
                            $pagination_start = max(1, $survey_list_page - 2);
                            $pagination_end = min($survey_list_total_pages, $survey_list_page + 2);
                            $survey_page_url = function ($page_number) use ($search_term, $filter_batch, $filter_phase, $filter_status) {
                                $args = [
                                    'page'        => 'tes-dashboard',
                                    'survey_page' => $page_number,
                                ];
                                if ($search_term !== '') $args['s'] = $search_term;
                                if ($filter_batch !== '') $args['filter_batch'] = $filter_batch;
                                if ($filter_phase !== '') $args['filter_phase'] = $filter_phase;
                                if ($filter_status !== '') $args['filter_status'] = $filter_status;
                                return add_query_arg($args, admin_url('admin.php'));
                            };
                            ?>
                            <nav aria-label="Survey list pages" style="display:flex; justify-content:center; align-items:center; gap:6px; padding:16px; border-top:1px solid #f1f5f9;">
                                <?php if ($survey_list_page > 1): ?>
                                    <a class="button" href="<?php echo esc_url($survey_page_url($survey_list_page - 1)); ?>">Previous</a>
                                <?php endif; ?>
                                <?php if ($pagination_start > 1): ?>
                                    <a class="button" href="<?php echo esc_url($survey_page_url(1)); ?>">1</a>
                                    <?php if ($pagination_start > 2): ?><span aria-hidden="true">…</span><?php endif; ?>
                                <?php endif; ?>
                                <?php for ($page_number = $pagination_start; $page_number <= $pagination_end; $page_number++): ?>
                                    <?php if ($page_number === $survey_list_page): ?>
                                        <span aria-current="page" class="button button-primary"><?php echo esc_html($page_number); ?></span>
                                    <?php else: ?>
                                        <a class="button" href="<?php echo esc_url($survey_page_url($page_number)); ?>"><?php echo esc_html($page_number); ?></a>
                                    <?php endif; ?>
                                <?php endfor; ?>
                                <?php if ($pagination_end < $survey_list_total_pages): ?>
                                    <?php if ($pagination_end < $survey_list_total_pages - 1): ?><span aria-hidden="true">…</span><?php endif; ?>
                                    <a class="button" href="<?php echo esc_url($survey_page_url($survey_list_total_pages)); ?>"><?php echo esc_html($survey_list_total_pages); ?></a>
                                <?php endif; ?>
                                <?php if ($survey_list_page < $survey_list_total_pages): ?>
                                    <a class="button" href="<?php echo esc_url($survey_page_url($survey_list_page + 1)); ?>">Next</a>
                                <?php endif; ?>
                            </nav>
                        <?php endif; ?>
                    </div>
                </div>

            <?php else: ?>
                <div class="tes-rd-card" style="text-align:center; padding:45px 20px;">
                    <span class="dashicons dashicons-chart-pie" style="font-size:40px; width:40px; height:40px; color:#94a3b8; margin-bottom:10px;"></span>
                    <h3 style="margin:0 0 6px; color:#1e293b;">No surveys found</h3>
                    <p style="margin:0; color:#64748b;">No evaluation surveys match your current Batch, Phase, Status, or Search filters.</p>
                </div>
            <?php endif; ?>

            <div id="tes-rd-toast" class="tes-rd-toast" role="status" aria-live="polite"></div>

            <?php
            // Pre-rendered JSON for Overview / Batch / Archive CSV Exports
            $overview_export_rows = [];
            foreach ($surveys as $esv) {
                $es_grp = !empty($esv->survey_group) ? $esv->survey_group : (!empty($esv->teacher_group) ? $esv->teacher_group : 'All');
                $es_status = (!empty($esv->status) && $esv->status === 'paused') ? 'Paused' : 'Active';
                $es_arch = function_exists('tes_is_batch_archived') && tes_is_batch_archived($esv->batch_label) ? 'Archived' : 'Active';
                $overview_export_rows[] = [
                    'id'          => intval($esv->id),
                    'title'       => $esv->title,
                    'teacher'     => $esv->teacher_name ?: 'N/A',
                    'department'  => $esv->department ?: 'N/A',
                    'batch'       => $esv->batch_label,
                    'phase'       => $esv->normalized_phase,
                    'class_name'  => $esv->class_name ?: 'N/A',
                    'group'       => $es_grp,
                    'status'      => $es_status,
                    'batch_state' => $es_arch,
                    'submissions' => intval($esv->_sub_count),
                    'avg_score'   => $esv->_score_count > 0 ? number_format($esv->_avg, 2) : 'No Data',
                    'created_at'  => !empty($esv->created_at) ? date('Y-m-d', strtotime($esv->created_at)) : '',
                ];
            }
            ?>
            <script type="application/json" id="tes-overview-export-data">
            <?php echo wp_json_encode($overview_export_rows); ?>
            </script>

        <?php endif; ?>
    </div>

    <!-- Scoped Styles for Results Dashboard & Print -->
    <style>
        .tes-rd-hero {
            background: linear-gradient(135deg, #0c273d 0%, #075985 55%, #0284c7 100%);
            color: #fff;
            border-radius: 14px;
            padding: 20px 24px;
            margin-bottom: 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
            box-shadow: 0 8px 24px rgba(12, 39, 61, 0.16);
        }
        .tes-rd-hero-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .tes-rd-hero-icon {
            width: 50px;
            height: 50px;
            border-radius: 12px;
            background: rgba(255, 255, 255, 0.16);
            backdrop-filter: blur(4px);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .tes-rd-hero-icon .dashicons {
            font-size: 26px;
            width: 26px;
            height: 26px;
            color: #fff;
        }
        .tes-rd-hero-kicker {
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            color: #bae6fd;
            margin-bottom: 2px;
        }
        .tes-rd-title {
            margin: 0 0 3px 0;
            padding: 0;
            font-size: 24px;
            font-weight: 700;
            color: #fff;
            line-height: 1.2;
        }
        .tes-rd-subtitle {
            margin: 0;
            color: #e0f2fe;
            font-size: 13px;
        }
        .tes-rd-hero-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .tes-rd-hero-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(255, 255, 255, 0.96);
            color: #0c273d !important;
            border: none;
            border-radius: 8px;
            padding: 9px 16px;
            font-size: 13px;
            font-weight: 700;
            text-decoration: none !important;
            cursor: pointer;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.14);
            transition: transform 0.15s, background 0.15s;
        }
        .tes-rd-hero-btn:hover {
            background: #fff;
            transform: translateY(-1px);
        }
        .tes-rd-hero-btn .dashicons {
            font-size: 16px;
            width: 16px;
            height: 16px;
        }
        .tes-rd-csv-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #16a34a;
            color: #fff !important;
            border: 1px solid #15803d;
            border-radius: 7px;
            padding: 7px 14px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s;
        }
        .tes-rd-csv-btn:hover {
            background: #15803d;
        }
        .tes-rd-csv-btn.secondary {
            background: #f0fdf4;
            color: #15803d !important;
            border-color: #86efac;
        }
        .tes-rd-csv-btn.secondary:hover {
            background: #16a34a;
            color: #fff !important;
        }
        .tes-rd-csv-btn.small {
            padding: 4px 10px;
            font-size: 12px;
            border-radius: 5px;
        }
        .tes-rd-csv-btn .dashicons {
            font-size: 15px;
            width: 15px;
            height: 15px;
            line-height: 1;
        }
        .tes-rd-print-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #0284c7;
            color: #fff !important;
            border: 1px solid #0369a1;
            border-radius: 7px;
            padding: 7px 15px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.15s;
        }
        .tes-rd-print-btn:hover { background: #0369a1; }
        .tes-rd-print-btn .dashicons {
            font-size: 16px;
            width: 16px;
            height: 16px;
            line-height: 1;
        }
        .tes-batch-csv-btn {
            color: #15803d !important;
            border-color: #86efac !important;
            background: #f0fdf4 !important;
            font-weight: 600 !important;
        }
        .tes-batch-csv-btn:hover {
            background: #16a34a !important;
            color: #fff !important;
            border-color: #16a34a !important;
        }
        .tes-rd-subtitle {
            margin: 0;
            color: #64748b;
            font-size: 13.5px;
        }

        /* Filter Toolbar */
        .tes-filter-card {
            background: #fff;
            padding: 15px 18px;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
            margin-bottom: 18px;
        }
        .tes-rd-filter-form {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
        }
        .tes-rd-search-wrap {
            position: relative;
            flex: 1.2;
            min-width: 210px;
        }
        .tes-rd-search-wrap .dashicons {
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
        .tes-rd-search-wrap input {
            width: 100%;
            padding: 6px 10px 6px 32px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            font-size: 13px;
            height: 36px;
            box-sizing: border-box;
        }
        .tes-rd-select {
            height: 36px !important;
            border: 1px solid #cbd5e1 !important;
            border-radius: 7px !important;
            font-size: 13px !important;
            padding: 0 26px 0 10px !important;
            background: #fff !important;
            color: #1e293b !important;
            min-width: 125px;
        }
        .tes-rd-primary-btn {
            height: 36px !important;
            padding: 0 16px !important;
            background: #0284c7 !important;
            border-color: #0284c7 !important;
            border-radius: 7px !important;
            font-weight: 600 !important;
            font-size: 13px !important;
        }
        .tes-rd-primary-btn:hover {
            background: #0369a1 !important;
            border-color: #0369a1 !important;
        }
        .tes-rd-reset-btn {
            height: 36px !important;
            line-height: 34px !important;
            padding: 0 12px !important;
            border-radius: 7px !important;
            font-size: 13px !important;
        }

        /* Summary Stat Cards */
        .tes-rd-stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(165px, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }
        .tes-rd-stat-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 14px 16px;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
            border-top: 3px solid #cbd5e1;
        }
        .tes-rd-stat-card.accent-blue   { border-top-color: #0284c7; }
        .tes-rd-stat-card.accent-indigo { border-top-color: #6366f1; }
        .tes-rd-stat-card.accent-green  { border-top-color: #16a34a; }
        .tes-rd-stat-card.accent-amber  { border-top-color: #d97706; }
        .tes-rd-stat-card.accent-teal   { border-top-color: #0d9488; }
        .tes-rd-stat-label {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 11.5px;
            font-weight: 700;
            color: #475569;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .tes-rd-stat-value {
            font-size: 25px;
            font-weight: 700;
            color: #0f172a;
            line-height: 1.2;
            margin: 5px 0 2px;
        }
        .tes-rd-stat-sub {
            font-size: 12px;
            color: #94a3b8;
        }

        /* Dots */
        .tes-rd-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            flex-shrink: 0;
        }
        .tes-rd-dot.green { background: #22c55e; }
        .tes-rd-dot.amber { background: #f59e0b; }
        .tes-rd-dot.dot-phase-1 { background: #2563eb; }
        .tes-rd-dot.dot-phase-2 { background: #7c3aed; }
        .tes-rd-dot.dot-phase-3 { background: #0d9488; }
        .tes-rd-dot.dot-phase-4 { background: #d97706; }
        .tes-rd-dot.dot-phase-other { background: #64748b; }

        /* View Switcher */
        .tes-rd-viewbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 14px;
        }
        .tes-rd-seg {
            display: inline-flex;
            background: #e2e8f0;
            padding: 3px;
            border-radius: 8px;
            gap: 2px;
        }
        .tes-rd-seg-btn {
            border: none;
            background: transparent;
            color: #475569;
            font-size: 12.5px;
            font-weight: 600;
            padding: 6px 13px;
            border-radius: 6px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.15s;
        }
        .tes-rd-seg-btn .dashicons {
            font-size: 15px;
            width: 15px;
            height: 15px;
        }
        .tes-rd-seg-btn.active {
            background: #fff;
            color: #0f172a;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08);
        }
        .tes-rd-global-btns {
            display: flex;
            gap: 6px;
        }

        /* Batch Cards */
        .tes-rd-batch-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            margin-bottom: 14px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .tes-rd-batch-card.is-open {
            border-color: #7dd3fc;
            box-shadow: 0 4px 12px rgba(2, 132, 199, 0.08);
        }
        .tes-rd-batch-header {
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
        .tes-rd-batch-header:hover { background: #f8fafc; }
        .tes-rd-batch-card.is-open .tes-rd-batch-header {
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
        }
        .tes-rd-batch-title {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .tes-rd-batch-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: linear-gradient(135deg, #0284c7, #0369a1);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .tes-rd-batch-icon .dashicons { font-size: 20px; width: 20px; height: 20px; }
        .tes-rd-batch-title h3 {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            color: #0f172a;
        }
        .tes-rd-batch-meta {
            font-size: 12.5px;
            color: #64748b;
        }
        .tes-rd-phase-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-left: auto;
        }
        .tes-rd-pill {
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
        .tes-rd-pill.phase-1 { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; }
        .tes-rd-pill.phase-2 { background: #f5f3ff; color: #6d28d9; border-color: #ddd6fe; }
        .tes-rd-pill.phase-3 { background: #f0fdfa; color: #0f766e; border-color: #99f6e4; }
        .tes-rd-pill.phase-4 { background: #fffbeb; color: #b45309; border-color: #fde68a; }
        .tes-rd-pill.phase-other { background: #f1f5f9; color: #475569; border-color: #cbd5e1; }
        .tes-rd-pill.is-empty { opacity: 0.55; }
        .tes-rd-chevron {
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
        .tes-rd-batch-card.is-open .tes-rd-chevron {
            transform: rotate(180deg);
            background: #e0f2fe;
            color: #0284c7;
        }

        /* 4 Phase Tabs */
        .tes-rd-phase-tabs {
            display: flex;
            gap: 6px;
            padding: 12px 16px 0;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            overflow-x: auto;
        }
        .tes-rd-phase-tab {
            border: 1px solid transparent;
            border-bottom: none;
            background: transparent;
            padding: 9px 15px;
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
        .tes-rd-phase-tab:hover { background: #fff; color: #0f172a; }
        .tes-rd-phase-tab.active {
            background: #fff;
            color: #0f172a;
            border-color: #e2e8f0;
            border-bottom: 1px solid #fff;
        }
        .tes-rd-phase-tab.active.phase-1 { border-top: 3px solid #2563eb; color: #1d4ed8; }
        .tes-rd-phase-tab.active.phase-2 { border-top: 3px solid #7c3aed; color: #6d28d9; }
        .tes-rd-phase-tab.active.phase-3 { border-top: 3px solid #0d9488; color: #0f766e; }
        .tes-rd-phase-tab.active.phase-4 { border-top: 3px solid #d97706; color: #b45309; }
        .tes-rd-phase-tab.active.phase-other { border-top: 3px solid #64748b; }
        .tes-rd-tab-count {
            background: #e2e8f0;
            color: #334155;
            font-size: 11px;
            font-weight: 700;
            padding: 1px 7px;
            border-radius: 999px;
        }
        .tes-rd-phase-tab.active.phase-1 .tes-rd-tab-count { background: #dbeafe; color: #1d4ed8; }
        .tes-rd-phase-tab.active.phase-2 .tes-rd-tab-count { background: #ede9fe; color: #6d28d9; }
        .tes-rd-phase-tab.active.phase-3 .tes-rd-tab-count { background: #ccfbf1; color: #0f766e; }
        .tes-rd-phase-tab.active.phase-4 .tes-rd-tab-count { background: #fef3c7; color: #b45309; }

        /* Modern Table Card */
        .tes-rd-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
        }
        .tes-rd-card-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 15px 20px;
            border-bottom: 1px solid #f1f5f9;
            background: #f8fafc;
        }
        .tes-rd-card-head h3 { margin: 0; font-size: 16px; font-weight: 700; color: #0f172a; }
        .tes-rd-card-head p { margin: 2px 0 0; font-size: 12.5px; color: #64748b; }
        .tes-rd-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
            text-align: left;
        }
        .tes-rd-table thead th {
            padding: 11px 14px;
            background: #f8fafc;
            color: #475569;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            border-bottom: 1px solid #e2e8f0;
            white-space: nowrap;
        }
        .tes-rd-table tbody td {
            padding: 12px 14px;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
        }
        .tes-rd-table tbody tr:hover { background: #f8fafc; }
        .tes-rd-chip {
            display: inline-block;
            background: #f1f5f9;
            color: #475569;
            font-size: 12px;
            font-weight: 500;
            padding: 3px 8px;
            border-radius: 5px;
            border: 1px solid #e2e8f0;
            white-space: nowrap;
        }
        .tes-rd-batch-chip {
            display: inline-block;
            background: #ede9fe;
            color: #5b21b6;
            font-size: 12px;
            font-weight: 600;
            padding: 3px 9px;
            border-radius: 999px;
            border: 1px solid #ddd6fe;
            white-space: nowrap;
        }
        .tes-rd-group-badge {
            display: inline-block;
            background: #e0f2fe;
            color: #0369a1;
            font-size: 12px;
            font-weight: 600;
            padding: 3px 9px;
            border-radius: 999px;
            border: 1px solid #bae6fd;
            white-space: nowrap;
        }
        .tes-rd-status {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 11.5px;
            font-weight: 600;
            padding: 3px 9px;
            border-radius: 999px;
            border: 1px solid transparent;
        }
        .tes-rd-status.active { background: #dcfce7; color: #15803d; border-color: #86efac; }
        .tes-rd-status.paused { background: #fef3c7; color: #92400e; border-color: #fde68a; }
        .tes-rd-sub-count {
            display: inline-block;
            min-width: 28px;
            padding: 3px 8px;
            background: #f1f5f9;
            color: #0f172a;
            font-weight: 700;
            font-size: 12.5px;
            border-radius: 6px;
        }
        .tes-rd-score {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-weight: 700;
            font-size: 12.5px;
            padding: 4px 10px;
            border-radius: 999px;
            white-space: nowrap;
        }
        .tes-rd-score.nodata {
            background: #f1f5f9;
            color: #94a3b8;
            font-weight: 500;
        }
        .tes-rd-view-btn {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: #0284c7;
            color: #fff !important;
            text-decoration: none !important;
            padding: 6px 13px;
            border-radius: 6px;
            font-weight: 600;
            font-size: 12.5px;
            white-space: nowrap;
            transition: background 0.15s;
        }
        .tes-rd-view-btn:hover { background: #0369a1; }
        .tes-rd-empty {
            text-align: center;
            padding: 28px 16px;
            color: #64748b;
        }
        .tes-rd-empty .dashicons {
            font-size: 28px;
            width: 28px;
            height: 28px;
            color: #94a3b8;
            margin-bottom: 6px;
        }

        /* Archive Controls & Styles */
        .tes-rd-header-actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .tes-rd-batch-icon.is-archived {
            background: linear-gradient(135deg, #64748b, #475569);
        }
        .tes-rd-batch-card.is-archived {
            border-color: #cbd5e1;
            background: #fcfcfd;
        }
        .tes-rd-p4-ready {
            display: inline-flex;
            align-items: center;
            background: #dcfce7;
            color: #15803d;
            border: 1px solid #86efac;
            font-size: 11px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 999px;
        }
        .tes-rd-arch-badge {
            display: inline-flex;
            align-items: center;
            background: #e2e8f0;
            color: #334155;
            font-size: 11px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 999px;
        }
        .tes-archive-batch-btn {
            color: #92400e !important;
            border-color: #fcd34d !important;
            background: #fffbeb !important;
            font-weight: 600 !important;
        }
        .tes-archive-batch-btn:hover {
            background: #d97706 !important;
            color: #fff !important;
            border-color: #d97706 !important;
        }
        .tes-restore-batch-btn {
            color: #15803d !important;
            border-color: #86efac !important;
            background: #f0fdf4 !important;
            font-weight: 600 !important;
        }
        .tes-restore-batch-btn:hover {
            background: #16a34a !important;
            color: #fff !important;
            border-color: #16a34a !important;
        }
        .tes-rd-archive-banner {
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
        .tes-rd-archive-banner .dashicons {
            color: #475569;
            font-size: 22px;
            width: 22px;
            height: 22px;
        }
        .tes-rd-archive-banner strong { display: block; color: #0f172a; margin-bottom: 2px; }
        .tes-rd-toast {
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
        .tes-rd-toast.show { opacity: 1; transform: translateY(0); }
        .tes-rd-toast.success { background: #15803d; }
        .tes-rd-toast.error { background: #b91c1c; }

        /* Individual Survey Report: Modern 2-Column Layout & Strict 2-Page PDF Styles */
        .tes-tp-summary-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 20px 22px;
            margin-bottom: 20px;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.05);
            width: 100%;
            box-sizing: border-box;
        }
        .tes-tp-brand-header {
            text-align: center;
            margin-bottom: 16px;
            padding-bottom: 14px;
            border-bottom: 1px solid #f1f5f9;
        }
        .tes-tp-brand-pill {
            display: inline-block;
            background: linear-gradient(135deg, #0c273d, #0369a1);
            color: #ffffff;
            padding: 6px 16px;
            border-radius: 7px;
            font-size: 14.5px;
            font-weight: 700;
            letter-spacing: 0.25px;
            margin-bottom: 4px;
        }
        .tes-tp-brand-sub { font-size: 11.5px; color: #64748b; margin-bottom: 6px; }
        .tes-tp-report-title { margin: 4px 0 2px; font-size: 19px; font-weight: 700; color: #0f172a; }
        .tes-tp-report-date { font-size: 12px; color: #64748b; }

        .tes-tp-kpi-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
        }
        @media (max-width: 768px) { .tes-tp-kpi-grid { grid-template-columns: 1fr; } }
        .tes-tp-kpi-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 14px 16px;
            text-align: center;
        }
        .tes-tp-kpi-teacher { text-align: left; border-top: 3px solid #6366f1; }
        .tes-tp-kpi-score { border-top: 3px solid #0284c7; }
        .tes-tp-kpi-resp { border-top: 3px solid #0d9488; }
        .tes-tp-kpi-label {
            font-size: 10.5px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #64748b;
            font-weight: 700;
            margin-bottom: 5px;
        }
        .tes-tp-kpi-big { font-size: 28px; font-weight: 800; color: #0284c7; line-height: 1.15; }
        .tes-tp-kpi-big span { font-size: 14px; font-weight: 500; color: #64748b; }
        .tes-tp-rating-pill { display: inline-block; margin-top: 6px; font-size: 11.5px; font-weight: 700; padding: 2px 10px; border-radius: 999px; }
        .tes-tp-teacher-name { font-size: 15px; font-weight: 700; color: #0f172a; margin-bottom: 4px; }
        .tes-tp-teacher-meta { font-size: 12px; color: #475569; line-height: 1.5; }
        .tes-tp-resp-num { font-size: 20px; font-weight: 700; color: #0f172a; margin-bottom: 4px; }
        .tes-tp-resp-num span { font-size: 12.5px; font-weight: 500; color: #64748b; }
        .tes-tp-resp-sub { font-size: 11.5px; color: #64748b; margin-top: 4px; }
        .tes-tp-progress-wrap { margin-top: 6px; }
        .tes-tp-progress-meta { display: flex; justify-content: space-between; font-size: 11px; color: #64748b; margin-bottom: 3px; }
        .tes-tp-progress-track { background: #e2e8f0; height: 6px; border-radius: 3px; overflow: hidden; }
        .tes-tp-progress-fill { background: #0d9488; height: 100%; border-radius: 3px; }

        .tes-teacher-pdf-section-header {
            margin: 20px 0 12px;
            display: flex;
            align-items: center;
            gap: 10px;
            border-bottom: 2px solid #0284c7;
            padding-bottom: 6px;
        }
        .tes-teacher-pdf-section-header.is-implicit { border-bottom-color: #7c3aed; }
        .tes-teacher-pdf-section-header h2 { margin: 0; font-size: 15px; font-weight: 700; color: #0f172a; text-transform: uppercase; letter-spacing: 0.45px; }
        .tes-tp-sec-badge { background: #e0f2fe; color: #0284c7; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 999px; }
        .tes-teacher-pdf-section-header.is-implicit .tes-tp-sec-badge { background: #ede9fe; color: #6d28d9; }

        .tes-tp-questions-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 14px;
        }
        @media (max-width: 820px) { .tes-tp-questions-grid { grid-template-columns: 1fr; } }
        .tes-teacher-question-container {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 11px;
            padding: 13px 14px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
            page-break-inside: avoid;
            break-inside: avoid;
        }
        .tes-teacher-question-container:hover { border-color: #bae6fd; box-shadow: 0 4px 12px rgba(2, 132, 199, 0.07); }
        .tes-tp-q-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; margin-bottom: 10px; padding-bottom: 8px; border-bottom: 1px solid #f1f5f9; }
        .tes-tp-q-title-wrap { display: flex; align-items: flex-start; gap: 8px; flex: 1; min-width: 0; }
        .tes-tp-q-num {
            display: inline-flex; align-items: center; justify-content: center;
            width: 22px; height: 22px; border-radius: 6px;
            background: #e0f2fe; color: #0369a1; font-size: 11px; font-weight: 800; flex-shrink: 0; margin-top: 1px;
        }
        .tes-tp-q-title { font-size: 12.8px; font-weight: 700; color: #0f172a; line-height: 1.32; }
        .tes-tp-q-sub { font-size: 10.5px; color: #64748b; font-style: italic; margin-top: 2px; line-height: 1.25; }
        .tes-tp-q-badge { font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 999px; white-space: nowrap; flex-shrink: 0; }
        .tes-tp-q-body { display: flex; align-items: center; gap: 10px; }
        .tes-teacher-table-wrapper { flex: 1; min-width: 0; }
        .tes-tp-opt-table { width: 100%; border-collapse: collapse; font-size: 11.2px; }
        .tes-tp-opt-table thead th { padding: 4px 5px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; color: #475569; font-weight: 700; font-size: 10px; text-transform: uppercase; text-align: left; }
        .tes-tp-opt-table tbody td { padding: 4px 5px; border-bottom: 1px solid #f1f5f9; color: #334155; vertical-align: middle; }
        .tes-tp-opt-table tbody tr:last-child td { border-bottom: none; }
        .tes-tp-opt-name { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 118px; }
        .tes-tp-opt-dot { display: inline-block; width: 7px; height: 7px; border-radius: 50%; margin-right: 4px; vertical-align: middle; }
        .tes-tp-opt-count { text-align: center; font-weight: 700; color: #0f172a; }
        .tes-tp-bar-row { display: flex; align-items: center; gap: 5px; }
        .tes-tp-bar-track { flex: 1; background: #f1f5f9; height: 5px; border-radius: 3px; overflow: hidden; min-width: 34px; }
        .tes-tp-bar-fill { height: 100%; border-radius: 3px; }
        .tes-tp-bar-pct { font-size: 10px; color: #64748b; font-weight: 600; min-width: 30px; text-align: right; }
        .tes-teacher-chart-wrapper { width: 105px; height: 105px; flex-shrink: 0; position: relative; }

        /* 2-Page PDF Mode (No CSS zoom, crisp font spacing) */
        .tes-pdf-2page-mode, .tes-pdf-2page-mode * {
            font-family: Arial, Helvetica, sans-serif !important;
            letter-spacing: 0 !important;
            word-spacing: normal !important;
            box-sizing: border-box !important;
        }
        .tes-pdf-2page-mode { background: #ffffff !important; padding: 0 !important; margin: 0 !important; }
        .tes-pdf-2page-mode .tes-tp-summary-card { padding: 12px 14px !important; margin: 0 0 10px 0 !important; box-shadow: none !important; border-radius: 8px !important; }
        .tes-pdf-2page-mode .tes-tp-brand-header { margin-bottom: 10px !important; padding-bottom: 8px !important; }
        .tes-pdf-2page-mode .tes-tp-brand-pill { font-size: 13px !important; padding: 5px 14px !important; line-height: 1.3 !important; }
        .tes-pdf-2page-mode .tes-tp-brand-sub { font-size: 10.5px !important; line-height: 1.3 !important; }
        .tes-pdf-2page-mode .tes-tp-report-title { font-size: 16px !important; line-height: 1.3 !important; margin: 4px 0 2px !important; }
        .tes-pdf-2page-mode .tes-tp-report-date { font-size: 11px !important; line-height: 1.3 !important; }
        .tes-pdf-2page-mode .tes-tp-kpi-grid { display: grid !important; grid-template-columns: repeat(3, minmax(0, 1fr)) !important; gap: 9px !important; }
        .tes-pdf-2page-mode .tes-tp-kpi-box { padding: 9px 11px !important; }
        .tes-pdf-2page-mode .tes-tp-kpi-label { font-size: 9.5px !important; margin-bottom: 4px !important; }
        .tes-pdf-2page-mode .tes-tp-kpi-big { font-size: 22px !important; line-height: 1.2 !important; }
        .tes-pdf-2page-mode .tes-tp-kpi-big span { font-size: 12px !important; }
        .tes-pdf-2page-mode .tes-tp-rating-pill { font-size: 10.5px !important; padding: 2px 9px !important; }
        .tes-pdf-2page-mode .tes-tp-teacher-name { font-size: 13px !important; line-height: 1.3 !important; margin-bottom: 3px !important; }
        .tes-pdf-2page-mode .tes-tp-teacher-meta { font-size: 10.5px !important; line-height: 1.4 !important; }
        .tes-pdf-2page-mode .tes-tp-resp-num { font-size: 16px !important; line-height: 1.2 !important; }
        .tes-pdf-2page-mode .tes-tp-resp-num span { font-size: 11px !important; }
        .tes-pdf-2page-mode .tes-teacher-pdf-section-header { margin: 10px 0 8px !important; padding-bottom: 4px !important; }
        .tes-pdf-2page-mode .tes-teacher-pdf-section-header h2 { font-size: 13px !important; line-height: 1.25 !important; }
        .tes-pdf-2page-mode .tes-tp-sec-badge { font-size: 10px !important; padding: 2px 8px !important; }
        .tes-pdf-2page-mode .tes-tp-questions-grid { display: grid !important; grid-template-columns: repeat(2, minmax(0, 1fr)) !important; gap: 8px !important; margin-bottom: 8px !important; }
        .tes-pdf-2page-mode .tes-teacher-question-container { padding: 9px 10px !important; box-shadow: none !important; border-radius: 7px !important; border: 1px solid #cbd5e1 !important; }
        .tes-pdf-2page-mode .tes-tp-q-header { margin-bottom: 6px !important; padding-bottom: 5px !important; gap: 6px !important; }
        .tes-pdf-2page-mode .tes-tp-q-num { width: 19px !important; height: 19px !important; font-size: 10px !important; line-height: 19px !important; }
        .tes-pdf-2page-mode .tes-tp-q-title { font-size: 11px !important; line-height: 1.32 !important; font-weight: 700 !important; }
        .tes-pdf-2page-mode .tes-tp-q-sub { display: none !important; }
        .tes-pdf-2page-mode .tes-tp-q-badge { font-size: 10px !important; padding: 2px 7px !important; line-height: 1.3 !important; }
        .tes-pdf-2page-mode .tes-tp-opt-table { font-size: 10px !important; line-height: 1.3 !important; }
        .tes-pdf-2page-mode .tes-tp-opt-table thead th,
        .tes-pdf-2page-mode .tes-tp-opt-table tbody td { padding: 3px 4px !important; }
        .tes-pdf-2page-mode .tes-tp-opt-name { max-width: 110px !important; }
        .tes-pdf-2page-mode .tes-tp-bar-pct { font-size: 9.5px !important; min-width: 28px !important; }
        .tes-pdf-2page-mode .tes-teacher-chart-wrapper { width: 86px !important; height: 86px !important; }

        @keyframes tesModalFadeIn {
            from { opacity: 0; transform: scale(0.96); }
            to { opacity: 1; transform: scale(1); }
        }
        .tes-student-click-name:hover span:first-child {
            color: #0369a1 !important;
        }
        .tes-student-click-name:hover span:last-child {
            background: #0284c7 !important;
            color: #ffffff !important;
        }
        .tes-survey-suggestion-item {
            padding: 10px 14px;
            cursor: pointer;
            border-bottom: 1px solid #f1f5f9;
            font-size: 13.5px;
            color: #1e293b;
            transition: background 0.15s;
        }
        .tes-survey-suggestion-item:hover {
            background-color: #f0f9ff;
            color: #0284c7;
        }
        .tes-survey-suggestion-item:last-child {
            border-bottom: none;
        }
        @media print {
            @page {
                size: A4 portrait;
                margin: 6mm;
            }
            #adminmenumain, #wpadminbar, #wpfooter, .tes-filter-card, .tes-no-print, #tes-student-survey-modal, .tes-rd-hero, .tes-rd-toast {
                display: none !important;
            }
            #wpcontent, #wpbody, #wpbody-content {
                margin: 0 !important;
                padding: 0 !important;
            }
            body.wp-admin {
                background: #fff !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            .tes-results-dashboard-wrap {
                margin: 0 !important;
                max-width: 100% !important;
                width: 100% !important;
            }
            #tes-admin-pdf-content, #tes-admin-pdf-content * {
                font-family: Arial, Helvetica, sans-serif !important;
                letter-spacing: 0 !important;
                word-spacing: normal !important;
                box-sizing: border-box !important;
            }
            #tes-admin-pdf-content .tes-tp-summary-card {
                padding: 10px 12px !important;
                margin: 0 0 8px 0 !important;
                box-shadow: none !important;
                border-radius: 7px !important;
                break-inside: avoid !important;
                page-break-inside: avoid !important;
            }
            #tes-admin-pdf-content .tes-tp-brand-header { margin-bottom: 8px !important; padding-bottom: 6px !important; }
            #tes-admin-pdf-content .tes-tp-brand-pill { font-size: 12px !important; padding: 4px 12px !important; }
            #tes-admin-pdf-content .tes-tp-brand-sub { font-size: 9.5px !important; margin-bottom: 3px !important; }
            #tes-admin-pdf-content .tes-tp-report-title { font-size: 14.5px !important; margin: 2px 0 !important; }
            #tes-admin-pdf-content .tes-tp-report-date { font-size: 10px !important; }
            #tes-admin-pdf-content .tes-tp-kpi-grid {
                display: grid !important;
                grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
                gap: 7px !important;
            }
            #tes-admin-pdf-content .tes-tp-kpi-box { padding: 7px 9px !important; }
            #tes-admin-pdf-content .tes-tp-kpi-label { font-size: 8.5px !important; margin-bottom: 3px !important; }
            #tes-admin-pdf-content .tes-tp-kpi-big { font-size: 19px !important; }
            #tes-admin-pdf-content .tes-tp-kpi-big span { font-size: 11px !important; }
            #tes-admin-pdf-content .tes-tp-rating-pill { font-size: 9.5px !important; padding: 2px 8px !important; margin-top: 3px !important; }
            #tes-admin-pdf-content .tes-tp-teacher-name { font-size: 11.5px !important; margin-bottom: 2px !important; }
            #tes-admin-pdf-content .tes-tp-teacher-meta { font-size: 9.5px !important; line-height: 1.3 !important; }
            #tes-admin-pdf-content .tes-tp-resp-num { font-size: 14.5px !important; margin-bottom: 2px !important; }
            #tes-admin-pdf-content .tes-tp-resp-num span { font-size: 10px !important; }
            #tes-admin-pdf-content .tes-teacher-pdf-section-header {
                margin: 7px 0 5px !important;
                padding-bottom: 3px !important;
                break-after: avoid !important;
                page-break-after: avoid !important;
            }
            #tes-admin-pdf-content .tes-teacher-pdf-section-header h2 { font-size: 11.5px !important; }
            #tes-admin-pdf-content .tes-tp-sec-badge { font-size: 9px !important; padding: 1px 6px !important; }
            #tes-admin-pdf-content .tes-tp-questions-grid {
                display: grid !important;
                grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
                gap: 6px !important;
                margin-bottom: 6px !important;
            }
            #tes-admin-pdf-content .tes-teacher-question-container {
                padding: 7px 8px !important;
                box-shadow: none !important;
                border-radius: 6px !important;
                border: 1px solid #cbd5e1 !important;
                break-inside: avoid !important;
                page-break-inside: avoid !important;
            }
            #tes-admin-pdf-content .tes-tp-q-header { margin-bottom: 4px !important; padding-bottom: 3px !important; gap: 5px !important; }
            #tes-admin-pdf-content .tes-tp-q-num { width: 17px !important; height: 17px !important; font-size: 9px !important; }
            #tes-admin-pdf-content .tes-tp-q-title { font-size: 9.8px !important; line-height: 1.25 !important; }
            #tes-admin-pdf-content .tes-tp-q-sub { display: none !important; }
            #tes-admin-pdf-content .tes-tp-q-badge { font-size: 9px !important; padding: 1px 6px !important; }
            #tes-admin-pdf-content .tes-tp-opt-table { font-size: 8.8px !important; }
            #tes-admin-pdf-content .tes-tp-opt-table thead th,
            #tes-admin-pdf-content .tes-tp-opt-table tbody td { padding: 2px 3px !important; }
            #tes-admin-pdf-content .tes-tp-opt-name { max-width: 96px !important; }
            #tes-admin-pdf-content .tes-tp-bar-pct { font-size: 8.3px !important; min-width: 24px !important; }
            #tes-admin-pdf-content .tes-teacher-chart-wrapper { width: 74px !important; height: 74px !important; }
            #tes-admin-print-area > div:not(#tes-admin-pdf-content) {
                display: none !important;
            }
        }
    </style>

    <script type="text/javascript">
    jQuery(document).ready(function($) {
        // --- Batch Wise View & 4-Phase Tab Logic ---
        var archiveNonce = <?php echo wp_json_encode(isset($archive_nonce) ? $archive_nonce : wp_create_nonce('tes_batch_archive_nonce')); ?>;
        var rdToastTimer = null;

        function showRdToast(msg, type) {
            var $t = $('#tes-rd-toast');
            if (!$t.length) return;
            $t.removeClass('success error').addClass(type || 'success').text(msg).addClass('show');
            if (rdToastTimer) clearTimeout(rdToastTimer);
            rdToastTimer = setTimeout(function() { $t.removeClass('show'); }, 3500);
        }

        function tesEscapeCsv(val) {
            return '"' + String(val === undefined || val === null ? '' : val).replace(/"/g, '""') + '"';
        }
        function tesDownloadCsv(rows, filename) {
            var lines = rows.map(function(row) {
                return row.map(tesEscapeCsv).join(',');
            });
            var blob = new Blob(["\uFEFF" + lines.join("\r\n")], { type: 'text/csv;charset=utf-8;' });
            var link = document.createElement('a');
            link.href = window.URL.createObjectURL(blob);
            link.download = filename;
            link.style.display = 'none';
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }
        function tesSafeFileName(name) {
            return String(name || 'export').replace(/[^a-zA-Z0-9_-]+/g, '_').replace(/^_+|_+$/g, '');
        }
        function tesBuildOverviewCsv(filterFn, filename) {
            var el = document.getElementById('tes-overview-export-data');
            if (!el) { showRdToast('No survey data available to export.', 'error'); return; }
            var data = [];
            try { data = JSON.parse(el.textContent || '[]'); } catch (e) { data = []; }
            if (typeof filterFn === 'function') { data = data.filter(filterFn); }
            if (!data.length) { showRdToast('No surveys found to export.', 'error'); return; }

            var rows = [[
                'Survey ID', 'Survey Title', 'Teacher', 'Department', 'Batch', 'Phase',
                'Class', 'Group', 'Survey Status', 'Batch State', 'Submissions', 'Average Score', 'Created Date'
            ]];
            data.forEach(function(r) {
                rows.push([
                    r.id, r.title, r.teacher, r.department, r.batch, r.phase,
                    r.class_name, r.group, r.status, r.batch_state, r.submissions, r.avg_score, r.created_at
                ]);
            });
            tesDownloadCsv(rows, filename);
            showRdToast('Exported ' + data.length + ' survey(s) to CSV.', 'success');
        }

        // Export All Filtered Surveys CSV (Hero Button & Table Button)
        $(document).on('click', '#tes-rd-export-all-csv, #tes-rd-export-table-csv', function() {
            tesBuildOverviewCsv(null, 'survey_results_all.csv');
        });

        // Export Visible Tab CSV (Active Batches or Archive)
        $(document).on('click', '#tes-rd-export-visible-csv', function() {
            var activeView = $('.tes-rd-seg-btn.active').data('view') || 'batch';
            if (activeView === 'archive') {
                tesBuildOverviewCsv(function(r) { return r.batch_state === 'Archived'; }, 'survey_results_archived_batches.csv');
            } else {
                tesBuildOverviewCsv(function(r) { return r.batch_state !== 'Archived'; }, 'survey_results_active_batches.csv');
            }
        });

        // Export Single Batch CSV
        $(document).on('click', '.tes-batch-csv-btn', function(e) {
            e.stopPropagation();
            var batchName = $(this).data('batch-name');
            if (!batchName) return;
            tesBuildOverviewCsv(
                function(r) { return r.batch === batchName; },
                'survey_results_' + tesSafeFileName(batchName) + '.csv'
            );
        });

        // Export Individual Survey Summary CSV (Question-by-Question)
        $(document).on('click', '#tes-rd-export-detail-summary-csv', function() {
            var el = document.getElementById('tes-detail-export-data');
            if (!el) { showRdToast('Summary data not found.', 'error'); return; }
            var info = {};
            try { info = JSON.parse(el.textContent || '{}'); } catch (e) { return; }

            var rows = [
                ['Survey Report Summary'],
                ['Survey Title', info.survey_title || ''],
                ['Teacher', info.teacher || ''],
                ['Department', info.department || ''],
                ['Class', info.class_name || ''],
                ['Phase', info.phase || ''],
                ['Group', info.group || 'All'],
                ['Overall Average Rating', info.overall_avg !== undefined ? info.overall_avg + ' / 5' : ''],
                ['Total Submissions', info.submissions || 0],
                ['Total Eligible Students', info.eligible || 0],
                [],
                ['#', 'Category', 'Question', 'Average Rating', 'Total Responses', 'Option Breakdown']
            ];
            (info.questions || []).forEach(function(q, i) {
                var breakdown = [];
                if (q.options) {
                    Object.keys(q.options).forEach(function(k) {
                        breakdown.push(k + ': ' + q.options[k]);
                    });
                }
                rows.push([
                    i + 1, q.type || '', q.title || q.text || '',
                    q.avg !== '' ? q.avg : 'N/A', q.total || 0, breakdown.join(' | ')
                ]);
            });
            tesDownloadCsv(rows, 'summary_' + tesSafeFileName(info.survey_title) + '.csv');
            showRdToast('Survey summary exported to CSV.', 'success');
        });

        // Export Individual Survey Student Responses CSV
        $(document).on('click', '#tes-rd-export-detail-students-csv', function() {
            var subEl = document.getElementById('tes-student-submissions-data');
            var infoEl = document.getElementById('tes-detail-export-data');
            if (!subEl) { showRdToast('Student submission data not found.', 'error'); return; }

            var subs = {};
            var info = {};
            try { subs = JSON.parse(subEl.textContent || '{}'); } catch (e) { return; }
            try { info = JSON.parse((infoEl && infoEl.textContent) || '{}'); } catch (e) {}

            var keys = Object.keys(subs);
            if (!keys.length) { showRdToast('No student responses to export.', 'error'); return; }

            // Gather ordered question headers from first submission
            var qHeaders = [];
            var first = subs[keys[0]];
            if (first && first.details) {
                first.details.forEach(function(d, idx) {
                    qHeaders.push('Q' + (idx + 1) + ': ' + (d.title || d.text || 'Question'));
                });
            }

            var header = ['Student Name', 'Roll', 'Class', 'Phase', 'Group', 'Batch', 'Submission Date', 'Average Score']
                .concat(qHeaders)
                .concat(['Comment / Remark']);
            var rows = [header];

            keys.forEach(function(k) {
                var s = subs[k];
                var row = [
                    s.student_name || '',
                    s.roll || '',
                    s.class || '',
                    s.phase || '',
                    s.group || '',
                    s.batch || '',
                    s.formatted_date || '',
                    s.avg !== undefined ? Number(s.avg).toFixed(2) : ''
                ];
                if (s.details && s.details.length) {
                    s.details.forEach(function(d) {
                        row.push(d.answer || '');
                    });
                } else {
                    qHeaders.forEach(function() { row.push(''); });
                }
                row.push(s.comment || '');
                rows.push(row);
            });

            tesDownloadCsv(rows, 'responses_' + tesSafeFileName(info.survey_title || 'survey') + '.csv');
            showRdToast('Exported ' + keys.length + ' student response(s) to CSV.', 'success');
        });

        function refreshRdArchiveCounts() {
            var activeCnt = $('#tes-rd-batch-view .tes-rd-batch-card').length;
            var archCnt = $('#tes-rd-archive-view .tes-rd-batch-card').length;
            $('#tes-rd-active-count').text(activeCnt);
            $('#tes-rd-archive-count').text(archCnt);
            $('#tes-rd-active-empty').toggle(activeCnt === 0);
            $('#tes-rd-archive-empty').toggle(archCnt === 0);
        }

        $('.tes-rd-seg-btn').on('click', function() {
            var view = $(this).data('view');
            $('.tes-rd-seg-btn').removeClass('active');
            $(this).addClass('active');
            $('#tes-rd-batch-view, #tes-rd-table-view, #tes-rd-archive-view').hide();
            if (view === 'batch') {
                $('#tes-rd-batch-view').show();
                $('#tes-rd-batch-controls').show();
            } else if (view === 'archive') {
                $('#tes-rd-archive-view').show();
                $('#tes-rd-batch-controls').show();
            } else {
                $('#tes-rd-table-view').show();
                $('#tes-rd-batch-controls').hide();
            }
            try { sessionStorage.setItem('tes_rd_view', view); } catch(e) {}
        });

        try {
            var savedRdView = sessionStorage.getItem('tes_rd_view');
            if (savedRdView === 'table' || savedRdView === 'archive') {
                $('.tes-rd-seg-btn[data-view="' + savedRdView + '"]').trigger('click');
            }
        } catch(e) {}

        // Manual Archive Batch Button
        $(document).on('click', '.tes-archive-batch-btn', function(e) {
            e.stopPropagation();
            var $btn = $(this);
            var batchName = $btn.data('batch-name');
            var $card = $btn.closest('.tes-rd-batch-card');
            if (!batchName) return;
            if (!confirm('Move batch "' + batchName + '" to the Archive section?\n\nYou can view all results in Archive and restore this batch anytime.')) return;

            $btn.prop('disabled', true).text('Archiving...');
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'tes_archive_batch',
                    nonce: archiveNonce,
                    batch_name: batchName
                },
                success: function(response) {
                    if (response.success) {
                        $card.slideUp(220, function() {
                            $card.addClass('is-archived').removeClass('is-open');
                            $card.find('.tes-rd-batch-body').hide();
                            $card.find('.tes-rd-batch-icon').addClass('is-archived').html('<span class="dashicons dashicons-archive"></span>');
                            $card.find('.tes-rd-p4-ready').remove();
                            $card.find('.tes-rd-batch-title h3').after('<span class="tes-rd-arch-badge">Archived &middot; ' + $('<div>').text(response.data.archived_at || '').html() + '</span>');
                            $btn.replaceWith('<button type="button" class="button button-small tes-restore-batch-btn" data-batch-name="' + $('<div>').text(batchName).html() + '" title="Restore batch back to Active">&#8634; Restore</button>');
                            $('#tes-rd-archive-view').append($card);
                            $card.show();
                            refreshRdArchiveCounts();
                        });
                        showRdToast(response.data.message || 'Batch moved to Archive.', 'success');
                    } else {
                        $btn.prop('disabled', false).html('<span class="dashicons dashicons-archive" style="font-size:14px; width:14px; height:14px; vertical-align:middle; margin-top:-2px;"></span> Archive');
                        showRdToast(response.data || 'Could not archive batch.', 'error');
                    }
                },
                error: function() {
                    $btn.prop('disabled', false).html('<span class="dashicons dashicons-archive" style="font-size:14px; width:14px; height:14px; vertical-align:middle; margin-top:-2px;"></span> Archive');
                    showRdToast('Server error while archiving batch.', 'error');
                }
            });
        });

        // Manual Restore Batch Button
        $(document).on('click', '.tes-restore-batch-btn', function(e) {
            e.stopPropagation();
            var $btn = $(this);
            var batchName = $btn.data('batch-name');
            var $card = $btn.closest('.tes-rd-batch-card');
            if (!batchName) return;
            if (!confirm('Restore batch "' + batchName + '" back to Active Batches?')) return;

            $btn.prop('disabled', true).text('Restoring...');
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'tes_restore_batch',
                    nonce: archiveNonce,
                    batch_name: batchName
                },
                success: function(response) {
                    if (response.success) {
                        $card.slideUp(220, function() {
                            $card.removeClass('is-archived is-open');
                            $card.find('.tes-rd-batch-body').hide();
                            $card.find('.tes-rd-batch-icon').removeClass('is-archived').html('<span class="dashicons dashicons-portfolio"></span>');
                            $card.find('.tes-rd-arch-badge').remove();
                            $btn.replaceWith('<button type="button" class="button button-small tes-archive-batch-btn" data-batch-name="' + $('<div>').text(batchName).html() + '" title="Move this batch to Archive manually"><span class="dashicons dashicons-archive" style="font-size:14px; width:14px; height:14px; vertical-align:middle; margin-top:-2px;"></span> Archive</button>');
                            $('#tes-rd-batch-view').append($card);
                            $card.show();
                            refreshRdArchiveCounts();
                        });
                        showRdToast(response.data.message || 'Batch restored to Active.', 'success');
                    } else {
                        $btn.prop('disabled', false).html('&#8634; Restore');
                        showRdToast(response.data || 'Could not restore batch.', 'error');
                    }
                },
                error: function() {
                    $btn.prop('disabled', false).html('&#8634; Restore');
                    showRdToast('Server error while restoring batch.', 'error');
                }
            });
        });

        $(document).on('click', '.tes-rd-batch-header', function() {
            var $card = $(this).closest('.tes-rd-batch-card');
            var isOpen = $card.hasClass('is-open');
            $card.toggleClass('is-open', !isOpen);
            $(this).attr('aria-expanded', !isOpen ? 'true' : 'false');
            $card.find('.tes-rd-batch-body').slideToggle(220);
            try {
                if (!isOpen) {
                    sessionStorage.setItem('tes_rd_open_batch', $card.data('batch-name'));
                } else if (sessionStorage.getItem('tes_rd_open_batch') === $card.data('batch-name')) {
                    sessionStorage.removeItem('tes_rd_open_batch');
                }
            } catch(e) {}
        });

        $(document).on('keydown', '.tes-rd-batch-header', function(e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                $(this).trigger('click');
            }
        });

        $('#tes-rd-expand-all').on('click', function() {
            $('.tes-rd-batch-card').addClass('is-open').find('.tes-rd-batch-header').attr('aria-expanded', 'true');
            $('.tes-rd-batch-body').slideDown(180);
        });
        $('#tes-rd-collapse-all').on('click', function() {
            $('.tes-rd-batch-card').removeClass('is-open').find('.tes-rd-batch-header').attr('aria-expanded', 'false');
            $('.tes-rd-batch-body').slideUp(180);
        });

        $(document).on('click', '.tes-rd-phase-tab', function() {
            var $tab = $(this);
            var targetPhase = $tab.data('phase-tab');
            var $card = $tab.closest('.tes-rd-batch-card');

            $card.find('.tes-rd-phase-tab').removeClass('active').attr('aria-selected', 'false');
            $tab.addClass('active').attr('aria-selected', 'true');

            $card.find('.tes-rd-phase-panel').hide();
            $card.find('.tes-rd-phase-panel[data-phase-panel="' + targetPhase + '"]').fadeIn(150);

            try {
                sessionStorage.setItem('tes_rd_open_batch', $card.data('batch-name'));
                sessionStorage.setItem('tes_rd_open_phase_' + $card.data('batch-name'), targetPhase);
            } catch(e) {}
        });

        var searchInput = $('#tes_survey_search_input');
        var suggestionsBox = $('#tes_survey_search_suggestions');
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
                    data: {
                        action: 'tes_survey_search_autocomplete',
                        term: term
                    },
                    success: function(response) {
                        suggestionsBox.empty();
                        if (response.success && response.data.length > 0) {
                            var html = '';
                            $.each(response.data, function(i, item) {
                                var escapedTitle = $('<div>').text(item.title).html();
                                var teacherInfo = item.teacher_name ? ' <span style="color:#64748b; font-size:0.9em;">(' + $('<div>').text(item.teacher_name).html() + ')</span>' : '';
                                html += '<div class="tes-survey-suggestion-item" data-id="' + item.id + '">' + escapedTitle + teacherInfo + '</div>';
                            });
                            suggestionsBox.html(html).show();
                        } else {
                            suggestionsBox.html('<div class="tes-survey-suggestion-item" style="cursor: default; color: #94a3b8;">No surveys found</div>').show();
                        }
                    }
                });
            }, 300);
        });

        $(document).on('click', '.tes-survey-suggestion-item', function() {
            var surveyId = $(this).data('id');
            if (!surveyId) return;
            window.location.href = '<?php echo admin_url('admin.php?page=tes-dashboard'); ?>&survey_id=' + surveyId;
        });

        $(document).on('click', function(e) {
            if (!$(e.target).closest('#tes_survey_search_input').length && !$(e.target).closest('#tes_survey_search_suggestions').length) {
                suggestionsBox.hide();
            }
        });

        // Dynamic Teacher -> Survey Filter (Without Clearing Selected Values on Load)
        var $teacherSelect = $('#tes_dashboard_teacher_filter');
        var $surveySelect = $('#tes_dashboard_survey_select');
        var $surveyOptions = $surveySelect.find('option');

        function filterSurveys() {
            var teacherId = $teacherSelect.val();
            
            if (!teacherId) {
                // Show all surveys if no teacher chosen
                $surveyOptions.show();
                $surveySelect.prop('disabled', false);
            } else {
                $surveySelect.prop('disabled', false);
                $surveyOptions.each(function() {
                    var $opt = $(this);
                    if ($opt.val() === '') {
                        $opt.show();
                        return;
                    }
                    if ($opt.data('teacher-id') == teacherId) {
                        $opt.show();
                    } else {
                        $opt.hide();
                    }
                });
                
                // If current selection is hidden, reset
                var currentVal = $surveySelect.val();
                if (currentVal && $surveySelect.find('option[value="' + currentVal + '"]').is(':hidden')) {
                    $surveySelect.val('');
                }
            }
        }

        $teacherSelect.on('change', filterSurveys);
        filterSurveys(); // Run on load to align with pre-selected teacher if any

        // --- Student Detailed Survey Modal Logic ---
        var studentSubmissions = {};
        try {
            studentSubmissions = JSON.parse($('#tes-student-submissions-data').html() || '{}');
        } catch(e) {
            console.error("Error parsing student submissions:", e);
        }

        $(document).on('click', '.tes-student-click-name', function(e) {
            e.preventDefault();
            var submissionKey = $(this).data('target');
            var data = studentSubmissions[submissionKey];
            if (!data) return;

            // Header title
            $('#tes-modal-student-name').text(data.student_name + (data.roll ? ' (Roll: ' + data.roll + ')' : ''));

            var html = '';

            // Top Stat Cards
            html += '<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px; margin-bottom: 20px;">';

            // Card 1: Score
            var scoreBadgeBg = data.avg >= 3.5 ? '#ecfdf5' : (data.avg >= 2.5 ? '#fef3c7' : '#fee2e2');
            var scoreBadgeColor = data.avg >= 3.5 ? '#047857' : (data.avg >= 2.5 ? '#b45309' : '#dc2626');
            html += '<div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px; text-align: center;">';
            html += '<div style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; letter-spacing: 0.5px;">Student Average Rating</div>';
            html += '<div style="font-size: 24px; font-weight: 800; color: #0284c7; margin: 4px 0;">' + Number(data.avg).toFixed(2) + ' <span style="font-size: 14px; font-weight: normal; color: #64748b;">/ 5</span></div>';
            html += '<span style="background: ' + scoreBadgeBg + '; color: ' + scoreBadgeColor + '; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 999px;">★ Average Score</span>';
            html += '</div>';

            // Card 2: Student Details
            html += '<div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px;">';
            html += '<div style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; letter-spacing: 0.5px;">Student Details</div>';
            html += '<div style="font-size: 15px; font-weight: 700; color: #0f172a; margin: 3px 0;">' + $('<div>').text(data.student_name).html() + '</div>';
            html += '<div style="font-size: 12px; color: #475569; line-height: 1.5;">';
            if (data.roll) html += '<div><strong>Roll:</strong> ' + $('<div>').text(data.roll).html() + '</div>';
            if (data.class) html += '<div><strong>Class:</strong> ' + $('<div>').text(data.class).html() + (data.phase ? ' | <strong>Phase:</strong> ' + $('<div>').text(data.phase).html() : '') + (data.group ? ' | <strong>Group:</strong> ' + $('<div>').text(data.group).html() : '') + '</div>';
            if (data.batch) html += '<div><strong>Batch:</strong> ' + $('<div>').text(data.batch).html() + '</div>';
            html += '</div></div>';

            // Card 3: Submission Date
            html += '<div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px; text-align: center;">';
            html += '<div style="font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; letter-spacing: 0.5px;">Submission Date</div>';
            html += '<div style="font-size: 14px; font-weight: 700; color: #0f172a; margin: 6px 0;">' + $('<div>').text(data.formatted_date).html() + '</div>';
            html += '<div style="font-size: 12px; color: #64748b;">Completed Evaluation</div>';
            html += '</div>';

            html += '</div>'; // End top cards

            // Question Responses Table
            html += '<div style="margin-top: 15px;">';
            html += '<h4 style="margin: 0 0 10px 0; font-size: 15px; font-weight: 700; color: #0f172a;">Detailed Survey Responses</h4>';
            html += '<table style="width: 100%; border-collapse: collapse; font-size: 13px; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden;">';
            html += '<thead><tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0;">';
            html += '<th style="padding: 10px 12px; text-align: left; width: 35px; color: #475569;">#</th>';
            html += '<th style="padding: 10px 12px; text-align: left; color: #475569;">Question</th>';
            html += '<th style="padding: 10px 12px; text-align: left; color: #475569; width: 110px;">Category</th>';
            html += '<th style="padding: 10px 12px; text-align: left; color: #475569; width: 170px;">Selected Answer</th>';
            html += '<th style="padding: 10px 12px; text-align: center; color: #475569; width: 70px;">Rating</th>';
            html += '</tr></thead><tbody>';

            if (data.details && data.details.length > 0) {
                $.each(data.details, function(idx, item) {
                    html += '<tr style="border-bottom: 1px solid #f1f5f9;">';
                    html += '<td style="padding: 10px 12px; color: #64748b; font-weight: 600;">' + (idx + 1) + '</td>';
                    html += '<td style="padding: 10px 12px; color: #0f172a;">';
                    html += '<div style="font-weight: 600;">' + $('<div>').text(item.title).html() + '</div>';
                    if (item.text && item.text !== item.title) {
                        html += '<div style="font-size: 12px; color: #64748b; font-style: italic; margin-top: 2px;">' + $('<div>').text(item.text).html() + '</div>';
                    }
                    html += '</td>';
                    html += '<td style="padding: 10px 12px;">';
                    html += '<span style="background: #f1f5f9; color: #475569; font-size: 11px; padding: 2px 7px; border-radius: 4px; font-weight: 500; border: 1px solid #e2e8f0;">' + $('<div>').text(item.type).html() + '</span>';
                    html += '</td>';
                    html += '<td style="padding: 10px 12px;">';
                    if (item.answer) {
                        html += '<span style="background: #e0f2fe; color: #0369a1; font-weight: 600; font-size: 12px; padding: 3px 9px; border-radius: 6px; display: inline-block;">' + $('<div>').text(item.answer).html() + '</span>';
                    } else {
                        html += '<span style="color: #94a3b8; font-style: italic;">No answer</span>';
                    }
                    html += '</td>';
                    html += '<td style="padding: 10px 12px; text-align: center; font-weight: 700; color: #0284c7;">';
                    html += item.score ? item.score + ' / 5' : '-';
                    html += '</td>';
                    html += '</tr>';
                });
            }

            html += '</tbody></table></div>';

            // Student Comment / Remark
            if (data.comment) {
                html += '<div style="margin-top: 18px; padding: 14px 18px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; border-left: 4px solid #0284c7;">';
                html += '<strong style="display: block; font-size: 13px; color: #0f172a; margin-bottom: 4px;">Student Feedback / Remark:</strong>';
                html += '<div style="font-size: 13.5px; color: #334155; line-height: 1.5;">' + $('<div>').text(data.comment).html().replace(/\n/g, '<br>') + '</div>';
                html += '</div>';
            }

            $('#tes-modal-body').html(html);
            $('#tes-student-survey-modal').css('display', 'flex').hide().fadeIn(150);
            $('body').css('overflow', 'hidden');
        });

        // Close Modal
        function closeStudentModal() {
            $('#tes-student-survey-modal').fadeOut(150, function() {
                $('body').css('overflow', '');
            });
        }

        $(document).on('click', '.tes-close-modal-btn', closeStudentModal);

        $(document).on('click', '#tes-student-survey-modal', function(e) {
            if ($(e.target).is('#tes-student-survey-modal')) {
                closeStudentModal();
            }
        });

        $(document).on('keydown', function(e) {
            if (e.key === 'Escape' && $('#tes-student-survey-modal').is(':visible')) {
                closeStudentModal();
            }
        });

        // Print Student Survey Modal
        $(document).on('click', '#tes-print-student-modal', function() {
            var printContent = document.getElementById('tes-modal-body').innerHTML;
            var studentName = $('#tes-modal-student-name').text();
            var surveyTitle = $('#tes-modal-survey-title').text();
            var printWin = window.open('', '', 'width=850,height=650');
            printWin.document.write('<html><head><title>' + studentName + ' - Survey Evaluation</title>');
            printWin.document.write('<style>body{font-family:sans-serif;padding:25px;color:#1e293b;}table{width:100%;border-collapse:collapse;margin-top:10px;}th,td{border:1px solid #e2e8f0;padding:8px 10px;text-align:left;}th{background:#f8fafc;}@media print{button{display:none;}}</style>');
            printWin.document.write('</head><body>');
            printWin.document.write('<h2 style="margin:0 0 4px 0;color:#0f172a;">' + studentName + '</h2>');
            printWin.document.write('<p style="color:#64748b;margin:0 0 20px 0;font-size:14px;">Survey: <strong>' + surveyTitle + '</strong></p>');
            printWin.document.write(printContent);
            printWin.document.write('</body></html>');
            printWin.document.close();
            printWin.focus();
            setTimeout(function() {
                printWin.print();
                printWin.close();
            }, 300);
        });
    });
    </script>
<?php
}
