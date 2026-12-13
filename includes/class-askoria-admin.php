<?php
if (!defined('ABSPATH')) {
    exit;
}

class ASKORIA_Admin {
    private const RESPONSES_PER_PAGE = 25;
    private const EXPORT_BATCH_SIZE = 250;

    public function register(): void {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_askoria_export_csv', [$this, 'export_csv']);
        add_action('admin_post_askoria_save_survey', [$this, 'save_survey']);
    }

    public function menu(): void {
        add_menu_page(
            __('Askoria', 'askoria'),
            __('Askoria', 'askoria'),
            'manage_options',
            'askoria-results',
            [$this, 'render_page'],
            'dashicons-chart-bar',
            26
        );
    }

    public function render_page(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'askoria'));
        }

        global $wpdb;
        $table = $wpdb->prefix . 'askoria_submissions';
        $filters = $this->response_filter_context($table, $_GET);
        if (is_wp_error($filters)) {
            wp_die(esc_html($filters->get_error_message()), '', ['response' => 400]);
        }
        $surveys = ASKORIA_Questions::all();
        if (is_wp_error($surveys)) {
            wp_die(esc_html($surveys->get_error_message()));
        }
        $editing = isset($_GET['survey_editor']);
        if ($editing) {
            $is_new = sanitize_key(wp_unslash($_GET['survey_editor'])) === 'new';
            $editing_survey_id = $is_new ? '' : sanitize_key(wp_unslash($_GET['survey_id'] ?? ''));
            $editor_key = $is_new ? 'create' : 'edit:' . $editing_survey_id;
            $transient_key = $this->editor_transient_key($editor_key);
            $pending = get_transient($transient_key);
            if (is_array($pending)) {
                delete_transient($transient_key);
                $yaml = $pending['yaml'];
                $error = $pending['error'];
            } elseif ($is_new) {
                $yaml = $this->new_survey_template();
                $error = '';
            } else {
                $yaml = ASKORIA_Questions::get_yaml($editing_survey_id);
                $error = '';
                if (is_wp_error($yaml) || $yaml === null) {
                    wp_die(esc_html(is_wp_error($yaml) ? $yaml->get_error_message() : __('Survey not found.', 'askoria')));
                }
            }
        }

        $page = isset($_GET['paged']) && is_scalar($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        $page_data = $this->load_response_page($table, $filters, $page);
        if (is_wp_error($page_data)) {
            wp_die(esc_html($page_data->get_error_message()));
        }
        $count = $page_data['count'];
        $rows = $page_data['rows'];
        $page = $page_data['page'];
        $where = $this->response_where($filters);
        ?>
        <div class="wrap">
            <h1><?php echo esc_html__('Askoria', 'askoria'); ?></h1>
            <?php if (isset($_GET['survey_saved'])): ?>
                <div class="notice notice-success is-dismissible"><p><?php echo esc_html__('The survey has been saved.', 'askoria'); ?></p></div>
            <?php endif; ?>

            <h2><?php echo esc_html__('Surveys', 'askoria'); ?></h2>
            <p><a class="button button-primary" href="<?php echo esc_url(add_query_arg(['page' => 'askoria-results', 'survey_editor' => 'new'], admin_url('admin.php'))); ?>"><?php echo esc_html__('Create survey', 'askoria'); ?></a></p>
            <table class="widefat striped">
                <thead><tr><th><?php echo esc_html__('Identifier', 'askoria'); ?></th><th><?php echo esc_html__('Title', 'askoria'); ?></th><th><?php echo esc_html__('Version', 'askoria'); ?></th><th><?php echo esc_html__('Pages', 'askoria'); ?></th><th><?php echo esc_html__('Shortcode', 'askoria'); ?></th><th><?php echo esc_html__('Responses', 'askoria'); ?></th><th><?php echo esc_html__('Actions', 'askoria'); ?></th></tr></thead>
                <tbody>
                <?php if (!$surveys): ?>
                    <tr><td colspan="7"><?php echo esc_html__('No surveys have been saved.', 'askoria'); ?></td></tr>
                <?php else: foreach ($surveys as $listed_survey_id => $survey): ?>
                    <?php
                    $survey_count = (int) $wpdb->get_var($wpdb->prepare(
                        "SELECT COUNT(*) FROM {$table} WHERE survey_id = %s",
                        $listed_survey_id
                    ));
                    if ($wpdb->last_error !== '') {
                        wp_die(esc_html__('Unable to count responses for a survey.', 'askoria'));
                    }
                    ?>
                    <tr>
                        <td><code><?php echo esc_html($listed_survey_id); ?></code></td>
                        <td><?php echo esc_html($survey['title']); ?></td>
                        <td><?php echo esc_html((string) $survey['version']); ?></td>
                        <td><?php echo esc_html((string) count($survey['pages'])); ?></td>
                        <td><code><?php echo esc_html('[askoria survey_id="' . $listed_survey_id . '"]'); ?></code></td>
                        <td><?php echo esc_html((string) $survey_count); ?></td>
                        <td><a href="<?php echo esc_url(add_query_arg(['page' => 'askoria-results', 'survey_editor' => 'edit', 'survey_id' => $listed_survey_id], admin_url('admin.php'))); ?>"><?php echo esc_html__('Edit YAML', 'askoria'); ?></a></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>

            <?php if ($editing): ?>
                <h2><?php echo esc_html($is_new ? __('Create survey', 'askoria') : __('Edit survey', 'askoria')); ?></h2>
                <?php if ($error !== ''): ?>
                    <div class="notice notice-error"><p><?php echo esc_html($error); ?></p></div>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="askoria_save_survey">
                    <input type="hidden" name="operation" value="<?php echo $is_new ? 'create' : 'edit'; ?>">
                    <?php if (!$is_new): ?>
                        <input type="hidden" name="original_id" value="<?php echo esc_attr($editing_survey_id); ?>">
                    <?php endif; ?>
                    <?php wp_nonce_field('askoria_save_survey', 'askoria_survey_nonce'); ?>
                    <p><?php echo esc_html__('The survey_id is unique and cannot be changed after creation. Increase version when you change survey content. Supported types: text, textarea, radio, checkbox, and scale.', 'askoria'); ?></p>
                    <textarea class="large-text code" name="definition_yaml" rows="28" spellcheck="false"><?php echo esc_textarea($yaml); ?></textarea>
                    <?php submit_button($is_new ? __('Create survey', 'askoria') : __('Save changes', 'askoria')); ?>
                </form>
            <?php endif; ?>

            <hr>
            <h2><?php echo esc_html__('Responses', 'askoria'); ?></h2>
            <p><?php echo esc_html(sprintf(__('Responses matching filters: %d.', 'askoria'), $count)); ?></p>
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="askoria-results">
                <label for="askoria-results-survey"><?php echo esc_html__('Survey', 'askoria'); ?></label>
                <select id="askoria-results-survey" name="results_survey">
                    <option value=""><?php echo esc_html__('All surveys', 'askoria'); ?></option>
                    <?php foreach ($filters['survey_ids'] as $survey_id): ?>
                        <option value="<?php echo esc_attr($survey_id); ?>" <?php selected($filters['survey_id'], $survey_id); ?>><?php echo esc_html($survey_id); ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="askoria-results-version"><?php echo esc_html__('Version', 'askoria'); ?></label>
                <select id="askoria-results-version" name="results_version" <?php disabled($filters['survey_id'] === ''); ?>>
                    <option value=""><?php echo esc_html__('All versions', 'askoria'); ?></option>
                    <?php foreach ($filters['versions'] as $version): ?>
                        <option value="<?php echo esc_attr((string) $version); ?>" <?php selected($filters['version'], $version); ?>><?php echo esc_html((string) $version); ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="button" type="submit"><?php echo esc_html__('Apply filters', 'askoria'); ?></button>
            </form>
            <?php
            $export_args = [
                'action' => 'askoria_export_csv',
                'results_survey' => $filters['survey_id'],
                'results_version' => $filters['version'] === null ? '' : $filters['version'],
            ];
            $export_url = wp_nonce_url(
                add_query_arg($export_args, admin_url('admin-post.php')),
                'askoria_export_csv'
            );
            ?>
            <p><strong><?php echo esc_html__('Export scope:', 'askoria'); ?></strong>
                <?php echo esc_html($filters['survey_id'] === '' ? __('all surveys', 'askoria') : $filters['survey_id']); ?>,
                <?php echo esc_html($filters['version'] === null ? __('all versions', 'askoria') : sprintf(__('version %d', 'askoria'), $filters['version'])); ?>.
            </p>
            <p><?php echo esc_html__('Response identifiers and free-text answers may contain or reveal personal data.', 'askoria'); ?></p>
            <p><a class="button button-primary" href="<?php echo esc_url($export_url); ?>"><?php echo esc_html__('Download responses as CSV', 'askoria'); ?></a></p>
            <?php $this->render_statistics($table, $where); ?>
            <table class="widefat striped">
                <thead><tr><th><?php echo esc_html__('ID', 'askoria'); ?></th><th><?php echo esc_html__('Survey', 'askoria'); ?></th><th><?php echo esc_html__('Version', 'askoria'); ?></th><th><?php echo esc_html__('Date UTC', 'askoria'); ?></th><th><?php echo esc_html__('Responses', 'askoria'); ?></th></tr></thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="5"><?php echo esc_html__('No responses yet.', 'askoria'); ?></td></tr>
                <?php else: foreach ($rows as $row): ?>
                    <tr>
                        <td><?php echo esc_html((string) $row->id); ?></td>
                        <td><?php echo esc_html($row->survey_id); ?></td>
                        <td><?php echo esc_html((string) $row->survey_version); ?></td>
                        <td><?php echo esc_html($row->submitted_at); ?></td>
                        <?php
                        $view_args = [
                            'page' => 'askoria-results',
                            'view' => (int) $row->id,
                            'results_survey' => $filters['survey_id'],
                            'results_version' => $filters['version'] === null ? '' : $filters['version'],
                            'paged' => $page,
                        ];
                        ?>
                        <td><a href="<?php echo esc_url(add_query_arg($view_args, admin_url('admin.php'))); ?>"><?php echo esc_html__('View', 'askoria'); ?></a></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
            <?php
            $total_pages = max(1, (int) ceil($count / self::RESPONSES_PER_PAGE));
            if ($total_pages > 1):
                $pagination_args = [
                    'page' => 'askoria-results',
                    'results_survey' => $filters['survey_id'],
                    'results_version' => $filters['version'] === null ? '' : $filters['version'],
                ];
                ?>
                <nav class="tablenav-pages" aria-label="<?php echo esc_attr__('Responses pagination', 'askoria'); ?>">
                    <?php if ($page > 1): ?>
                        <a class="button" href="<?php echo esc_url(add_query_arg($pagination_args + ['paged' => $page - 1], admin_url('admin.php'))); ?>"><?php echo esc_html__('Previous', 'askoria'); ?></a>
                    <?php endif; ?>
                    <span class="tablenav-paging-text" aria-current="page"><?php echo esc_html(sprintf(__('Page %d of %d', 'askoria'), $page, $total_pages)); ?></span>
                    <?php if ($page < $total_pages): ?>
                        <a class="button" href="<?php echo esc_url(add_query_arg($pagination_args + ['paged' => $page + 1], admin_url('admin.php'))); ?>"><?php echo esc_html__('Next', 'askoria'); ?></a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
            <?php
            if (isset($_GET['view'])) {
                $id = absint($_GET['view']);
                $submission = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
                if ($wpdb->last_error !== '') {
                    wp_die(esc_html__('Unable to read this response.', 'askoria'));
                }
                if ($submission) {
                    echo '<h2>' . esc_html(sprintf(__('Response #%1$s — %2$s v%3$s', 'askoria'), (string) $id, $submission->survey_id, (string) $submission->survey_version)) . '</h2>';
                    $answers = json_decode($submission->answers, true);
                    if (!is_array($answers)) {
                        wp_die(esc_html__('The saved responses are not in a valid format.', 'askoria'));
                    }
                    $revision = ASKORIA_Questions::get_revision($submission->survey_id, (int) $submission->survey_version);
                    if (is_wp_error($revision)) {
                        wp_die(esc_html($revision->get_error_message()));
                    }
                    if ($revision === null) {
                        echo '<div class="notice notice-warning"><p>' .
                            esc_html__('The exact definition for this older response is unavailable. Answer keys are shown.', 'askoria') .
                            '</p></div>';
                    }
                    echo '<dl>';
                    $question_definitions = [];
                    if (is_array($revision)) {
                        foreach ($revision['pages'] as $page) {
                            foreach ($page['questions'] as $question) {
                                $question_definitions[$question['key']] = $question;
                            }
                        }
                    }
                    foreach ($answers as $key => $value) {
                        $label = $question_definitions[$key]['label'] ?? $key;
                        if (isset($question_definitions[$key])) {
                            $display_value = ASKORIA_Questions::format_answer($question_definitions[$key], $value);
                        } else {
                            $display_value = is_array($value)
                                ? implode(', ', array_map(static fn($item) => is_scalar($item) ? (string) $item : '', $value))
                                : (string) $value;
                        }
                        echo '<dt><strong>' . esc_html($label) . '</strong></dt><dd>' . esc_html($display_value) . '</dd>';
                    }
                    echo '</dl>';
                }
            }
            ?>
        </div>
        <?php
    }

    private function response_filter_context(string $table, array $request) {
        global $wpdb;

        $survey_rows = $wpdb->get_results(
            "SELECT DISTINCT survey_id FROM {$table} ORDER BY survey_id ASC",
            ARRAY_A
        );
        if ($wpdb->last_error !== '') {
            return new WP_Error('askoria_response_filter_read', __('Unable to read response filters.', 'askoria'));
        }
        $survey_ids = array_values(array_map(
            static fn($row) => (string) $row['survey_id'],
            (array) $survey_rows
        ));

        $raw_survey = $request['results_survey'] ?? '';
        if (!is_string($raw_survey)) {
            return new WP_Error('askoria_response_filter_survey', __('The survey filter is invalid.', 'askoria'));
        }
        $raw_survey = sanitize_key(wp_unslash($raw_survey));
        if ($raw_survey !== '' && !in_array($raw_survey, $survey_ids, true)) {
            return new WP_Error('askoria_response_filter_survey', __('The survey filter is invalid.', 'askoria'));
        }

        $versions = [];
        if ($raw_survey !== '') {
            $version_rows = $wpdb->get_results($wpdb->prepare(
                "SELECT DISTINCT survey_version FROM {$table} WHERE survey_id = %s ORDER BY survey_version ASC",
                $raw_survey
            ), ARRAY_A);
            if ($wpdb->last_error !== '') {
                return new WP_Error('askoria_response_filter_version_read', __('Unable to read response versions.', 'askoria'));
            }
            $versions = array_values(array_map(
                static fn($row) => (int) $row['survey_version'],
                (array) $version_rows
            ));
        }

        $raw_version = $request['results_version'] ?? '';
        if (!is_string($raw_version)) {
            return new WP_Error('askoria_response_filter_version', __('The version filter is invalid.', 'askoria'));
        }
        $raw_version = wp_unslash($raw_version);
        $version = null;
        if ($raw_version !== '') {
            if ($raw_survey === '' || !ctype_digit($raw_version) || (int) $raw_version < 1
                || !in_array((int) $raw_version, $versions, true)) {
                return new WP_Error('askoria_response_filter_version', __('The version filter is invalid.', 'askoria'));
            }
            $version = (int) $raw_version;
        }

        return [
            'survey_ids' => $survey_ids,
            'versions' => $versions,
            'survey_id' => $raw_survey,
            'version' => $version,
        ];
    }

    private function load_response_page(string $table, array $filters, int $page) {
        global $wpdb;

        $where = $this->response_where($filters);
        $count = $wpdb->get_var("SELECT COUNT(*) FROM {$table}{$where}");
        if ($wpdb->last_error !== '') {
            return new WP_Error('askoria_response_count', __('Unable to count saved responses.', 'askoria'));
        }
        $page = min(max(1, $page), max(1, (int) ceil((int) $count / self::RESPONSES_PER_PAGE)));
        $offset = ($page - 1) * self::RESPONSES_PER_PAGE;
        $rows = $wpdb->get_results(
            "SELECT id, survey_id, survey_version, submitted_at
            FROM {$table}{$where}
            ORDER BY submitted_at DESC, id DESC
            LIMIT " . self::RESPONSES_PER_PAGE . ' OFFSET ' . $offset
        );
        if ($wpdb->last_error !== '') {
            return new WP_Error('askoria_response_page', __('Unable to read saved responses.', 'askoria'));
        }
        return [
            'count' => (int) $count,
            'rows' => (array) $rows,
            'page' => $page,
        ];
    }

    private function response_where(array $filters): string {
        global $wpdb;

        $conditions = [];
        if ($filters['survey_id'] !== '') {
            $conditions[] = $wpdb->prepare('survey_id = %s', $filters['survey_id']);
        }
        if ($filters['version'] !== null) {
            $conditions[] = $wpdb->prepare('survey_version = %d', $filters['version']);
        }
        return $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
    }

    private function render_statistics(string $table, string $where): void {
        if (!defined('ASKORIA_MIN_GROUP_SIZE')) {
            echo '<h2>' . esc_html__('Statistics', 'askoria') . '</h2><div class="notice notice-info"><p>' .
                esc_html__('Statistics are hidden until the data controller approves and configures the minimum group size (ASKORIA_MIN_GROUP_SIZE).', 'askoria') .
                '</p></div>';
            return;
        }

        $configured_threshold = constant('ASKORIA_MIN_GROUP_SIZE');
        if ((!is_int($configured_threshold) && !(is_string($configured_threshold) && ctype_digit($configured_threshold)))
            || (int) $configured_threshold < 1) {
            echo '<h2>' . esc_html__('Statistics', 'askoria') . '</h2><div class="notice notice-error"><p>' .
                esc_html__('ASKORIA_MIN_GROUP_SIZE must be an integer greater than or equal to 1. Statistics remain hidden.', 'askoria') .
                '</p></div>';
            return;
        }
        $threshold = (int) $configured_threshold;

        global $wpdb;
        $max_id = $wpdb->get_var("SELECT MAX(id) FROM {$table}{$where}");
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Unable to determine which responses to include in statistics.', 'askoria'));
        }
        if ($max_id === null) {
            echo '<h2>' . esc_html__('Statistics', 'askoria') . '</h2><p>' . esc_html__('No responses match the filters.', 'askoria') . '</p>';
            return;
        }
        $snapshot_where = $where . ($where === '' ? ' WHERE ' : ' AND ') . 'id <= ' . (int) $max_id;
        $response_revisions = $wpdb->get_results(
            "SELECT DISTINCT survey_id, survey_version
            FROM {$table}{$snapshot_where}
            ORDER BY survey_id ASC, survey_version ASC",
            ARRAY_A
        );
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Unable to determine which response versions to aggregate.', 'askoria'));
        }
        $revisions = ASKORIA_Questions::all_revisions();
        if (is_wp_error($revisions)) {
            wp_die(esc_html($revisions->get_error_message()));
        }

        $groups = [];
        foreach ((array) $response_revisions as $response_revision) {
            $survey_id = (string) $response_revision['survey_id'];
            $version = (int) $response_revision['survey_version'];
            $group_key = $survey_id . "\0" . $version;
            $revision = $revisions[$survey_id][$version] ?? null;
            $groups[$group_key] = [
                'survey_id' => $survey_id,
                'version' => $version,
                'revision_available' => is_array($revision),
                'response_count' => 0,
                'summary' => is_array($revision) ? ASKORIA_Results::new_summary($revision) : null,
            ];
        }

        $last_id = 0;
        do {
            $rows = $wpdb->get_results(
                "SELECT id, survey_id, survey_version, answers
                FROM {$table}{$snapshot_where} AND id > {$last_id}
                ORDER BY id ASC
                LIMIT " . self::EXPORT_BATCH_SIZE,
                ARRAY_A
            );
            if ($wpdb->last_error !== '') {
                wp_die(esc_html__('Unable to read responses to calculate statistics.', 'askoria'));
            }
            foreach ((array) $rows as $row) {
                $survey_id = (string) $row['survey_id'];
                $version = (int) $row['survey_version'];
                $group_key = $survey_id . "\0" . $version;
                if (!isset($groups[$group_key])) {
                    continue;
                }
                if (!$groups[$group_key]['revision_available']) {
                    $groups[$group_key]['response_count']++;
                } else {
                    $answers = json_decode((string) $row['answers'], true);
                    if (!is_array($answers)) {
                        wp_die(esc_html__('A response contains invalid data and cannot be aggregated.', 'askoria'));
                    }
                    ASKORIA_Results::add_response($groups[$group_key]['summary'], $answers);
                }
                $last_id = (int) $row['id'];
            }
        } while (count((array) $rows) === self::EXPORT_BATCH_SIZE);

        echo '<h2>' . esc_html__('Statistics', 'askoria') . '</h2>';
        $visible_groups = 0;
        foreach ($groups as $group) {
            $response_count = $group['revision_available']
                ? $group['summary']['response_count']
                : $group['response_count'];
            if ($response_count < $threshold) {
                continue;
            }
            echo '<section><h3>' . esc_html($group['survey_id'] . ' — v' . $group['version']) . '</h3>';
            echo '<p>' . esc_html(sprintf(__('Responses included: %d.', 'askoria'), $response_count)) . '</p>';
            if (!$group['revision_available']) {
                echo '<p>' . esc_html__('The exact definition is unavailable; question statistics cannot be calculated.', 'askoria') . '</p></section>';
                $visible_groups++;
                continue;
            }

            $summary = ASKORIA_Results::finalize_summary($group['summary']);
            foreach ($summary['questions'] as $question) {
                echo '<h4>' . esc_html($question['label']) . '</h4>';
                if (ASKORIA_Results::is_group_suppressed($question, $threshold)) {
                    echo '<p>' . esc_html__('Statistics are hidden to respect the privacy threshold.', 'askoria') . '</p>';
                    continue;
                }

                echo '<p>' . esc_html(sprintf(__('Responses with a usable value: %d.', 'askoria'), $question['answered_count'])) . '</p>';
                if ($question['type'] === 'text' || $question['type'] === 'textarea') {
                    echo '<p>' . esc_html__('Number of non-empty text responses: ', 'askoria') .
                        esc_html((string) $question['answered_count']) . '</p>';
                } elseif ($question['type'] === 'scale') {
                    echo '<p>' . esc_html(sprintf(
                        __('Average: %1$s; observed range: %2$s–%3$s.', 'askoria'),
                        number_format((float) $question['average'], 2, '.', ''),
                        (string) $question['observed_range'][0],
                        (string) $question['observed_range'][1]
                    )) . '</p>';
                    $this->render_distribution_table(
                        array_map(
                            static fn($value, $data) => [
                                'label' => (string) $value,
                                'count' => $data['count'],
                                'percentage' => $data['percentage'],
                            ],
                            array_keys($question['scale_counts']),
                            array_values($question['scale_counts'])
                        ),
                        $question['answered_count']
                    );
                } else {
                    $this->render_distribution_table(
                        array_map(
                            static fn($option) => [
                                'label' => $option['label'],
                                'count' => $option['count'],
                                'percentage' => $option['percentage'],
                            ],
                            array_values($question['option_counts'])
                        ),
                        $question['answered_count']
                    );
                    if ($question['type'] === 'checkbox') {
                        echo '<p>' . esc_html__('Each percentage is the share of included responses that selected this option; multiple choices are allowed, so percentages may total more than 100%.', 'askoria') . '</p>';
                    }
                }
            }
            echo '</section>';
            $visible_groups++;
        }
        if ($visible_groups === 0) {
            echo '<p>' . esc_html__('No group meets the minimum privacy threshold.', 'askoria') . '</p>';
        }
    }

    private function render_distribution_table(array $items, int $denominator): void {
        echo '<table class="widefat striped"><caption>' .
            esc_html(sprintf(__('Percentages calculated from responses with a usable value (n=%d).', 'askoria'), $denominator)) .
            '</caption><thead><tr><th>' . esc_html__('Answer', 'askoria') . '</th><th>' . esc_html__('Count', 'askoria') . '</th><th>' . esc_html__('Percentage', 'askoria') . '</th><th aria-hidden="true">' . esc_html__('Distribution', 'askoria') . '</th></tr></thead><tbody>';
        foreach ($items as $item) {
            echo '<tr><th scope="row">' . esc_html($item['label']) . '</th>';
            echo '<td>' . esc_html((string) $item['count']) . '</td>';
            echo '<td>' . esc_html(number_format((float) $item['percentage'], 1, '.', '') . '%') . '</td>';
            $width = $denominator > 0 ? min(100, (float) $item['percentage']) : 0;
            echo '<td aria-hidden="true"><div style="background:#dcdcde;height:.8rem;max-width:100%"><span style="display:block;width:' .
                esc_attr((string) $width) . '%;height:.8rem;background:#2271b1"></span></div></td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    public function save_survey(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'askoria'));
        }
        check_admin_referer('askoria_save_survey', 'askoria_survey_nonce');

        $operation = isset($_POST['operation']) && is_string($_POST['operation'])
            ? sanitize_key(wp_unslash($_POST['operation']))
            : '';
        if (!in_array($operation, ['create', 'edit'], true)) {
            wp_die(esc_html__('Invalid survey operation.', 'askoria'), 400);
        }

        $yaml = isset($_POST['definition_yaml']) && is_string($_POST['definition_yaml'])
            ? wp_unslash($_POST['definition_yaml'])
            : '';
        $original_id = null;
        if ($operation === 'edit') {
            $original_id = isset($_POST['original_id']) && is_string($_POST['original_id'])
                ? sanitize_key(wp_unslash($_POST['original_id']))
                : '';
            if ($original_id === '') {
                wp_die(esc_html__('The survey identifier to edit is missing.', 'askoria'), 400);
            }
        }
        $saved = ASKORIA_Questions::save($yaml, $original_id);
        if (is_wp_error($saved)) {
            $editor_key = $operation === 'create' ? 'create' : 'edit:' . $original_id;
            set_transient($this->editor_transient_key($editor_key), [
                'yaml' => $yaml,
                'error' => $saved->get_error_message(),
            ], 5 * MINUTE_IN_SECONDS);
            $args = ['page' => 'askoria-results', 'survey_editor' => $operation === 'create' ? 'new' : 'edit'];
            if ($original_id !== null) {
                $args['survey_id'] = $original_id;
            }
            wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
            exit;
        }

        wp_safe_redirect(add_query_arg(['page' => 'askoria-results', 'survey_saved' => '1'], admin_url('admin.php')));
        exit;
    }

    public function export_csv(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'askoria'));
        }
        check_admin_referer('askoria_export_csv');

        global $wpdb;
        $table = $wpdb->prefix . 'askoria_submissions';
        $filters = $this->response_filter_context($table, $_GET);
        if (is_wp_error($filters)) {
            wp_die(esc_html($filters->get_error_message()), '', ['response' => 400]);
        }
        $where = $this->response_where($filters);
        $max_id = $wpdb->get_var("SELECT MAX(id) FROM {$table}{$where}");
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Unable to determine the scope of responses to export.', 'askoria'));
        }
        $snapshot_where = $where . ($where === '' ? ' WHERE ' : ' AND ') . 'id <= ' . (int) $max_id;

        $response_revisions = $wpdb->get_results(
            "SELECT DISTINCT survey_id, survey_version
            FROM {$table}{$snapshot_where}
            ORDER BY survey_id ASC, survey_version ASC",
            ARRAY_A
        );
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Unable to determine which versions to export.', 'askoria'));
        }
        $revisions = ASKORIA_Questions::all_revisions();
        if (is_wp_error($revisions)) {
            wp_die(esc_html($revisions->get_error_message()));
        }
        $schema = ASKORIA_Results::csv_schema(
            (array) $response_revisions,
            $revisions
        );
        if (is_wp_error($schema)) {
            wp_die(esc_html($schema->get_error_message()));
        }

        $stream = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($stream === false) {
            wp_die(esc_html__('Unable to prepare the CSV download.', 'askoria'));
        }
        if (fwrite($stream, "\xEF\xBB\xBF") === false
            || !ASKORIA_Results::write_csv_row($stream, $schema['headers'])) {
            fclose($stream);
            wp_die(esc_html__('Unable to prepare the CSV download.', 'askoria'));
        }

        $last_id = 0;
        if ($max_id !== null) {
            do {
                $batch_where = $snapshot_where . ' AND id > ' . $last_id;
                $export_columns = 'id, survey_id, survey_version, submitted_at, answers';
                $rows = $wpdb->get_results(
                    "SELECT {$export_columns}
                    FROM {$table}{$batch_where}
                    ORDER BY id ASC
                    LIMIT " . self::EXPORT_BATCH_SIZE,
                    ARRAY_A
                );
                if ($wpdb->last_error !== '') {
                    fclose($stream);
                    wp_die(esc_html__('Unable to read responses for export.', 'askoria'));
                }

                foreach ((array) $rows as $row) {
                    $line = ASKORIA_Results::csv_data_row(
                        $row,
                        $schema['columns'],
                        $revisions
                    );
                    if (is_wp_error($line)) {
                        fclose($stream);
                        wp_die(esc_html($line->get_error_message()));
                    }
                    if (!ASKORIA_Results::write_csv_row($stream, $line)) {
                        fclose($stream);
                        wp_die(esc_html__('An error occurred while generating the CSV.', 'askoria'));
                    }
                    $last_id = (int) $row['id'];
                }
            } while (count((array) $rows) === self::EXPORT_BATCH_SIZE);
        }
        if (rewind($stream) === false) {
            fclose($stream);
            wp_die(esc_html__('Unable to finalize the CSV download.', 'askoria'));
        }

        $filename = 'askoria-responses-' . gmdate('Y-m-d');
        if ($filters['survey_id'] !== '') {
            $filename .= '-' . $filters['survey_id'];
            if ($filters['version'] !== null) {
                $filename .= '-v' . $filters['version'];
            }
        }
        $filename .= '.csv';
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        if (fpassthru($stream) === false) {
            fclose($stream);
            wp_die(esc_html__('An error occurred while sending the CSV.', 'askoria'));
        }
        fclose($stream);
        exit;
    }

    private function editor_transient_key(string $editor): string {
        return 'askoria_survey_editor_' . get_current_user_id() . '_' . hash('sha256', $editor);
    }

    private function new_survey_template(): string {
        $quote = static fn(string $value): string => "'" . str_replace("'", "''", $value) . "'";
        return implode("\n", [
            'survey_id: new-survey',
            'version: 1',
            'title: ' . $quote(__('New survey', 'askoria')),
            'description: ' . $quote(__('Survey description.', 'askoria')),
            'pages:',
            '  - id: first-page',
            '    title: ' . $quote(__('First page', 'askoria')),
            '    questions:',
            '      - key: first_question',
            '        label: ' . $quote(__('Your question', 'askoria')),
            '        type: text',
            '        required: false',
        ]);
    }
}
