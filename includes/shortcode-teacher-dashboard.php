<?php
if (!defined('ABSPATH')) exit;

/**
 * Cookie Helper Functions for Teacher Authentication
 */
function tes_get_teacher_login_id() {
    if (empty($_COOKIE['tes_teacher_id']) || !is_string($_COOKIE['tes_teacher_id'])) {
        return 0;
    }

    $raw = sanitize_text_field(wp_unslash($_COOKIE['tes_teacher_id']));
    if (strpos($raw, '.') !== false) {
        $parts = explode('.', $raw, 2);
        if (count($parts) === 2 && ctype_digit($parts[0])) {
            $id = absint($parts[0]);
            $expected = hash_hmac('sha256', (string) $id, wp_salt('auth'));
            if (hash_equals($expected, $parts[1])) {
                return $id;
            }
        }
        return 0;
    }

    return ctype_digit($raw) ? absint($raw) : 0;
}

function tes_set_teacher_login_cookie($teacher_id) {
    $id = absint($teacher_id);
    $signature = hash_hmac('sha256', (string) $id, wp_salt('auth'));
    $value = $id . '.' . $signature;
    setcookie('tes_teacher_id', $value, time() + 86400, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true);
    $_COOKIE['tes_teacher_id'] = $value;
}

function tes_clear_teacher_login_cookie() {
    setcookie('tes_teacher_id', '', time() - 3600, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true);
    unset($_COOKIE['tes_teacher_id']);
}

/**
 * Handle Teacher Authentication
 */
function tes_handle_teacher_auth() {
    if (is_admin()) return;

    // Login
    if (isset($_POST['tes_teacher_login'])) {
        if (!isset($_POST['tes_teacher_login_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['tes_teacher_login_nonce'])), 'tes_teacher_login_action')) {
            wp_die('Security check failed. Please refresh the page and try again.');
        }

        if (empty($_POST['username']) || empty($_POST['password'])) {
            wp_safe_redirect(add_query_arg('tes_login_error', '1'));
            exit;
        }

        global $wpdb;
        $username = sanitize_text_field(wp_unslash($_POST['username']));
        $password = wp_unslash($_POST['password']);
        
        $teacher = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}tes_teachers WHERE username = %s", $username));

        if ($teacher && (wp_check_password($password, $teacher->password) || $password === $teacher->password)) {
            tes_set_teacher_login_cookie($teacher->id);
            wp_safe_redirect(remove_query_arg(['tes_login_error', 'tes_teacher_action']));
            exit;
        } else {
            wp_safe_redirect(add_query_arg('tes_login_error', '1'));
            exit;
        }
    }

    // Logout
    if (isset($_REQUEST['tes_teacher_action']) && $_REQUEST['tes_teacher_action'] === 'logout') {
        tes_clear_teacher_login_cookie();
        wp_safe_redirect(remove_query_arg(['tes_teacher_action', '_wpnonce', 'survey_id', 's']));
        exit;
    }
}
add_action('init', 'tes_handle_teacher_auth');

/**
 * Teacher Dashboard Shortcode [teacher_dashboard] and [teacher_login]
 */
function tes_teacher_dashboard_shortcode() {
    global $wpdb;

    $teacher_id = tes_get_teacher_login_id();
    $current_teacher = null;
    
    if ($teacher_id) {
        $current_teacher = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}tes_teachers WHERE id = %d", $teacher_id));
        if (!$current_teacher) {
            $teacher_id = 0;
            tes_clear_teacher_login_cookie();
        }
    }

    ob_start();

    // --- Login Form ---
    if (!$teacher_id) {
        $error = isset($_GET['tes_login_error']);
        ?>
        <div class="tes-login-wrapper" style="max-width: 420px; margin: 40px auto; padding: 35px; background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.08); font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
            <div style="text-align: center; margin-bottom: 25px;">
                <div style="width: 50px; height: 50px; background: #0284c7; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; color: #fff; font-size: 24px; margin-bottom: 10px;">&#128104;&#8205;&#127979;</div>
                <h2 style="margin: 0; color: #0f172a; font-size: 22px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">Teacher Login</h2>
                <p style="margin: 5px 0 0; color: #64748b; font-size: 14px;">Sign in to view your evaluation results</p>
            </div>
            
            <?php if ($error): ?>
                <div style="background: #fff5f5; color: #c53030; padding: 12px; border-radius: 6px; margin-bottom: 20px; text-align: center; border: 1px solid #feb2b2; font-size: 14px;">
                    Invalid username or password. Please try again.
                </div>
            <?php endif; ?>

            <form method="post">
                <?php wp_nonce_field('tes_teacher_login_action', 'tes_teacher_login_nonce'); ?>
                <div style="margin-bottom: 20px;">
                    <label for="tes_teacher_username" style="display: block; margin-bottom: 8px; font-weight: 600; color: #334155; font-size: 14px;">Username</label>
                    <input type="text" name="username" id="tes_teacher_username" required placeholder="Enter your username" style="width: 100%; padding: 11px 12px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-size: 14px; transition: border-color 0.2s;" autocomplete="username">
                </div>
                <div style="margin-bottom: 25px;">
                    <label for="tes_teacher_password" style="display: block; margin-bottom: 8px; font-weight: 600; color: #334155; font-size: 14px;">Password</label>
                    <div style="position: relative;">
                        <input type="password" name="password" id="tes_teacher_password" required placeholder="Enter your password" style="width: 100%; padding: 11px 42px 11px 12px; border: 1px solid #cbd5e1; border-radius: 6px; box-sizing: border-box; font-size: 14px; transition: border-color 0.2s;" autocomplete="current-password">
                        <span id="tes-toggle-teacher-pass" style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); cursor: pointer; color: #64748b; user-select: none; font-size: 18px;" title="Show/Hide Password">&#128065;</span>
                    </div>
                </div>
                <button type="submit" name="tes_teacher_login" value="1" style="width: 100%; padding: 12px; background: #0284c7; color: white; border: none; border-radius: 6px; font-size: 15px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px; cursor: pointer; transition: background 0.15s;">Login</button>
            </form>
            <div style="text-align: center; margin-top: 20px; color: #94a3b8; font-size: 12px;">Developed by IT Department (Rangpur Group)-2026</div>
        </div>
        <script>
        (function() {
            var togglePassword = document.getElementById('tes-toggle-teacher-pass');
            var password = document.getElementById('tes_teacher_password');
            if (togglePassword && password) {
                togglePassword.addEventListener('click', function () {
                    var type = password.getAttribute('type') === 'password' ? 'text' : 'password';
                    password.setAttribute('type', type);
                    this.innerHTML = type === 'password' ? '&#128065;' : '&#128584;';
                });
            }
        })();
        </script>
        <?php
        return ob_get_clean();
    }

    // --- Role redirection if an advisor logs in here ---
    if (isset($current_teacher->role) && $current_teacher->role === 'advisor') {
        if (function_exists('tes_render_advisor_dashboard_content')) {
            $logout_url = add_query_arg('tes_teacher_action', 'logout');
            tes_render_advisor_dashboard_content($current_teacher, $logout_url);
            return ob_get_clean();
        }
    }

    $surveys_table     = $wpdb->prefix . 'tes_surveys';
    $questions_table   = $wpdb->prefix . 'tes_questions';
    $submissions_table = $wpdb->prefix . 'tes_submissions';

    // Handle Search
    $search_term = isset($_REQUEST['s']) ? sanitize_text_field(wp_unslash($_REQUEST['s'])) : '';

    // Get surveys for this teacher only
    $query = "SELECT * FROM $surveys_table WHERE teacher_id = %d";
    $query_args = [$teacher_id];

    if (!empty($search_term)) {
        $query .= " AND title LIKE %s";
        $query_args[] = '%' . $wpdb->esc_like($search_term) . '%';
    }
    $query .= " ORDER BY id DESC";
    $surveys = $wpdb->get_results($wpdb->prepare($query, ...$query_args));

    $selected_survey = isset($_REQUEST['survey_id']) ? intval($_REQUEST['survey_id']) : 0;
    
    // Verify survey belongs to this teacher
    if ($selected_survey) {
        $check_ownership = $wpdb->get_var($wpdb->prepare("SELECT id FROM $surveys_table WHERE id = %d AND teacher_id = %d", $selected_survey, $teacher_id));
        if (!$check_ownership) {
            $selected_survey = 0;
        }
    }
    ?>

    <div class="tes-dashboard-container" style="max-width: 1100px; margin: 25px auto; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
        
        <!-- Header Bar -->
        <div style="display: flex; justify-content: space-between; align-items: center; background: #ffffff; padding: 20px 24px; border-radius: 12px; margin-bottom: 25px; border: 1px solid #e2e8f0; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
            <div>
                <h2 style="margin: 0; font-size: 22px; font-weight: 700; color: #0f172a; display: flex; align-items: center; gap: 8px;">
                    <span style="font-size: 24px;">&#128104;&#8205;&#127979;</span> Teacher Portal: <?php echo esc_html($current_teacher->name); ?>
                </h2>
                <div style="color: #64748b; font-size: 13.5px; margin-top: 5px; display: flex; flex-wrap: wrap; gap: 10px; align-items: center;">
                    <?php if (!empty($current_teacher->department)): ?>
                        <span><strong>Dept:</strong> <?php echo esc_html($current_teacher->department); ?></span>
                    <?php endif; ?>
                    <?php if (!empty($current_teacher->class_name)): ?>
                        <span style="background: #f1f5f9; padding: 2px 8px; border-radius: 4px; border: 1px solid #e2e8f0;"><strong>Class:</strong> <?php echo esc_html($current_teacher->class_name); ?></span>
                    <?php endif; ?>
                    <?php if (!empty($current_teacher->phase)): ?>
                        <span style="background: #f1f5f9; padding: 2px 8px; border-radius: 4px; border: 1px solid #e2e8f0;"><strong>Phase:</strong> <?php echo esc_html($current_teacher->phase); ?></span>
                    <?php endif; ?>
                    <?php if (!empty($current_teacher->group)): ?>
                        <span style="background: #f1f5f9; padding: 2px 8px; border-radius: 4px; border: 1px solid #e2e8f0;"><strong>Group:</strong> <?php echo esc_html($current_teacher->group); ?></span>
                    <?php endif; ?>
                    <?php if (!empty($current_teacher->teacher_id_number)): ?>
                        <span style="color: #94a3b8;">ID: <?php echo esc_html($current_teacher->teacher_id_number); ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <a href="<?php echo esc_url(add_query_arg('tes_teacher_action', 'logout')); ?>" style="background: #ef4444; color: #fff; text-decoration: none; font-weight: 600; padding: 8px 16px; border-radius: 6px; font-size: 13.5px; transition: background 0.15s;" onmouseover="this.style.background='#dc2626'" onmouseout="this.style.background='#ef4444'">Logout</a>
        </div>

        <!-- Filter & Search Toolbar (Unified, Simple, Modern - No Change Option) -->
        <div class="tes-filter-card" style="background: #ffffff; padding: 18px 22px; border: 1px solid #e2e8f0; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.04); margin-bottom: 25px;">
            <form method="get" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: center;">
                
                <!-- Search Input with Autocomplete -->
                <div style="position: relative; flex: 1; min-width: 240px; max-width: 360px;">
                    <input type="text" name="s" id="tes_teacher_search_input" value="<?php echo esc_attr($search_term); ?>" placeholder="Search survey title..." style="width: 100%; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13.5px; box-sizing: border-box;" autocomplete="off">
                    <div id="tes_teacher_search_suggestions" style="display:none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid #cbd5e1; border-radius: 6px; z-index: 1000; max-height: 280px; overflow-y: auto; box-shadow: 0 4px 15px rgba(0,0,0,0.1);"></div>
                </div>

                <!-- Select Survey Dropdown (No Change Option) -->
                <div style="min-width: 260px; flex: 1;">
                    <select name="survey_id" id="tes_teacher_survey_select" required style="width: 100%; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13.5px; box-sizing: border-box; background: #fff;">
                        <option value="">Select Survey</option>
                        <?php foreach ($surveys as $s): ?>
                            <option value="<?php echo esc_attr($s->id); ?>" <?php selected($selected_survey, $s->id); ?>>
                                <?php echo esc_html($s->title); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Action Buttons -->
                <div style="display: flex; gap: 8px;">
                    <button type="submit" class="button button-primary" style="padding: 8px 18px; font-size: 13.5px; font-weight: 600; border-radius: 6px; background: #0284c7; border: none; cursor: pointer; color: #fff; display: inline-flex; align-items: center; gap: 6px; transition: background 0.15s;">
                        View Results
                    </button>
                    <?php if (!empty($search_term) || !empty($selected_survey)): ?>
                        <a href="<?php echo esc_url(remove_query_arg(['s', 'survey_id'])); ?>" class="button" style="padding: 8px 14px; font-size: 13.5px; border-radius: 6px; background: #f1f5f9; border: 1px solid #cbd5e1; color: #475569; text-decoration: none; display: inline-flex; align-items: center;">
                            Reset
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <?php if (!$selected_survey): ?>
            
            <!-- All Surveys List Table for this Teacher -->
            <div class="tes-card" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.04); overflow: hidden;">
                <div style="display: flex; justify-content: space-between; align-items: center; padding: 18px 22px; border-bottom: 1px solid #f1f5f9; background: #f8fafc;">
                    <div>
                        <h3 style="margin: 0; font-size: 17px; font-weight: 700; color: #0f172a;">My Assigned Evaluation Surveys</h3>
                        <p style="margin: 3px 0 0; font-size: 13px; color: #64748b;">Overview of surveys assigned to your profile</p>
                    </div>
                    <span style="background: #e2e8f0; color: #334155; font-size: 12px; font-weight: 600; padding: 4px 10px; border-radius: 999px;">
                        <?php echo count($surveys); ?> Surveys
                    </span>
                </div>

                <div style="overflow-x: auto;">
                    <table class="tes-table" style="width: 100%; border-collapse: collapse; font-size: 13.5px; text-align: left;">
                        <thead>
                            <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                                <th style="padding: 12px 16px; color: #475569; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px;">Survey Title</th>
                                <th style="padding: 12px 16px; color: #475569; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px;">Department</th>
                                <th style="padding: 12px 16px; color: #475569; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px;">Class</th>
                                <th style="padding: 12px 16px; color: #475569; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px;">Phase</th>
                                <th style="padding: 12px 16px; color: #475569; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px;">Group</th>
                                <th style="padding: 12px 16px; color: #475569; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px; text-align: center;">Status</th>
                                <th style="padding: 12px 16px; color: #475569; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px; text-align: center;">Submissions</th>
                                <th style="padding: 12px 16px; color: #475569; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px; text-align: center;">Average Score</th>
                                <th style="padding: 12px 16px; color: #475569; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px; text-align: right;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($surveys): foreach ($surveys as $survey): 
                                // Calculate Score for this survey
                                $survey_questions = $wpdb->get_results($wpdb->prepare("SELECT * FROM $questions_table WHERE survey_id = %d", $survey->id));
                                
                                $fixed_q = new stdClass();
                                $fixed_q->id = 'fixed_implicit_role_model';
                                $fixed_q->survey_id = $survey->id;
                                $fixed_q->question_type = 'Implicit Issues';
                                $fixed_q->question_text = 'How well does the teacher model the core values through how he/she behaves with students and with other staff persons?';
                                $fixed_q->sub_question_title = 'I follow the teacher as my role model ';
                                $fixed_q->options = 'Too much extent,All Most,Yes  ';
                                if (!$survey_questions) $survey_questions = [];
                                $survey_questions[] = $fixed_q;

                                $survey_submissions = $wpdb->get_results($wpdb->prepare("SELECT answers FROM $submissions_table WHERE survey_id = %d", $survey->id));
                                $sub_count = count($survey_submissions);

                                $total_score_sum = 0;
                                $total_score_count = 0;

                                $score_map = [
                                    'Never'             => 1,
                                    'Once in a while'   => 2,
                                    'Sometimes'         => 3,
                                    'Most of the times' => 4,
                                    'Almost always'     => 5
                                ];
                                
                                if ($survey_questions && $survey_submissions) {
                                    $questions_map = [];
                                    foreach ($survey_questions as $q) $questions_map[$q->id] = $q;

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
                                                $total_score_sum += $value;
                                                $total_score_count++;
                                            }
                                        }
                                    }
                                }
                                
                                $avg_score = $total_score_count > 0 ? $total_score_sum / $total_score_count : 0;
                            ?>
                                <tr style="border-bottom: 1px solid #f1f5f9; transition: background 0.15s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='transparent'">
                                    <td style="padding: 14px 16px;">
                                        <div style="font-weight: 600; color: #0f172a; font-size: 14px;">
                                            <?php echo esc_html($survey->title); ?>
                                        </div>
                                        <?php if (!empty($survey->created_at)): ?>
                                            <div style="font-size: 12px; color: #94a3b8; margin-top: 2px;">
                                                <?php echo esc_html(date('F j, Y', strtotime($survey->created_at))); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 14px 16px; color: #475569;">
                                        <?php echo esc_html($current_teacher->department ?: 'N/A'); ?>
                                    </td>
                                    <td style="padding: 14px 16px;">
                                        <span style="background: #f1f5f9; color: #475569; font-size: 12px; font-weight: 500; padding: 3px 8px; border-radius: 4px; border: 1px solid #e2e8f0;">
                                            <?php echo esc_html($current_teacher->class_name ?: 'N/A'); ?>
                                        </span>
                                    </td>
                                    <td style="padding: 14px 16px;">
                                        <span style="background: #f1f5f9; color: #475569; font-size: 12px; font-weight: 500; padding: 3px 8px; border-radius: 4px; border: 1px solid #e2e8f0;">
                                            <?php echo esc_html($current_teacher->phase ?: 'N/A'); ?>
                                        </span>
                                    </td>
                                    <td style="padding: 14px 16px;">
                                        <?php 
                                        $s_grp = !empty($survey->group) ? $survey->group : (!empty($current_teacher->group) ? $current_teacher->group : '');
                                        if (!empty($s_grp) && strcasecmp($s_grp, 'all') !== 0): ?>
                                            <span style="background: #e0f2fe; color: #0369a1; font-size: 12px; font-weight: 600; padding: 3px 8px; border-radius: 4px; border: 1px solid #bae6fd;">
                                                Group <?php echo esc_html($s_grp); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="color: #94a3b8; font-size: 12px;">All</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 14px 16px; text-align: center;">
                                        <?php if (!empty($survey->status) && $survey->status === 'paused'): ?>
                                            <span style="display:inline-flex; align-items:center; gap:4px; background:#fef3c7; color:#92400e; font-size:11px; font-weight:600; padding:2px 7px; border-radius:4px; border:1px solid #fde68a;">
                                                <span style="display:inline-block; width:6px; height:6px; border-radius:50%; background:#f59e0b;"></span> Paused
                                            </span>
                                        <?php else: ?>
                                            <span style="display:inline-flex; align-items:center; gap:4px; background:#dcfce7; color:#15803d; font-size:11px; font-weight:600; padding:2px 7px; border-radius:4px; border:1px solid #86efac;">
                                                <span style="display:inline-block; width:6px; height:6px; border-radius:50%; background:#22c55e;"></span> Active
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 14px 16px; text-align: center; font-weight: 700; color: #0f172a;">
                                        <?php echo intval($sub_count); ?>
                                    </td>
                                    <td style="padding: 14px 16px; text-align: center;">
                                        <?php if ($total_score_count > 0): 
                                            $badge_bg = $avg_score >= 3.5 ? '#ecfdf5' : ($avg_score >= 2.5 ? '#fef3c7' : '#fee2e2');
                                            $badge_color = $avg_score >= 3.5 ? '#047857' : ($avg_score >= 2.5 ? '#b45309' : '#dc2626');
                                        ?>
                                            <span style="background: <?php echo $badge_bg; ?>; color: <?php echo $badge_color; ?>; font-weight: 700; font-size: 13px; padding: 4px 10px; border-radius: 999px; display: inline-flex; align-items: center; gap: 4px;">
                                                ★ <?php echo number_format($avg_score, 2); ?> <span style="font-weight: normal; font-size: 11px; opacity: 0.85;">/ 5</span>
                                            </span>
                                        <?php else: ?>
                                            <span style="background: #f1f5f9; color: #94a3b8; font-size: 12px; padding: 4px 10px; border-radius: 999px; display: inline-block;">
                                                No Data
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 14px 16px; text-align: right;">
                                        <a href="<?php echo esc_url(add_query_arg('survey_id', $survey->id)); ?>" class="button" style="text-decoration: none; background: #0284c7; color: #fff; padding: 6px 14px; border-radius: 6px; font-weight: 600; font-size: 13px; border: none; display: inline-flex; align-items: center; gap: 4px; transition: background 0.15s;" onmouseover="this.style.background='#0369a1'" onmouseout="this.style.background='#0284c7'">
                                            View Results &rarr;
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; else: ?>
                                <tr>
                                    <td colspan="9" style="padding: 30px; text-align: center; color: #64748b;">
                                        <div style="font-size: 16px; font-weight: 600; color: #1e293b; margin-bottom: 4px;">No surveys found</div>
                                        <div>No evaluation surveys match your search or are assigned to your profile.</div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        <?php else: 
            // --- Survey Results View ---
            $survey_details = $wpdb->get_row($wpdb->prepare(
                "SELECT s.title, s.`group` as survey_group, t.name, t.department, t.class_name, t.phase, t.teacher_id_number, t.`group` as teacher_group 
                 FROM $surveys_table s 
                 LEFT JOIN {$wpdb->prefix}tes_teachers t ON s.teacher_id = t.id 
                 WHERE s.id = %d", 
                $selected_survey
            ));
        ?>
            <!-- Results View Actions Bar -->
            <div style="margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                <a href="<?php echo esc_url(remove_query_arg('survey_id')); ?>" class="button" style="text-decoration: none; background: #f8fafc; color: #334155; padding: 8px 16px; border-radius: 6px; border: 1px solid #cbd5e1; font-size: 13.5px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px;">
                    &larr; Back to My Surveys
                </a>
                <button id="tes-teacher-download-pdf" class="button" style="background: #0284c7; color: #fff; border: none; padding: 8px 18px; border-radius: 6px; cursor: pointer; font-size: 13.5px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px;">
                    &#128196; Download PDF Report
                </button>
            </div>

            <!-- PDF Capture Wrapper Container -->
            <div id="tes-teacher-pdf-content" style="padding: 5px; background: transparent; box-sizing: border-box;">

                <?php
                // Fetch questions & submissions
                $all_questions = $wpdb->get_results($wpdb->prepare("SELECT * FROM $questions_table WHERE survey_id = %d", $selected_survey));

                // Add fixed role model question
                $fixed_question = new stdClass();
                $fixed_question->id = 'fixed_implicit_role_model';
                $fixed_question->survey_id = $selected_survey;
                $fixed_question->question_type = 'Implicit Issues';
                $fixed_question->question_text = 'How well does the teacher model the core values through how he/she behaves with students and with other staff persons?';
                $fixed_question->sub_question_title = 'I follow the teacher as my role model ';
                $fixed_question->options = 'Too much extent,All Most,Yes  ';
                if (!$all_questions) $all_questions = [];
                $all_questions[] = $fixed_question;

                $submissions = $wpdb->get_results($wpdb->prepare(
                    "SELECT s.answers, s.student_name, s.comment, s.submission_date 
                     FROM $submissions_table s 
                     WHERE s.survey_id = %d",
                    $selected_survey
                ));

                if (!$all_questions || !$submissions): ?>
                    <div style="padding: 30px; background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; text-align: center; color: #64748b;">
                        <div style="font-size: 18px; font-weight: 600; color: #1e293b; margin-bottom: 6px;">No Submissions Recorded</div>
                        <p style="margin: 0;">No student evaluation submissions have been recorded for this survey yet.</p>
                    </div>
                <?php else:
                    // Process submissions
                    $questions_by_id = [];
                    foreach ($all_questions as $q) $questions_by_id[$q->id] = $q;

                    $answer_counts = [];
                    $averages = [];
                    $student_averages = [];
                    $total_sum = 0;
                    $total_count = 0;

                    $score_map = [
                        'Never'             => 1,
                        'Once in a while'   => 2,
                        'Sometimes'         => 3,
                        'Most of the times' => 4,
                        'Almost always'     => 5
                    ];

                    foreach ($submissions as $sub) {
                        $answers = maybe_unserialize($sub->answers);
                        if (!is_array($answers)) continue;

                        $student_sum = 0;
                        $student_count = 0;

                        foreach ($answers as $q_id => $answer) {
                            if (!isset($questions_by_id[$q_id])) continue;
                            if (!isset($answer_counts[$q_id])) $answer_counts[$q_id] = [];
                            if (!isset($answer_counts[$q_id][$answer])) $answer_counts[$q_id][$answer] = 0;
                            $answer_counts[$q_id][$answer]++;

                            if ((string) $q_id === 'fixed_implicit_role_model') continue;

                            $value = 0;
                            if (isset($score_map[$answer])) {
                                $value = $score_map[$answer];
                            } else {
                                $current_question = $questions_by_id[$q_id];
                                $q_options = array_map('trim', explode(',', $current_question->options));
                                $num_options = count($q_options);
                                $index = array_search($answer, $q_options);
                                if ($index !== false && $num_options > 0) {
                                    $value = (($num_options - $index) / $num_options) * 5;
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
                        if ($student_count > 0 && !empty($sub->student_name)) {
                            $student_averages[$sub->student_name] = [
                                'avg' => $student_sum / $student_count,
                                'date' => $sub->submission_date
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

                    <!-- Executive Summary / KPI Cards (.tes-teacher-pdf-top-section) -->
                    <div class="tes-teacher-pdf-top-section tes-tp-summary-card">
                        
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
                                    <?php echo $overall_avg !== null ? number_format($overall_avg, 2) : '0.00'; ?>
                                    <span>/ 5.0</span>
                                </div>
                                <?php
                                $safe_avg = $overall_avg !== null ? $overall_avg : 0;
                                $rating_label = $safe_avg >= 4.5 ? 'Excellent' : ($safe_avg >= 3.5 ? 'Good' : ($safe_avg >= 2.5 ? 'Average' : 'Needs Improvement'));
                                $badge_bg = $safe_avg >= 3.5 ? '#ecfdf5' : ($safe_avg >= 2.5 ? '#fef3c7' : '#fee2e2');
                                $badge_color = $safe_avg >= 3.5 ? '#047857' : ($safe_avg >= 2.5 ? '#b45309' : '#dc2626');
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

                    <!-- Questions Grouped by Type -->
                    <?php
                    $grouped_questions = [];
                    foreach ($all_questions as $q) {
                        $type = isset($q->question_type) ? $q->question_type : 'General';
                        $grouped_questions[$type][] = $q;
                    }
                    $type_order = ['Explicit Issues', 'Implicit Issues'];
                    foreach (array_keys($grouped_questions) as $type) {
                        if (!in_array($type, $type_order)) $type_order[] = $type;
                    }

                    // Flatten count to place a clean single mid-report page break for 2-page PDF
                    $total_q_all = count($all_questions);
                    // Put slightly fewer questions on page 1 because Executive Summary sits on page 1
                    $page1_max_q = max(2, (int) floor(($total_q_all - 1) / 2));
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
                            $needs_break_after = ($global_q_idx === $page1_max_q);
                        ?>
                            <div class="tes-teacher-question-container <?php echo $needs_break_after ? 'tes-pdf-mid-break' : ''; ?>" data-q-index="<?php echo intval($global_q_idx); ?>">
                                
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

                                <!-- Body: Table + Pie Chart -->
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
                                        <canvas id="teacher-chart-<?php echo esc_attr($q->id); ?>" width="120" height="120"></canvas>
                                    </div>
                                </div>

                                <script>
                                (function() {
                                    function renderTesChart_<?php echo esc_js(preg_replace('/[^a-zA-Z0-9_]/', '_', $q->id)); ?>() {
                                        if (typeof Chart === 'undefined') return;
                                        var canvasEl = document.getElementById('teacher-chart-<?php echo esc_js($q->id); ?>');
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
                                        document.addEventListener('DOMContentLoaded', renderTesChart_<?php echo esc_js(preg_replace('/[^a-zA-Z0-9_]/', '_', $q->id)); ?>);
                                    } else {
                                        renderTesChart_<?php echo esc_js(preg_replace('/[^a-zA-Z0-9_]/', '_', $q->id)); ?>();
                                    }
                                    window.addEventListener('load', renderTesChart_<?php echo esc_js(preg_replace('/[^a-zA-Z0-9_]/', '_', $q->id)); ?>);
                                })();
                                </script>
                            </div>
                        <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>

                <?php endif; ?>
            </div><!-- End #tes-teacher-pdf-content -->

            <!-- 2-Page Crisp PDF Download Script (Uses standalone html2canvas + jsPDF logic without html2pdf container offset bugs) -->
            <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
            <script>
            (function() {
                var btn = document.getElementById('tes-teacher-download-pdf');
                if (!btn) return;
                btn.addEventListener('click', function() {
                    var source = document.getElementById('tes-teacher-pdf-content');
                    if (!source) return;

                    var originalBtnText = btn.innerHTML;
                    btn.innerHTML = 'Preparing 2-Page PDF...';
                    btn.disabled = true;

                    var origScrollX = window.scrollX || window.pageXOffset || 0;
                    var origScrollY = window.scrollY || window.pageYOffset || 0;
                    window.scrollTo(0, 0);

                    // Clean normal-flow clone with fixed A4 portrait width (no position:absolute!)
                    var clone = source.cloneNode(true);
                    clone.id = 'tes-teacher-pdf-clone';
                    clone.classList.add('tes-pdf-2page-mode');
                    clone.style.position = 'static';
                    clone.style.width = '780px';
                    clone.style.maxWidth = '780px';
                    clone.style.margin = '0';
                    clone.style.padding = '12px 14px';
                    clone.style.background = '#ffffff';
                    clone.style.boxSizing = 'border-box';
                    clone.style.display = 'block';

                    // Snapshot Chart.js canvases into PNG images inside clone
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

                    // Remove inline scripts from clone
                    clone.querySelectorAll('script').forEach(function(s) { s.remove(); });

                    function cleanup() {
                        window.scrollTo(origScrollX, origScrollY);
                        btn.innerHTML = originalBtnText;
                        btn.disabled = false;
                    }

                    Promise.all(imgPromises).then(function() {
                        setTimeout(function() {
                            // Pass clone DIRECTLY to html2pdf (lets html2pdf mount it cleanly inside its own container!)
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

                                var pageW = pdf.internal.pageSize.getWidth();   // 210 mm
                                var pageH = pdf.internal.pageSize.getHeight();  // 297 mm
                                var marginX = 6;
                                var marginY = 6;
                                var usableW = pageW - marginX * 2;
                                var usableH = pageH - marginY * 2;

                                var totalPxH = fullCanvas.height;
                                var totalPxW = fullCanvas.width;
                                var splitY = Math.floor(totalPxH / 2);

                                // Smart white-row gap finder so we split BETWEEN cards, never through text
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
        <?php endif; ?>
    </div>

    <!-- Scoped Styles for Teacher Dashboard & 2-Page PDF -->
    <style>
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
        @media (max-width: 768px) {
            .tes-tp-kpi-grid { grid-template-columns: 1fr; }
        }
        .tes-tp-kpi-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 14px 16px;
            text-align: center;
        }
        .tes-tp-kpi-teacher { text-align: left; }
        .tes-tp-kpi-score { border-top: 3px solid #0284c7; }
        .tes-tp-kpi-teacher { border-top: 3px solid #6366f1; }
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
        .tes-tp-rating-pill {
            display: inline-block;
            margin-top: 6px;
            font-size: 11.5px;
            font-weight: 700;
            padding: 2px 10px;
            border-radius: 999px;
        }
        .tes-tp-teacher-name { font-size: 15px; font-weight: 700; color: #0f172a; margin-bottom: 4px; }
        .tes-tp-teacher-meta { font-size: 12px; color: #475569; line-height: 1.5; }
        .tes-tp-resp-num { font-size: 20px; font-weight: 700; color: #0f172a; margin-bottom: 4px; }
        .tes-tp-resp-num span { font-size: 12.5px; font-weight: 500; color: #64748b; }
        .tes-tp-resp-sub { font-size: 11.5px; color: #64748b; margin-top: 4px; }
        .tes-tp-progress-wrap { margin-top: 6px; }
        .tes-tp-progress-meta { display: flex; justify-content: space-between; font-size: 11px; color: #64748b; margin-bottom: 3px; }
        .tes-tp-progress-track { background: #e2e8f0; height: 6px; border-radius: 3px; overflow: hidden; }
        .tes-tp-progress-fill { background: #0d9488; height: 100%; border-radius: 3px; }

        /* Section Headers */
        .tes-teacher-pdf-section-header {
            margin: 20px 0 12px;
            display: flex;
            align-items: center;
            gap: 10px;
            border-bottom: 2px solid #0284c7;
            padding-bottom: 6px;
        }
        .tes-teacher-pdf-section-header.is-implicit { border-bottom-color: #7c3aed; }
        .tes-teacher-pdf-section-header h2 {
            margin: 0;
            font-size: 15px;
            font-weight: 700;
            color: #0f172a;
            text-transform: uppercase;
            letter-spacing: 0.45px;
        }
        .tes-tp-sec-badge {
            background: #e0f2fe;
            color: #0284c7;
            font-size: 11px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 999px;
        }
        .tes-teacher-pdf-section-header.is-implicit .tes-tp-sec-badge {
            background: #ede9fe;
            color: #6d28d9;
        }

        /* Modern 2-Column Question Grid */
        .tes-tp-questions-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 12px;
        }
        @media (max-width: 820px) {
            .tes-tp-questions-grid { grid-template-columns: 1fr; }
        }
        .tes-teacher-question-container {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 11px;
            padding: 13px 14px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
            transition: border-color 0.15s, box-shadow 0.15s;
            page-break-inside: avoid;
            break-inside: avoid;
        }
        .tes-teacher-question-container:hover {
            border-color: #bae6fd;
            box-shadow: 0 4px 12px rgba(2, 132, 199, 0.07);
        }
        .tes-tp-q-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 8px;
            margin-bottom: 10px;
            padding-bottom: 8px;
            border-bottom: 1px solid #f1f5f9;
        }
        .tes-tp-q-title-wrap {
            display: flex;
            align-items: flex-start;
            gap: 8px;
            flex: 1;
            min-width: 0;
        }
        .tes-tp-q-num {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 22px;
            height: 22px;
            border-radius: 6px;
            background: #e0f2fe;
            color: #0369a1;
            font-size: 11px;
            font-weight: 800;
            flex-shrink: 0;
            margin-top: 1px;
        }
        .tes-tp-q-title {
            font-size: 12.8px;
            font-weight: 700;
            color: #0f172a;
            line-height: 1.32;
        }
        .tes-tp-q-sub {
            font-size: 10.5px;
            color: #64748b;
            font-style: italic;
            margin-top: 2px;
            line-height: 1.25;
        }
        .tes-tp-q-badge {
            font-size: 11px;
            font-weight: 700;
            padding: 3px 8px;
            border-radius: 999px;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .tes-tp-q-body {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .tes-teacher-table-wrapper {
            flex: 1;
            min-width: 0;
        }
        .tes-tp-opt-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11.2px;
        }
        .tes-tp-opt-table thead th {
            padding: 4px 5px;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            color: #475569;
            font-weight: 700;
            font-size: 10px;
            text-transform: uppercase;
            text-align: left;
        }
        .tes-tp-opt-table tbody td {
            padding: 4px 5px;
            border-bottom: 1px solid #f1f5f9;
            color: #334155;
            vertical-align: middle;
        }
        .tes-tp-opt-table tbody tr:last-child td { border-bottom: none; }
        .tes-tp-opt-name { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 118px; }
        .tes-tp-opt-dot {
            display: inline-block;
            width: 7px;
            height: 7px;
            border-radius: 50%;
            margin-right: 4px;
            vertical-align: middle;
        }
        .tes-tp-opt-count { text-align: center; font-weight: 700; color: #0f172a; }
        .tes-tp-bar-row { display: flex; align-items: center; gap: 5px; }
        .tes-tp-bar-track { flex: 1; background: #f1f5f9; height: 5px; border-radius: 3px; overflow: hidden; min-width: 34px; }
        .tes-tp-bar-fill { height: 100%; border-radius: 3px; }
        .tes-tp-bar-pct { font-size: 10px; color: #64748b; font-weight: 600; min-width: 30px; text-align: right; }

        .tes-teacher-chart-wrapper {
            width: 105px;
            height: 105px;
            flex-shrink: 0;
            position: relative;
        }

        /* STRICT 2-PAGE COMPACT PDF MODE (Zero CSS zoom, crisp font spacing) */
        .tes-pdf-2page-mode,
        .tes-pdf-2page-mode * {
            font-family: Arial, Helvetica, sans-serif !important;
            letter-spacing: 0 !important;
            word-spacing: normal !important;
            box-sizing: border-box !important;
        }
        .tes-pdf-2page-mode {
            background: #ffffff !important;
            padding: 0 !important;
            margin: 0 !important;
        }
        .tes-pdf-2page-mode .tes-tp-summary-card {
            padding: 12px 14px !important;
            margin: 0 0 10px 0 !important;
            box-shadow: none !important;
            border-radius: 8px !important;
        }
        .tes-pdf-2page-mode .tes-tp-brand-header {
            margin-bottom: 10px !important;
            padding-bottom: 8px !important;
        }
        .tes-pdf-2page-mode .tes-tp-brand-pill {
            font-size: 13px !important;
            padding: 5px 14px !important;
            line-height: 1.3 !important;
        }
        .tes-pdf-2page-mode .tes-tp-brand-sub { font-size: 10.5px !important; line-height: 1.3 !important; }
        .tes-pdf-2page-mode .tes-tp-report-title { font-size: 16px !important; line-height: 1.3 !important; margin: 4px 0 2px !important; }
        .tes-pdf-2page-mode .tes-tp-report-date { font-size: 11px !important; line-height: 1.3 !important; }
        .tes-pdf-2page-mode .tes-tp-kpi-grid {
            display: grid !important;
            grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
            gap: 9px !important;
        }
        .tes-pdf-2page-mode .tes-tp-kpi-box { padding: 9px 11px !important; }
        .tes-pdf-2page-mode .tes-tp-kpi-label { font-size: 9.5px !important; margin-bottom: 4px !important; }
        .tes-pdf-2page-mode .tes-tp-kpi-big { font-size: 22px !important; line-height: 1.2 !important; }
        .tes-pdf-2page-mode .tes-tp-kpi-big span { font-size: 12px !important; }
        .tes-pdf-2page-mode .tes-tp-rating-pill { font-size: 10.5px !important; padding: 2px 9px !important; }
        .tes-pdf-2page-mode .tes-tp-teacher-name { font-size: 13px !important; line-height: 1.3 !important; margin-bottom: 3px !important; }
        .tes-pdf-2page-mode .tes-tp-teacher-meta { font-size: 10.5px !important; line-height: 1.4 !important; }
        .tes-pdf-2page-mode .tes-tp-resp-num { font-size: 16px !important; line-height: 1.2 !important; }
        .tes-pdf-2page-mode .tes-tp-resp-num span { font-size: 11px !important; }

        .tes-pdf-2page-mode .tes-teacher-pdf-section-header {
            margin: 10px 0 8px !important;
            padding-bottom: 4px !important;
        }
        .tes-pdf-2page-mode .tes-teacher-pdf-section-header h2 { font-size: 13px !important; line-height: 1.25 !important; }
        .tes-pdf-2page-mode .tes-tp-sec-badge { font-size: 10px !important; padding: 2px 8px !important; }
        .tes-pdf-2page-mode .tes-tp-questions-grid {
            display: grid !important;
            grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
            gap: 8px !important;
            margin-bottom: 8px !important;
        }
        .tes-pdf-2page-mode .tes-teacher-question-container {
            padding: 9px 10px !important;
            box-shadow: none !important;
            border-radius: 7px !important;
            border: 1px solid #cbd5e1 !important;
        }
        .tes-pdf-2page-mode .tes-tp-q-header {
            margin-bottom: 6px !important;
            padding-bottom: 5px !important;
            gap: 6px !important;
        }
        .tes-pdf-2page-mode .tes-tp-q-num { width: 19px !important; height: 19px !important; font-size: 10px !important; line-height: 19px !important; }
        .tes-pdf-2page-mode .tes-tp-q-title { font-size: 11px !important; line-height: 1.32 !important; font-weight: 700 !important; }
        .tes-pdf-2page-mode .tes-tp-q-sub { display: none !important; }
        .tes-pdf-2page-mode .tes-tp-q-badge { font-size: 10px !important; padding: 2px 7px !important; line-height: 1.3 !important; }
        .tes-pdf-2page-mode .tes-tp-opt-table { font-size: 10px !important; line-height: 1.3 !important; }
        .tes-pdf-2page-mode .tes-tp-opt-table thead th,
        .tes-pdf-2page-mode .tes-tp-opt-table tbody td { padding: 3px 4px !important; }
        .tes-pdf-2page-mode .tes-tp-opt-name { max-width: 110px !important; }
        .tes-pdf-2page-mode .tes-tp-bar-pct { font-size: 9.5px !important; min-width: 28px !important; }
        .tes-pdf-2page-mode .tes-teacher-chart-wrapper {
            width: 86px !important;
            height: 86px !important;
        }

        .tes-teacher-suggestion-item {
            padding: 10px 14px;
            cursor: pointer;
            border-bottom: 1px solid #f1f5f9;
            font-size: 13.5px;
            color: #1e293b;
            transition: background 0.15s;
        }
        .tes-teacher-suggestion-item:hover {
            background-color: #f0f9ff;
            color: #0284c7;
        }
        .tes-teacher-suggestion-item:last-child {
            border-bottom: none;
        }
    </style>

    <script type="text/javascript">
    jQuery(document).ready(function($) {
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
                var ajaxUrl = typeof tes_ajax !== 'undefined' ? tes_ajax.ajax_url : '<?php echo admin_url('admin-ajax.php'); ?>';
                $.ajax({
                    url: ajaxUrl,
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
                                html += '<div class="tes-teacher-suggestion-item" data-id="' + item.id + '">' + escapedTitle + '</div>';
                            });
                            suggestionsBox.html(html).show();
                        } else {
                            suggestionsBox.html('<div class="tes-teacher-suggestion-item" style="cursor: default; color: #94a3b8;">No surveys found</div>').show();
                        }
                    }
                });
            }, 300);
        });

        $(document).on('click', '.tes-teacher-suggestion-item', function() {
            var surveyId = $(this).data('id');
            if (!surveyId) return;
            window.location.href = '?survey_id=' + surveyId;
        });

        $(document).on('click', function(e) {
            if (!$(e.target).closest('#tes_teacher_search_input').length && !$(e.target).closest('#tes_teacher_search_suggestions').length) {
                suggestionsBox.hide();
            }
        });
    });
    </script>
    <?php
    return ob_get_clean();
}
add_shortcode('teacher_dashboard', 'tes_teacher_dashboard_shortcode');
add_shortcode('teacher_login', 'tes_teacher_dashboard_shortcode');
