<?php
if (!defined('ABSPATH')) {
    exit;
}

class ASKORIA_Activator {
    public static function activate(): void {
        self::maybe_upgrade();
    }

    public static function maybe_upgrade(): void {
        global $wpdb;

        $schema_version = '0.5.0';
        $stored_version = (string) get_option('askoria_db_version', '0');
        $fresh_install = self::is_fresh_install($stored_version);
        if (version_compare($stored_version, $schema_version, '>=')
            && self::required_tables_exist()) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = $wpdb->prefix . 'askoria_submissions';
        $surveys_table = $wpdb->prefix . 'askoria_surveys';
        $revisions_table = $wpdb->prefix . 'askoria_survey_revisions';
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            survey_id VARCHAR(100) NOT NULL DEFAULT 'cadre-vie',
            survey_version INT UNSIGNED NOT NULL DEFAULT 1,
            answers LONGTEXT NOT NULL,
            idempotency_token VARCHAR(64) NULL,
            submitted_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY survey_id (survey_id),
            UNIQUE KEY idempotency_token (idempotency_token),
            KEY submitted_at (submitted_at)
        ) {$charset};";
        dbDelta($sql);

        $survey_sql = "CREATE TABLE {$surveys_table} (
            survey_id VARCHAR(100) NOT NULL,
            definition_yaml LONGTEXT NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (survey_id)
        ) ENGINE=InnoDB {$charset};";
        dbDelta($survey_sql);

        $revision_sql = "CREATE TABLE {$revisions_table} (
            survey_id VARCHAR(100) NOT NULL,
            version INT UNSIGNED NOT NULL,
            definition_yaml LONGTEXT NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (survey_id, version),
            KEY created_at (created_at)
        ) ENGINE=InnoDB {$charset};";
        dbDelta($revision_sql);

        if (!self::required_tables_exist()) {
            wp_die(esc_html__('Unable to create or verify the required Askoria database tables.', 'askoria'));
        }

        foreach ([$surveys_table, $revisions_table] as $transactional_table) {
            if ($wpdb->query("ALTER TABLE {$transactional_table} ENGINE=InnoDB") === false) {
                wp_die(esc_html__('Unable to enable transactional storage for survey definitions.', 'askoria'));
            }
        }

        if (version_compare($stored_version, $schema_version, '<')) {
            $has_legacy_key = $wpdb->get_var($wpdb->prepare(
                "SHOW COLUMNS FROM {$table} LIKE %s",
                'survey_key'
            ));
            if ($wpdb->last_error !== '') {
                wp_die(esc_html__('Unable to check the previous survey identifier column.', 'askoria'));
            }
            if ($has_legacy_key !== null) {
                $migrated = $wpdb->query("UPDATE {$table} SET survey_id = survey_key");
                if ($migrated === false) {
                    wp_die(esc_html__('Unable to migrate existing survey identifiers.', 'askoria'));
                }
            }
        }

        self::migrate_legacy_submissions($table);
        self::migrate_legacy_options();
        if (!ASKORIA_Questions::seed_default()) {
            wp_die(esc_html__('Unable to initialize the default Askoria survey.', 'askoria'));
        }
        if ($fresh_install && !ASKORIA_Questions::seed_polish()) {
            wp_die(esc_html__('Unable to initialize the Polish Askoria survey.', 'askoria'));
        }
        if (!ASKORIA_Questions::migrate_revision_history()) {
            wp_die(esc_html__('Unable to migrate survey definition history.', 'askoria'));
        }
        update_option('askoria_db_version', $schema_version);
    }

    private static function required_tables_exist(): bool {
        global $wpdb;

        $pattern = $wpdb->esc_like($wpdb->prefix . 'askoria_') . '%';
        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $pattern));
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Unable to verify the required Askoria database tables.', 'askoria'));
        }

        $existing_tables = array_fill_keys($tables, true);
        foreach ([
            $wpdb->prefix . 'askoria_submissions',
            $wpdb->prefix . 'askoria_surveys',
            $wpdb->prefix . 'askoria_survey_revisions',
        ] as $table) {
            if (!isset($existing_tables[$table])) {
                return false;
            }
        }
        return true;
    }

    private static function has_existing_askoria_tables(): bool {
        global $wpdb;

        $pattern = $wpdb->esc_like($wpdb->prefix . 'askoria_') . '%';
        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $pattern));
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Unable to check for existing Askoria tables.', 'askoria'));
        }

        return !empty($tables);
    }

    private static function is_fresh_install(string $stored_version): bool {
        return $stored_version === '0'
            && !self::has_existing_askoria_tables()
            && !self::has_legacy_install_data();
    }

    private static function has_legacy_install_data(): bool {
        global $wpdb;

        $legacy_table = $wpdb->prefix . 'ecv_submissions';
        $exists = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($legacy_table))
        );
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Unable to check for legacy survey data.', 'askoria'));
        }

        return $exists === $legacy_table
            || get_option('ecv_survey_title', false) !== false
            || get_option('ecv_survey_description', false) !== false;
    }

    private static function migrate_legacy_submissions(string $table): void {
        global $wpdb;

        $legacy_table = $wpdb->prefix . 'ecv_submissions';
        $legacy_exists = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($legacy_table))
        );
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Unable to check for existing survey submissions.', 'askoria'));
        }
        if ($legacy_exists !== $legacy_table) {
            return;
        }

        $target_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Unable to check Askoria survey submissions.', 'askoria'));
        }
        if ($target_count > 0) {
            return;
        }

        $migrated = $wpdb->query(
            "INSERT IGNORE INTO {$table} (id, survey_id, survey_version, answers, submitted_at)
            SELECT id, survey_key, 1, answers, submitted_at FROM {$legacy_table}"
        );
        if ($migrated === false) {
            wp_die(esc_html__('Unable to migrate existing survey submissions.', 'askoria'));
        }
    }

    private static function migrate_legacy_options(): void {
        foreach (['survey_title', 'survey_description'] as $setting) {
            $new_option = 'askoria_' . $setting;
            $old_option = 'ecv_' . $setting;

            if (get_option($new_option, false) === false) {
                $old_value = get_option($old_option, false);
                if ($old_value !== false) {
                    add_option($new_option, $old_value);
                }
            }
        }
    }
}
