<?php
if (!defined('ABSPATH')) {
    exit;
}

class ASKORIA_Questions {
    private const IDENTIFIER_PATTERN = '/^[a-z0-9][a-z0-9_-]*$/D';
    private const QUESTION_TYPES = ['text', 'textarea', 'radio', 'checkbox', 'scale'];
    private const MAX_YAML_LENGTH = 250000;
    private const MAX_TEXT_LENGTH = 1000;
    private const MAX_TEXTAREA_LENGTH = 5000;

    public static function get(string $survey_id) {
        $yaml = self::get_yaml($survey_id);
        if (is_wp_error($yaml) || $yaml === null) {
            return $yaml;
        }
        return self::decode($yaml);
    }

    public static function get_yaml(string $survey_id) {
        global $wpdb;

        $table = $wpdb->prefix . 'askoria_surveys';
        $yaml = $wpdb->get_var($wpdb->prepare(
            "SELECT definition_yaml FROM {$table} WHERE survey_id = %s",
            $survey_id
        ));
        if ($wpdb->last_error !== '') {
            return new WP_Error('askoria_survey_read', __('Unable to read this survey.', 'askoria'));
        }
        if (!is_string($yaml)) {
            return null;
        }
        return $yaml;
    }

    public static function get_revision_yaml(string $survey_id, int $version) {
        global $wpdb;

        $table = self::revision_table();
        $yaml = $wpdb->get_var($wpdb->prepare(
            "SELECT definition_yaml FROM {$table} WHERE survey_id = %s AND version = %d",
            $survey_id,
            $version
        ));
        if ($wpdb->last_error !== '') {
            return new WP_Error('askoria_revision_read', __('Unable to read this survey definition revision.', 'askoria'));
        }
        return is_string($yaml) ? $yaml : null;
    }

    public static function get_revision(string $survey_id, int $version) {
        $yaml = self::get_revision_yaml($survey_id, $version);
        if (is_wp_error($yaml) || $yaml === null) {
            return $yaml;
        }
        $definition = self::decode($yaml);
        if (is_wp_error($definition)) {
            return $definition;
        }
        if ($definition['survey_id'] !== $survey_id || $definition['version'] !== $version) {
            return new WP_Error('askoria_revision_mismatch', __('The stored survey revision does not match its index.', 'askoria'));
        }
        return $definition;
    }

    public static function verify_revision(array $definition) {
        $revision = self::get_revision($definition['survey_id'], $definition['version']);
        if (is_wp_error($revision)) {
            return $revision;
        }
        if ($revision === null || self::canonicalize($revision) !== self::canonicalize($definition)) {
            return new WP_Error('askoria_revision_missing', __('The current survey definition has no matching archived revision.', 'askoria'));
        }
        return true;
    }

    public static function all_revisions() {
        global $wpdb;

        $table = self::revision_table();
        $rows = $wpdb->get_results("SELECT survey_id, version, definition_yaml FROM {$table} ORDER BY survey_id ASC, version ASC");
        if ($wpdb->last_error !== '') {
            return new WP_Error('askoria_revisions_read', __('Unable to read survey definition revisions.', 'askoria'));
        }

        $revisions = [];
        foreach ((array) $rows as $row) {
            $definition = self::decode($row->definition_yaml);
            if (is_wp_error($definition)
                || $definition['survey_id'] !== $row->survey_id
                || $definition['version'] !== (int) $row->version) {
                return new WP_Error('askoria_revision_invalid', __('A stored survey definition revision is invalid.', 'askoria'));
            }
            $revisions[$row->survey_id][(int) $row->version] = $definition;
        }
        return $revisions;
    }

    public static function all() {
        global $wpdb;

        $table = $wpdb->prefix . 'askoria_surveys';
        $rows = $wpdb->get_results("SELECT survey_id, definition_yaml FROM {$table} ORDER BY survey_id ASC");
        if ($wpdb->last_error !== '') {
            return new WP_Error('askoria_surveys_read', __('Unable to read the survey list.', 'askoria'));
        }

        $surveys = [];
        foreach ((array) $rows as $row) {
            $definition = self::decode($row->definition_yaml);
            if (is_wp_error($definition)) {
                return $definition;
            }
            $surveys[$row->survey_id] = $definition;
        }
        return $surveys;
    }

    public static function migrate_revision_history(): bool {
        $surveys = self::all();
        if (is_wp_error($surveys)) {
            return false;
        }

        foreach ($surveys as $survey_id => $survey) {
            $yaml = self::get_yaml($survey_id);
            if (!is_string($yaml)) {
                return false;
            }
            $existing_yaml = self::get_revision_yaml($survey_id, $survey['version']);
            if (is_wp_error($existing_yaml)) {
                return false;
            }
            if (is_string($existing_yaml)) {
                $existing = self::decode($existing_yaml);
                if (is_wp_error($existing)
                    || self::canonicalize($existing) !== self::canonicalize($survey)) {
                    return false;
                }
                continue;
            }
            if (!self::insert_revision($survey_id, $survey['version'], $yaml)) {
                return false;
            }
        }
        return true;
    }

    public static function save(string $yaml, ?string $original_id = null) {
        global $wpdb;

        $definition = self::decode($yaml);
        if (is_wp_error($definition)) {
            return $definition;
        }
        $survey_id = $definition['survey_id'];
        if ($original_id !== null && $survey_id !== $original_id) {
            return new WP_Error('askoria_survey_id_immutable', __('The survey_id cannot be changed after the survey is created.', 'askoria'));
        }

        $table = $wpdb->prefix . 'askoria_surveys';
        if ($original_id === null) {
            if (!self::start_transaction()) {
                return new WP_Error('askoria_survey_transaction', __('Unable to start a survey save transaction.', 'askoria'));
            }
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT survey_id FROM {$table} WHERE survey_id = %s",
                $survey_id
            ));
            if ($wpdb->last_error !== '') {
                return self::abort_transaction('askoria_survey_read', __('Unable to check the survey identifier.', 'askoria'));
            }
            if ($exists !== null) {
                return self::abort_transaction('askoria_survey_duplicate', __('This survey_id already exists.', 'askoria'));
            }
            $saved = $wpdb->insert(
                $table,
                [
                    'survey_id' => $survey_id,
                    'definition_yaml' => trim($yaml),
                    'created_at' => current_time('mysql', true),
                    'updated_at' => current_time('mysql', true),
                ],
                ['%s', '%s', '%s', '%s']
            );
            if ($saved === false || $wpdb->last_error !== '') {
                return self::abort_transaction('askoria_survey_save', __('Unable to save the survey. Check the database and try again.', 'askoria'));
            }
            if (!self::insert_revision($survey_id, $definition['version'], trim($yaml))) {
                return self::abort_transaction('askoria_revision_save', __('Unable to save the initial survey definition revision.', 'askoria'));
            }
            if (!self::commit_transaction()) {
                return self::abort_transaction('askoria_survey_transaction', __('Unable to commit the survey save transaction.', 'askoria'));
            }
        } else {
            if (!self::start_transaction()) {
                return new WP_Error('askoria_survey_transaction', __('Unable to start a survey save transaction.', 'askoria'));
            }
            $current_yaml = $wpdb->get_var($wpdb->prepare(
                "SELECT definition_yaml FROM {$table} WHERE survey_id = %s FOR UPDATE",
                $original_id
            ));
            if ($wpdb->last_error !== '') {
                return self::abort_transaction('askoria_survey_read', __('Unable to read the current survey definition.', 'askoria'));
            }
            if (!is_string($current_yaml)) {
                return self::abort_transaction('askoria_survey_missing', __('The survey to edit could not be found.', 'askoria'));
            }
            $current_definition = self::decode($current_yaml);
            if (is_wp_error($current_definition)) {
                return self::abort_transaction('askoria_survey_invalid', $current_definition->get_error_message());
            }
            $content_changed = self::canonicalize($definition) !== self::canonicalize($current_definition);
            if ($definition['version'] < $current_definition['version']
                || ($content_changed && $definition['version'] <= $current_definition['version'])) {
                return self::abort_transaction('askoria_survey_version', __('Increase version whenever you change the survey content; a version cannot be decreased.', 'askoria'));
            }

            $current_revision_yaml = self::get_revision_yaml($original_id, $current_definition['version']);
            if (is_wp_error($current_revision_yaml)) {
                return self::abort_transaction('askoria_revision_read', $current_revision_yaml->get_error_message());
            }
            if (is_string($current_revision_yaml)) {
                $current_revision = self::decode($current_revision_yaml);
                if (is_wp_error($current_revision)
                    || self::canonicalize($current_revision) !== self::canonicalize($current_definition)) {
                    return self::abort_transaction('askoria_revision_conflict', __('The current survey definition conflicts with its archived revision.', 'askoria'));
                }
            } elseif (!self::insert_revision($original_id, $current_definition['version'], $current_yaml)) {
                return self::abort_transaction('askoria_revision_save', __('Unable to archive the current survey definition.', 'askoria'));
            }

            if ($definition['version'] > $current_definition['version']) {
                $latest_version = $wpdb->get_var($wpdb->prepare(
                    "SELECT MAX(version) FROM " . self::revision_table() . " WHERE survey_id = %s",
                    $original_id
                ));
                if ($wpdb->last_error !== '') {
                    return self::abort_transaction('askoria_revision_read', __('Unable to check existing survey revisions.', 'askoria'));
                }
                if ((int) $latest_version > $current_definition['version']) {
                    return self::abort_transaction('askoria_revision_conflict', __('The survey has an archived revision newer than its current definition; the version must be reconciled before editing.', 'askoria'));
                }
                $target_revision_yaml = self::get_revision_yaml($original_id, $definition['version']);
                if (is_wp_error($target_revision_yaml)) {
                    return self::abort_transaction('askoria_revision_read', $target_revision_yaml->get_error_message());
                }
                if (is_string($target_revision_yaml)) {
                    return self::abort_transaction('askoria_revision_reused', __('A survey definition revision with this version already exists and cannot be overwritten.', 'askoria'));
                }
                if (!self::insert_revision($original_id, $definition['version'], trim($yaml))) {
                    return self::abort_transaction('askoria_revision_save', __('Unable to save the new survey definition revision.', 'askoria'));
                }
            }

            $saved = $wpdb->update(
                $table,
                [
                    'definition_yaml' => trim($yaml),
                    'updated_at' => current_time('mysql', true),
                ],
                ['survey_id' => $original_id],
                ['%s', '%s'],
                ['%s']
            );
            if ($saved === false || $wpdb->last_error !== '') {
                return self::abort_transaction('askoria_survey_save', __('Unable to save the survey. Check the database and try again.', 'askoria'));
            }
            if (!self::commit_transaction()) {
                return self::abort_transaction('askoria_survey_transaction', __('Unable to commit the survey save transaction.', 'askoria'));
            }
        }
        return $survey_id;
    }

    private static function revision_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'askoria_survey_revisions';
    }

    private static function insert_revision(string $survey_id, int $version, string $yaml): bool {
        global $wpdb;

        $saved = $wpdb->insert(
            self::revision_table(),
            [
                'survey_id' => $survey_id,
                'version' => $version,
                'definition_yaml' => trim($yaml),
                'created_at' => current_time('mysql', true),
            ],
            ['%s', '%d', '%s', '%s']
        );
        return $saved !== false && $wpdb->last_error === '';
    }

    private static function start_transaction(): bool {
        global $wpdb;

        $started = $wpdb->query('START TRANSACTION');
        return $started !== false && $wpdb->last_error === '';
    }

    private static function commit_transaction(): bool {
        global $wpdb;

        $committed = $wpdb->query('COMMIT');
        return $committed !== false && $wpdb->last_error === '';
    }

    private static function abort_transaction(string $code, string $message): WP_Error {
        global $wpdb;

        $rolled_back = $wpdb->query('ROLLBACK');
        if ($rolled_back === false || $wpdb->last_error !== '') {
            return new WP_Error('askoria_survey_rollback', __('The survey save failed and its transaction could not be rolled back.', 'askoria'));
        }
        return new WP_Error($code, $message);
    }

    public static function seed_default(): bool {
        $path = ASKORIA_PATH . 'surveys/cadre-vie.yaml';
        $yaml = file_get_contents($path);
        if ($yaml === false) {
            return false;
        }

        foreach (['title' => 'askoria_survey_title', 'description' => 'askoria_survey_description'] as $field => $option_name) {
            $option_value = get_option($option_name, false);
            if (is_string($option_value) && trim($option_value) !== '') {
                $quoted_value = self::quote_yaml(sanitize_text_field($option_value));
                $yaml = preg_replace_callback(
                    '/^' . preg_quote($field, '/') . ':.*$/m',
                    static fn() => $field . ': ' . $quoted_value,
                    $yaml,
                    1
                );
            }
        }

        $definition = self::decode($yaml);
        if (is_wp_error($definition)) {
            return false;
        }

        return self::insert_seed($yaml, $definition);
    }

    public static function seed_polish(): bool {
        $yaml = file_get_contents(ASKORIA_PATH . 'surveys/cadre-vie-pl.yaml');
        if ($yaml === false) {
            return false;
        }

        $definition = self::decode($yaml);
        if (is_wp_error($definition) || $definition['survey_id'] !== 'cadre-vie-pl') {
            return false;
        }

        return self::insert_seed($yaml, $definition);
    }

    private static function insert_seed(string $yaml, array $definition): bool {
        global $wpdb;

        $table = $wpdb->prefix . 'askoria_surveys';
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT survey_id FROM {$table} WHERE survey_id = %s",
            $definition['survey_id']
        ));
        if ($wpdb->last_error !== '') {
            return false;
        }
        if ($exists !== null) {
            return true;
        }

        return $wpdb->insert(
            $table,
            [
                'survey_id' => $definition['survey_id'],
                'definition_yaml' => trim($yaml),
                'created_at' => current_time('mysql', true),
                'updated_at' => current_time('mysql', true),
            ],
            ['%s', '%s', '%s', '%s']
        ) !== false;
    }

    private static function quote_yaml(string $value): string {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    public static function decode(string $yaml) {
        if (strlen($yaml) > self::MAX_YAML_LENGTH) {
            return new WP_Error('askoria_yaml_size', __('The survey YAML exceeds the maximum allowed size.', 'askoria'));
        }
        $parsed = self::parse_yaml($yaml);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        if (is_array($parsed)) {
            unset($parsed['email']);
        }
        $validation_error = self::validate($parsed);
        if ($validation_error !== null) {
            return new WP_Error('askoria_survey_invalid', $validation_error);
        }
        return $parsed;
    }

    public static function question_is_visible(array $question, array $answers): bool {
        return !isset($question['visible_when'])
            || self::condition_matches($question['visible_when'], $answers);
    }

    public static function condition_matches(array $condition, array $answers): bool {
        $key = $condition['question'];
        return isset($answers[$key])
            && is_string($answers[$key])
            && $answers[$key] === $condition['equals'];
    }

    public static function option_values(array $question): array {
        return array_column($question['options'] ?? [], 'value');
    }

    public static function checkbox_selection_limits(array $question): array {
        $option_count = count($question['options'] ?? []);

        return [
            'min' => $question['min'] ?? (!empty($question['required']) ? 1 : 0),
            'max' => $question['max'] ?? $option_count,
        ];
    }

    public static function option_labels(array $question): array {
        $labels = [];
        foreach ($question['options'] ?? [] as $option) {
            $labels[$option['value']] = $option['label'];
        }
        return $labels;
    }

    public static function format_answer(array $question, $answer): string {
        $labels = self::option_labels($question);
        if ($question['type'] === 'radio' && is_string($answer)) {
            return $labels[$answer] ?? $answer;
        }
        if (is_array($answer)) {
            $values = [];
            foreach ($answer as $value) {
                if (is_string($value)) {
                    $values[] = $labels[$value] ?? $value;
                } elseif (is_scalar($value)) {
                    $values[] = (string) $value;
                }
            }
            return implode(', ', $values);
        }
        return is_scalar($answer) ? (string) $answer : '';
    }

    private static function validate($survey): ?string {
        if (!is_array($survey) || self::is_list($survey)) {
            return __('The YAML document must begin with a survey object.', 'askoria');
        }
        if (!isset($survey['survey_id']) || !is_string($survey['survey_id'])
            || !preg_match(self::IDENTIFIER_PATTERN, $survey['survey_id'])
            || strlen($survey['survey_id']) > 100) {
            return __('survey_id must be unique, at most 100 characters, start with a lowercase letter or digit, and contain only lowercase letters, digits, hyphens, and underscores.', 'askoria');
        }
        if (!isset($survey['version']) || !is_int($survey['version']) || $survey['version'] < 1) {
            return __('version must be an integer greater than or equal to 1.', 'askoria');
        }
        foreach (['title', 'description'] as $field) {
            if (!isset($survey[$field]) || !is_string($survey[$field]) || trim($survey[$field]) === '') {
                return sprintf(__('%s must be a non-empty string.', 'askoria'), $field);
            }
        }
        if (empty($survey['pages']) || !is_array($survey['pages']) || !self::is_list($survey['pages'])) {
            return __('pages must contain at least one page as a YAML list.', 'askoria');
        }

        $page_ids = [];
        $question_keys = [];
        $positions = [];
        $conditions = [];
        $position = 0;
        foreach ($survey['pages'] as $page) {
            if (!is_array($page) || !isset($page['id'], $page['title'], $page['questions'])
                || !is_string($page['id']) || !preg_match(self::IDENTIFIER_PATTERN, $page['id'])
                || !is_string($page['title']) || trim($page['title']) === ''
                || !is_array($page['questions']) || !self::is_list($page['questions'])) {
                return __('Each page must have a valid id, title, and questions list.', 'askoria');
            }
            if (isset($page_ids[$page['id']])) {
                return sprintf(__('Duplicate page ID: %s.', 'askoria'), $page['id']);
            }
            $page_ids[$page['id']] = true;

            foreach ($page['questions'] as $question) {
                if (!is_array($question) || !isset($question['key'], $question['label'], $question['type'], $question['required'])
                    || !is_string($question['key']) || !preg_match(self::IDENTIFIER_PATTERN, $question['key'])
                    || !is_string($question['label']) || trim($question['label']) === ''
                    || !in_array($question['type'], self::QUESTION_TYPES, true)
                    || !is_bool($question['required'])) {
                    return __('Each question must define a key, label, supported type, and boolean required value.', 'askoria');
                }
                if (isset($question_keys[$question['key']])) {
                    return sprintf(__('Duplicate question key: %s.', 'askoria'), $question['key']);
                }
                $question_keys[$question['key']] = true;
                $options = [];

                foreach (['help', 'accessible_description'] as $text_field) {
                    if (isset($question[$text_field]) && !is_string($question[$text_field])) {
                        return sprintf(__('The %1$s field for %2$s must be a string.', 'askoria'), $text_field, $question['key']);
                    }
                }
                if (in_array($question['type'], ['text', 'textarea'], true)) {
                    $default_length = $question['type'] === 'textarea'
                        ? self::MAX_TEXTAREA_LENGTH
                        : self::MAX_TEXT_LENGTH;
                    $max_length = $question['max_length'] ?? $default_length;
                    if (!is_int($max_length) || $max_length < 1 || $max_length > $default_length) {
                        return sprintf(__('max_length for %s must be between 1 and %d.', 'askoria'), $question['key'], $default_length);
                    }
                } elseif (isset($question['max_length'])) {
                    return sprintf(__('max_length does not apply to question %s.', 'askoria'), $question['key']);
                }

                if (in_array($question['type'], ['radio', 'checkbox'], true)) {
                    if (empty($question['options']) || !is_array($question['options']) || !self::is_list($question['options'])) {
                        return sprintf(__('Question %s must define a non-empty options list.', 'askoria'), $question['key']);
                    }
                    $options = [];
                    foreach ($question['options'] as $option) {
                        if (!is_array($option) || self::is_list($option)
                            || count($option) !== 2
                            || !isset($option['value'], $option['label'])
                            || !is_string($option['value'])
                            || !preg_match(self::IDENTIFIER_PATTERN, $option['value'])
                            || !is_string($option['label'])
                            || trim($option['label']) === '') {
                            return sprintf(__('Each option for %s must define a stable value and a non-empty label.', 'askoria'), $question['key']);
                        }
                        if (isset($options[$option['value']])) {
                            return sprintf(__('Question %s contains a duplicate option value: %s.', 'askoria'), $question['key'], $option['value']);
                        }
                        $options[$option['value']] = true;
                    }
                }
                if ($question['type'] === 'checkbox') {
                    $option_count = count($options);
                    $has_min = array_key_exists('min', $question);
                    $has_max = array_key_exists('max', $question);

                    if ($has_min && (!is_int($question['min'])
                        || $question['min'] < 0
                        || $question['min'] >= $option_count)) {
                        return sprintf(__('The min for %s must be a non-negative integer less than the number of options.', 'askoria'), $question['key']);
                    }
                    if ($has_min && !empty($question['required']) && $question['min'] === 0) {
                        return sprintf(__('The required checkbox question %s cannot set min to 0.', 'askoria'), $question['key']);
                    }

                    $effective_min = $has_min
                        ? $question['min']
                        : (!empty($question['required']) ? 1 : 0);
                    if ($has_max && (!is_int($question['max'])
                        || $question['max'] < 0
                        || $question['max'] > $option_count)) {
                        return sprintf(__('The max for %s must be a non-negative integer no greater than the number of options.', 'askoria'), $question['key']);
                    }
                    if ($has_max && $question['max'] < $effective_min) {
                        return sprintf(__('The max for %s must be greater than or equal to the effective min.', 'askoria'), $question['key']);
                    }
                } elseif ($question['type'] === 'scale') {
                    if (!isset($question['min'], $question['max']) || !is_int($question['min'])
                        || !is_int($question['max']) || $question['min'] >= $question['max']) {
                        return sprintf(__('The min and max bounds for %s must be integers, with min less than max.', 'askoria'), $question['key']);
                    }
                }
                $positions[$question['key']] = [
                    'type' => $question['type'],
                    'options' => array_keys($options),
                    'position' => $position,
                ];
                if (array_key_exists('visible_when', $question)) {
                    $condition_error = self::validate_condition_shape($question['visible_when']);
                    if ($condition_error !== null) {
                        return sprintf(__('Invalid visibility condition for %s: %s', 'askoria'), $question['key'], $condition_error);
                    }
                    $conditions[] = [
                        'condition' => $question['visible_when'],
                        'dependent' => $question['key'],
                        'position' => $position,
                    ];
                }
                $position++;
            }
        }

        foreach ($conditions as $entry) {
            $condition = $entry['condition'];
            $source = $positions[$condition['question']] ?? null;
            if ($source === null) {
                return sprintf(__('The condition for %s references an unknown question: %s.', 'askoria'), $entry['dependent'], $condition['question']);
            }
            if ($source['type'] !== 'radio' || !in_array($condition['equals'], $source['options'], true)) {
                return sprintf(__('The condition for %s must compare an existing option from a radio question.', 'askoria'), $entry['dependent']);
            }
            if ($source['position'] >= $entry['position']) {
                return sprintf(__('The source question for the condition on %s must appear before that question.', 'askoria'), $entry['dependent']);
            }
        }

        if (array_key_exists('completion', $survey)
            && (!is_array($survey['completion']) || self::is_list($survey['completion'])
                || !isset($survey['completion']['message'])
                || !is_string($survey['completion']['message'])
                || trim($survey['completion']['message']) === '')) {
            return __('completion.message must be a non-empty string.', 'askoria');
        }
        return null;
    }

    private static function validate_condition_shape($condition): ?string {
        if (!is_array($condition) || self::is_list($condition)
            || count($condition) !== 2
            || !isset($condition['question'], $condition['equals'])
            || !is_string($condition['question']) || !is_string($condition['equals'])) {
            return __('expected question and equals to be strings.', 'askoria');
        }
        return null;
    }

    private static function is_list(array $value): bool {
        return array_keys($value) === ($value ? range(0, count($value) - 1) : []);
    }

    private static function canonicalize($value) {
        if (!is_array($value)) {
            return $value;
        }
        if (!self::is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $child) {
            $value[$key] = self::canonicalize($child);
        }
        return $value;
    }

    private static function parse_yaml(string $yaml) {
        $yaml = preg_replace('/^\xEF\xBB\xBF/', '', str_replace(["\r\n", "\r"], "\n", $yaml));
        $lines = [];
        foreach (explode("\n", $yaml) as $line_number => $line) {
            if (trim($line) === '' || preg_match('/^\s*#/', $line)) {
                continue;
            }
            if (preg_match('/^\s*\t/', $line) || strpos($line, "\t") !== false) {
                return new WP_Error('askoria_yaml_tabs', sprintf(__('Line %d: tabs are not allowed in YAML.', 'askoria'), $line_number + 1));
            }
            preg_match('/^( *)/', $line, $match);
            $indent = strlen($match[1]);
            if ($indent % 2 !== 0) {
                return new WP_Error('askoria_yaml_indent', sprintf(__('Line %d: use space indentation in multiples of two.', 'askoria'), $line_number + 1));
            }
            $lines[] = ['indent' => $indent, 'text' => substr($line, $indent), 'line' => $line_number + 1];
        }
        if (!$lines) {
            return new WP_Error('askoria_yaml_empty', __('The YAML document is empty.', 'askoria'));
        }

        $index = 0;
        $parsed = self::parse_block($lines, $index, 0);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        if ($index !== count($lines)) {
            return self::yaml_error($lines[$index], __('unexpected indentation', 'askoria'));
        }
        return $parsed;
    }

    private static function parse_block(array $lines, int &$index, int $indent) {
        if (!isset($lines[$index]) || $lines[$index]['indent'] !== $indent) {
            return self::yaml_error($lines[$index] ?? ['line' => 1], __('misindented YAML block', 'askoria'));
        }
        return str_starts_with($lines[$index]['text'], '-')
            ? self::parse_sequence($lines, $index, $indent)
            : self::parse_mapping($lines, $index, $indent);
    }

    private static function parse_mapping(array $lines, int &$index, int $indent, array $result = []) {
        while (isset($lines[$index]) && $lines[$index]['indent'] === $indent
            && !str_starts_with($lines[$index]['text'], '-')) {
            $line = $lines[$index];
            $entry = self::split_entry($line);
            if (is_wp_error($entry)) {
                return $entry;
            }
            [$key, $raw_value] = $entry;
            if (array_key_exists($key, $result)) {
                return self::yaml_error($line, sprintf(__('duplicate key "%s"', 'askoria'), $key));
            }
            $index++;
            $value = self::parse_value($raw_value, $lines, $index, $indent, $line);
            if (is_wp_error($value)) {
                return $value;
            }
            $result[$key] = $value;
        }
        return $result;
    }

    private static function parse_sequence(array $lines, int &$index, int $indent) {
        $result = [];
        while (isset($lines[$index]) && $lines[$index]['indent'] === $indent
            && str_starts_with($lines[$index]['text'], '-')) {
            $line = $lines[$index];
            if ($line['text'] !== '-' && !str_starts_with($line['text'], '- ')) {
                return self::yaml_error($line, __('a sequence item must use "-" followed by a space', 'askoria'));
            }
            $content = trim(substr($line['text'], 1));
            $index++;
            if ($content === '') {
                if (!isset($lines[$index]) || $lines[$index]['indent'] <= $indent) {
                    return self::yaml_error($line, __('empty list item', 'askoria'));
                }
                $item = self::parse_block($lines, $index, $lines[$index]['indent']);
            } elseif (self::is_mapping_entry($content)) {
                $entry = self::split_entry_text($content, $line);
                if (is_wp_error($entry)) {
                    return $entry;
                }
                [$key, $raw_value] = $entry;
                $map_indent = $indent + 2;
                $value = self::parse_value($raw_value, $lines, $index, $map_indent, $line);
                if (is_wp_error($value)) {
                    return $value;
                }
                $item = self::parse_mapping($lines, $index, $map_indent, [$key => $value]);
            } else {
                $item = self::parse_scalar($content, $line);
            }
            if (is_wp_error($item)) {
                return $item;
            }
            $result[] = $item;
        }
        return $result;
    }

    private static function parse_value(string $raw, array $lines, int &$index, int $parent_indent, array $line) {
        if ($raw !== '') {
            return self::parse_scalar($raw, $line);
        }
        if (isset($lines[$index]) && $lines[$index]['indent'] > $parent_indent) {
            return self::parse_block($lines, $index, $lines[$index]['indent']);
        }
        return null;
    }

    private static function split_entry(array $line) {
        return self::split_entry_text($line['text'], $line);
    }

    private static function is_mapping_entry(string $text): bool {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_-]*\s*:/', $text) === 1;
    }

    private static function split_entry_text(string $text, array $line) {
        if (!preg_match('/^([A-Za-z_][A-Za-z0-9_-]*)\s*:(?:\s*(.*))?$/', $text, $match)) {
            return self::yaml_error($line, __('expected an entry in the form "key: value"', 'askoria'));
        }
        return [$match[1], $match[2] ?? ''];
    }

    private static function parse_scalar(string $raw, array $line) {
        if ($raw === '[]') {
            return [];
        }
        if ($raw === 'null' || $raw === '~') {
            return null;
        }
        if ($raw === 'true') {
            return true;
        }
        if ($raw === 'false') {
            return false;
        }
        if (preg_match('/^-?(?:0|[1-9][0-9]*)$/', $raw)) {
            return (int) $raw;
        }
        if ($raw[0] === "'") {
            if (strlen($raw) < 2 || substr($raw, -1) !== "'") {
                return self::yaml_error($line, __('unterminated single-quoted string', 'askoria'));
            }
            return str_replace("''", "'", substr($raw, 1, -1));
        }
        if ($raw[0] === '"') {
            $value = json_decode($raw);
            if (!is_string($value)) {
                return self::yaml_error($line, __('invalid double-quoted string', 'askoria'));
            }
            return $value;
        }
        if (preg_match('/^[&*!>|{}]/', $raw) || str_contains($raw, "\n")) {
            return self::yaml_error($line, __('unsupported YAML syntax; use a plain or quoted string', 'askoria'));
        }
        return $raw;
    }

    private static function yaml_error(array $line, string $message) {
        return new WP_Error(
            'askoria_yaml_syntax',
            sprintf(__('Line %1$d: %2$s.', 'askoria'), $line['line'], $message)
        );
    }
}
