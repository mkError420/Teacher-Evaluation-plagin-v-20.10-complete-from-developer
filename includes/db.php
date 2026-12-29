<?php
if (!defined('ABSPATH')) exit;

function tes_create_tables() {
    global $wpdb;
    $charset = $wpdb->get_charset_collate();

    $teachers = $wpdb->prefix . 'tes_teachers';
    $surveys = $wpdb->prefix . 'tes_surveys';
    $questions = $wpdb->prefix . 'tes_questions';
    $submissions = $wpdb->prefix . 'tes_submissions';
    $students = $wpdb->prefix . 'tes_students';

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    // Teachers table
    $sql1 = "CREATE TABLE IF NOT EXISTS $teachers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        teacher_id_number VARCHAR(100) NULL,
        name VARCHAR(100) NOT NULL,
        department VARCHAR(100),
        designation VARCHAR(100) NULL,
        phase VARCHAR(100) NULL,
        batch_name VARCHAR(100) NULL,
        class_name VARCHAR(100) NULL,
        `group` VARCHAR(100) NULL,
        username VARCHAR(50) NULL UNIQUE,
        password VARCHAR(255) NULL,
        role VARCHAR(20) DEFAULT 'teacher',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) $charset;";

    // Surveys table
    $sql2 = "CREATE TABLE IF NOT EXISTS $surveys (
        id INT AUTO_INCREMENT PRIMARY KEY,
        teacher_id INT NOT NULL,
        title VARCHAR(255) NOT NULL,
        `group` VARCHAR(100) NULL,
        batch_name VARCHAR(100) NULL,
        status VARCHAR(20) DEFAULT 'active'
    ) $charset;";

    // Questions table
    $sql3 = "CREATE TABLE IF NOT EXISTS $questions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        survey_id INT NOT NULL,
        question_text TEXT NOT NULL,
        options TEXT NOT NULL
    ) $charset;";

    // Students table
    $sql5 = "CREATE TABLE IF NOT EXISTS $students (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_name VARCHAR(100) NOT NULL,
        username VARCHAR(50) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        email VARCHAR(254) NULL,
        department VARCHAR(100),
        session VARCHAR(100),
        batch_name VARCHAR(100),
        phase VARCHAR(100),
        roll VARCHAR(100),
        `group` VARCHAR(100) NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) $charset;";

    // Submissions table
    $sql4 = "CREATE TABLE IF NOT EXISTS $submissions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        survey_id INT NOT NULL,
        student_id INT,
        student_name VARCHAR(100),
        answers TEXT NOT NULL,
        submitted_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) $charset;";

    // Execute all queries directly
    $wpdb->query($sql1);
    $wpdb->query($sql2);
    $wpdb->query($sql3);
    $wpdb->query($sql5);
    $wpdb->query($sql4);
}

// Run table creation on admin init to ensure tables exist
add_action('admin_init', 'tes_create_tables');

/**
 * Shared Batch Archive helpers (stored in wp_options as 'tes_archived_batches')
 */
if (!function_exists('tes_get_archived_batches')) {
    function tes_get_archived_batches() {
        $archived = get_option('tes_archived_batches', []);
        return is_array($archived) ? $archived : [];
    }
}

if (!function_exists('tes_is_batch_archived')) {
    function tes_is_batch_archived($batch_name) {
        $target = trim((string) $batch_name);
        if ($target === '') {
            return false;
        }
        $archived = tes_get_archived_batches();
        foreach ($archived as $key => $meta) {
            if (strcasecmp(trim((string) $key), $target) === 0) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('tes_get_archived_batch_meta')) {
    function tes_get_archived_batch_meta($batch_name) {
        $target = trim((string) $batch_name);
        $archived = tes_get_archived_batches();
        foreach ($archived as $key => $meta) {
            if (strcasecmp(trim((string) $key), $target) === 0) {
                return is_array($meta) ? $meta : [];
            }
        }
        return [];
    }
}

if (!function_exists('tes_archive_batch')) {
    function tes_archive_batch($batch_name) {
        $name = trim((string) $batch_name);
        if ($name === '') {
            return false;
        }
        $archived = tes_get_archived_batches();
        $archived[$name] = [
            'archived_at' => current_time('mysql'),
            'archived_by' => get_current_user_id(),
        ];
        return update_option('tes_archived_batches', $archived, false);
    }
}

if (!function_exists('tes_restore_batch')) {
    function tes_restore_batch($batch_name) {
        $target = trim((string) $batch_name);
        $archived = tes_get_archived_batches();
        $changed = false;
        foreach ($archived as $key => $meta) {
            if (strcasecmp(trim((string) $key), $target) === 0) {
                unset($archived[$key]);
                $changed = true;
            }
        }
        if ($changed) {
            return update_option('tes_archived_batches', $archived, false);
        }
        return true;
    }
}

/**
 * Generate default student password from Session (end year) + Batch number + Roll
 * Example: Session "2022-2023", Batch "16th Batch", Roll "1" -> "2023161"
 */
if (!function_exists('tes_generate_student_password')) {
    function tes_generate_student_password($session, $batch_name, $roll) {
        $raw_session = trim((string) $session);
        $raw_batch   = trim((string) $batch_name);
        $raw_roll    = trim((string) $roll);

        // Session: extract the last numeric group (e.g. "2022-2023" -> "2023")
        $session_part = '';
        if (preg_match_all('/\d+/', $raw_session, $s_matches) && !empty($s_matches[0])) {
            $session_part = end($s_matches[0]);
        } else {
            $session_part = preg_replace('/[^a-zA-Z0-9]/', '', $raw_session);
        }

        // Batch: extract numeric group (e.g. "16th Batch" -> "16", "Batch 17" -> "17", "15" -> "15")
        $batch_part = '';
        if (preg_match('/\d+/', $raw_batch, $b_match)) {
            $batch_part = $b_match[0];
        } else {
            $batch_part = preg_replace('/[^a-zA-Z0-9]/', '', $raw_batch);
        }

        // Roll: keep clean alphanumeric value without spaces
        $roll_part = preg_replace('/\s+/', '', $raw_roll);

        $combined = $session_part . $batch_part . $roll_part;
        return $combined !== '' ? $combined : $roll_part;
    }
}
