<?php
define('ABSPATH', '/');
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);
define('ASKORIA_PATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

class TestWpDie extends RuntimeException {}

class WP_Error {
    private $message;

    public function __construct(string $code, string $message) {
        $this->message = $message;
    }

    public function get_error_message(): string {
        return $this->message;
    }
}

$test_locale = 'en_US';
$test_translations = [];
$test_options = [];
$test_transients = [];

function __($message, $domain = null) {
    global $test_locale, $test_translations;
    return $test_translations[$test_locale][$message] ?? $message;
}

function _n($single, $plural, $number, $domain = null) {
    return __($number === 1 ? $single : $plural, $domain);
}

function get_option(string $option, $default = false) {
    global $test_options;
    return $test_options[$option] ?? $default;
}

function get_locale(): string {
    global $test_locale;
    return $test_locale;
}

function wp_die($message = '', $title = '', $args = []): void {
    throw new TestWpDie((string) $message);
}

$test_current_user_can = true;
$test_nonce_valid = true;
$test_checked_capability = '';
$test_nonce_action = '';

function current_user_can(string $capability): bool {
    global $test_current_user_can, $test_checked_capability;
    $test_checked_capability = $capability;
    return $test_current_user_can;
}

function check_admin_referer(string $action, string $query_arg = '_wpnonce'): void {
    global $test_nonce_valid, $test_nonce_action;
    $test_nonce_action = $action;
    if (!$test_nonce_valid) {
        wp_die('Nonce verification failed.');
    }
}

function is_wp_error($value): bool {
    return $value instanceof WP_Error;
}

function wp_unslash($value) {
    if (is_array($value)) {
        return array_map('wp_unslash', $value);
    }
    return is_string($value) ? stripslashes($value) : $value;
}

function sanitize_text_field($value): string {
    return trim(strip_tags($value));
}

function sanitize_textarea_field($value): string {
    return trim(strip_tags($value));
}

function current_time($type, $gmt = false): string {
    return '2025-01-01 00:00:00';
}

function wp_enqueue_style(...$args): void {}

function wp_enqueue_script(...$args): void {}

function shortcode_atts(array $pairs, array $atts, string $shortcode = ''): array {
    return array_merge($pairs, $atts);
}

function sanitize_key($value): string {
    return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string) $value));
}

function absint($value): int {
    return abs((int) $value);
}

function sanitize_html_class($class): string {
    return preg_replace('/[^A-Za-z0-9_-]/', '', (string) $class);
}

function esc_html__($message, $domain = null): string {
    return __($message, $domain);
}

function esc_attr__($message, $domain = null): string {
    return __($message, $domain);
}

function esc_html($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function esc_attr($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function esc_url($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function admin_url(string $path = ''): string {
    return 'http://example.test/wp-admin/' . ltrim($path, '/');
}

function add_query_arg(array $args, string $url): string {
    return $url . '?' . http_build_query($args);
}

function wp_nonce_url(string $url, string $action): string {
    return $url . '&_wpnonce=test-nonce';
}

function wp_nonce_field(string $action, string $name): void {
    echo '<input type="hidden" name="' . esc_attr($name) . '" value="test-nonce">';
}

function disabled($disabled, $current = true, $echo = true): string {
    $attribute = $disabled ? 'disabled="disabled"' : '';
    if ($echo) {
        echo $attribute;
    }
    return $attribute;
}

function checked($checked, $current = true, $echo = true): string {
    $attribute = $checked ? 'checked="checked"' : '';
    if ($echo) {
        echo $attribute;
    }
    return $attribute;
}

function selected($selected, $current = true, $echo = true): string {
    $attribute = (string) $selected === (string) $current ? 'selected="selected"' : '';
    if ($echo) {
        echo $attribute;
    }
    return $attribute;
}

function get_transient(string $key) {
    global $test_transients;
    return $test_transients[$key] ?? false;
}

function set_transient(string $key, $value, int $expiration = 0): bool {
    global $test_transients;
    $test_transients[$key] = $value;
    return true;
}

function wp_json_encode($value, int $flags = 0) {
    return json_encode($value, $flags);
}

function wp_generate_password($length, $special_chars = true, $extra_special_chars = false): string {
    return str_repeat('a', $length);
}

function wp_salt($scheme = 'auth'): string {
    return 'test-only-secret';
}

class FakeWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $rows = [];
    public array $revisions = [];
    public array $submissions = [];
    public array $tables = [];
    public bool $legacy_table_exists = false;
    private ?array $transaction_state = null;

    public function prepare(string $query, ...$args): string {
        foreach ($args as $argument) {
            $placeholder = is_int($argument) ? '%d' : '%s';
            $replacement = $placeholder === '%d'
                ? (string) $argument
                : "'" . addslashes((string) $argument) . "'";
            $query = preg_replace('/' . preg_quote($placeholder, '/') . '/', $replacement, $query, 1);
        }
        return $query;
    }

    public function get_results(string $query, $output = null): array {
        $this->last_error = '';
        if (str_contains($query, 'askoria_submissions')) {
            if (str_contains($query, 'SELECT DISTINCT survey_id, survey_version')) {
                $pairs = [];
                foreach ($this->filtered_submissions($query) as $submission) {
                    $pair = $submission['survey_id'] . "\0" . $submission['survey_version'];
                    $pairs[$pair] = [
                        'survey_id' => $submission['survey_id'],
                        'survey_version' => $submission['survey_version'],
                    ];
                }
                $results = array_values($pairs);
                return $output === ARRAY_A
                    ? $results
                    : array_map(static fn($row) => (object) $row, $results);
            }
            if (str_contains($query, 'SELECT DISTINCT survey_id')) {
                $survey_ids = array_values(array_unique(array_column($this->submissions, 'survey_id')));
                sort($survey_ids);
                $results = array_map(static fn($survey_id) => ['survey_id' => $survey_id], $survey_ids);
                return $output === ARRAY_A
                    ? $results
                    : array_map(static fn($row) => (object) $row, $results);
            }
            if (str_contains($query, 'SELECT DISTINCT survey_version')) {
                preg_match("/WHERE survey_id = '([^']+)'/", $query, $matches);
                $survey_id = $matches[1] ?? '';
                $versions = [];
                foreach ($this->submissions as $submission) {
                    if ($submission['survey_id'] === $survey_id) {
                        $versions[(int) $submission['survey_version']] = true;
                    }
                }
                $versions = array_keys($versions);
                sort($versions);
                $results = array_map(static fn($version) => ['survey_version' => $version], $versions);
                return $output === ARRAY_A
                    ? $results
                    : array_map(static fn($row) => (object) $row, $results);
            }
            $results = $this->filtered_submissions($query);
            if (preg_match('/LIMIT (\\d+) OFFSET (\\d+)/', $query, $matches)) {
                $results = array_slice($results, (int) $matches[2], (int) $matches[1]);
            } elseif (preg_match('/LIMIT (\\d+)/', $query, $matches)) {
                $results = array_slice($results, 0, (int) $matches[1]);
            }
            return $output === ARRAY_A
                ? $results
                : array_map(static fn($row) => (object) $row, $results);
        }
        if (str_contains($query, 'askoria_survey_revisions')) {
            $results = [];
            foreach ($this->revisions as $survey_id => $versions) {
                foreach ($versions as $version => $revision) {
                    $results[] = (object) [
                        'survey_id' => $survey_id,
                        'version' => $version,
                        'definition_yaml' => $revision['definition_yaml'],
                    ];
                }
            }
            return $results;
        }

        return array_map(static fn($id, $row) => (object) [
            'survey_id' => $id,
            'definition_yaml' => $row['definition_yaml'],
        ], array_keys($this->rows), array_values($this->rows));
    }

    public function get_col(string $query): array {
        $this->last_error = '';
        return $this->tables;
    }

    public function esc_like(string $text): string {
        return addcslashes($text, '_%\\');
    }

    public function get_var(string $query) {
        $this->last_error = '';
        if (str_starts_with($query, 'SHOW TABLES LIKE')
            && str_contains($query, 'ecv')
            && str_contains($query, 'submissions')) {
            return $this->legacy_table_exists ? 'wp_ecv_submissions' : null;
        }
        if (str_contains($query, 'askoria_submissions') && str_starts_with($query, 'SELECT COUNT(*)')) {
            return count($this->filtered_submissions($query));
        }
        if (str_contains($query, 'askoria_submissions') && str_starts_with($query, 'SELECT MAX(id)')) {
            $ids = array_column($this->filtered_submissions($query), 'id');
            return $ids ? max($ids) : null;
        }
        if (str_contains($query, 'MAX(version)')) {
            preg_match("/WHERE survey_id = '([^']+)'/", $query, $matches);
            $versions = $this->revisions[$matches[1] ?? ''] ?? [];
            return $versions ? max(array_keys($versions)) : null;
        }
        if (preg_match("/WHERE survey_id = '([^']+)'/", $query, $matches)) {
            $survey_id = $matches[1];
            if (str_contains($query, 'askoria_survey_revisions')
                && preg_match('/AND version = (\\d+)/', $query, $version_matches)) {
                return $this->revisions[$survey_id][(int) $version_matches[1]]['definition_yaml'] ?? null;
            }
            $row = $this->rows[$survey_id] ?? null;
            if (str_starts_with($query, 'SELECT definition_yaml')) {
                return $row['definition_yaml'] ?? null;
            }
            if (str_starts_with($query, 'SELECT survey_id')) {
                return $row === null ? null : $survey_id;
            }
        }
        return null;
    }

    private function filtered_submissions(string $query): array {
        $rows = $this->submissions;
        if (preg_match("/survey_id = '([^']+)'/", $query, $matches)) {
            $survey_id = $matches[1];
            $rows = array_values(array_filter(
                $rows,
                static fn($row) => $row['survey_id'] === $survey_id
            ));
        }
        if (preg_match('/survey_version = (\\d+)/', $query, $matches)) {
            $version = (int) $matches[1];
            $rows = array_values(array_filter(
                $rows,
                static fn($row) => (int) $row['survey_version'] === $version
            ));
        }
        if (preg_match('/id <= (\\d+)/', $query, $matches)) {
            $max_id = (int) $matches[1];
            $rows = array_values(array_filter(
                $rows,
                static fn($row) => (int) $row['id'] <= $max_id
            ));
        }
        if (preg_match('/id > (\\d+)/', $query, $matches)) {
            $last_id = (int) $matches[1];
            $rows = array_values(array_filter(
                $rows,
                static fn($row) => (int) $row['id'] > $last_id
            ));
        }
        $ascending_ids = str_contains($query, 'ORDER BY id ASC');
        usort($rows, static function ($left, $right) use ($ascending_ids): int {
            if ($ascending_ids) {
                return (int) ($left['id'] ?? 0) <=> (int) ($right['id'] ?? 0);
            }
            return [$right['submitted_at'] ?? '', (int) ($right['id'] ?? 0)]
                <=> [$left['submitted_at'] ?? '', (int) ($left['id'] ?? 0)];
        });
        return $rows;
    }

    public function insert(string $table, array $data, array $formats = []) {
        $this->last_error = '';
        if (str_ends_with($table, 'askoria_survey_revisions')) {
            $survey_id = $data['survey_id'];
            $version = (int) $data['version'];
            if (isset($this->revisions[$survey_id][$version])) {
                $this->last_error = 'Duplicate survey revision';
                return false;
            }
            $this->revisions[$survey_id][$version] = $data;
            return 1;
        }
        if (str_ends_with($table, 'askoria_surveys')) {
            $survey_id = $data['survey_id'];
            if (isset($this->rows[$survey_id])) {
                $this->last_error = 'Duplicate survey';
                return false;
            }
            $this->rows[$survey_id] = $data;
            return 1;
        }
        return false;
    }

    public function update(string $table, array $data, array $where, array $formats = [], array $where_formats = []): int {
        $this->last_error = '';
        $survey_id = $where['survey_id'];
        if (!isset($this->rows[$survey_id])) {
            return 0;
        }
        $this->rows[$survey_id] = array_merge($this->rows[$survey_id], $data);
        return 1;
    }

    public function query(string $query) {
        $this->last_error = '';
        if ($query === 'START TRANSACTION') {
            $this->transaction_state = [$this->rows, $this->revisions];
            return 1;
        }
        if ($query === 'COMMIT') {
            $this->transaction_state = null;
            return 1;
        }
        if ($query === 'ROLLBACK') {
            if ($this->transaction_state !== null) {
                [$this->rows, $this->revisions] = $this->transaction_state;
                $this->transaction_state = null;
            }
            return 1;
        }
        return false;
    }
}

require_once __DIR__ . '/../includes/class-askoria-questions.php';
require_once __DIR__ . '/../includes/class-askoria-results.php';
require_once __DIR__ . '/../includes/class-askoria-public.php';
require_once __DIR__ . '/../includes/class-askoria-activator.php';
require_once __DIR__ . '/../includes/class-askoria-admin.php';

function expect(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function invoke_private(object $object, string $method_name, array &$arguments) {
    $method = new ReflectionMethod($object, $method_name);
    $method->setAccessible(true);
    return $method->invokeArgs($object, $arguments);
}

$yaml = <<<'YAML'
survey_id: cadre-vie
version: 2
title: Test survey
description: Survey fixture used by the test suite
pages:
  - id: first
    title: First page
    questions:
      - key: commune_type
        label: Municipality type
        type: radio
        required: true
        options:
          - value: urban
            label: Urban
          - value: rural
            label: Rural
  - id: second
    title: Second page
    questions:
      - key: age
        label: Age
        type: text
        required: false
  - id: third
    title: Third page
    questions:
      - key: transport
        label: Transport
        type: checkbox
        required: false
        options:
          - value: car
            label: Car
          - value: transit
            label: Public transport
  - id: fourth
    title: Fourth page
    questions:
      - key: comment
        label: Comment
        type: textarea
        required: false
  - id: fifth
    title: Final page
    questions:
      - key: contact
        label: Contact preference
        type: radio
        required: true
        options:
          - value: yes
            label: Yes
          - value: no
            label: No
      - key: follow_up
        label: Follow-up
        type: text
        required: false
        visible_when:
          question: contact
          equals: yes
YAML;
$survey = ASKORIA_Questions::decode($yaml);
expect(!is_wp_error($survey), 'The inline survey fixture should validate.');
expect(count($survey['pages']) === 5, 'The survey fixture should contain five pages.');
expect($survey['version'] === 2, 'The survey fixture should use version 2.');
$test_translations = [
    'fr_FR' => [
        'Surveys' => 'Sondages',
        'Page %d of %d' => 'Page %d sur %d',
        'Please confirm the submission of your responses.' => 'Veuillez confirmer l’envoi de vos réponses.',
        'Allowed number of selections: %1$d to %2$d.' => 'Nombre de sélections autorisé : de %1$d à %2$d.',
        'The answer to "%2$s" must include at least %1$d option.' => 'La réponse à « %2$s » doit inclure au moins %1$d option.',
        'The answer to "%2$s" must include at least %1$d options.' => 'La réponse à « %2$s » doit inclure au moins %1$d options.',
        'The answer to "%2$s" may include no more than %1$d option.' => 'La réponse à « %2$s » ne peut pas inclure plus de %1$d option.',
        'The answer to "%2$s" may include no more than %1$d options.' => 'La réponse à « %2$s » ne peut pas inclure plus de %1$d options.',
    ],
    'pl_PL' => [
        'Surveys' => 'Ankiety',
        'Page %d of %d' => 'Strona %d z %d',
        'Please confirm the submission of your responses.' => 'Potwierdź przesłanie odpowiedzi.',
        'Allowed number of selections: %1$d to %2$d.' => 'Dozwolona liczba zaznaczeń: od %1$d do %2$d.',
        'The answer to "%2$s" must include at least %1$d option.' => 'Odpowiedź na pytanie „%2$s” musi zawierać co najmniej %1$d opcję.',
        'The answer to "%2$s" must include at least %1$d options.' => 'Odpowiedź na pytanie „%2$s” musi zawierać co najmniej %1$d opcji.',
        'The answer to "%2$s" may include no more than %1$d option.' => 'Odpowiedź na pytanie „%2$s” może zawierać najwyżej %1$d opcję.',
        'The answer to "%2$s" may include no more than %1$d options.' => 'Odpowiedź na pytanie „%2$s” może zawierać najwyżej %1$d opcji.',
        'New survey' => 'Nowa ankieta',
        'Survey description.' => 'Opis ankiety.',
        'First page' => 'Pierwsza strona',
        'Your question' => 'Twoje pytanie',
    ],
];
$test_locale = 'pl_PL';
expect(esc_html__('Surveys', 'askoria') === 'Ankiety', 'Mocked Polish locale should translate admin messages.');
expect(
    $survey['title'] === 'Test survey',
    'Survey YAML content should remain authored and unchanged by the active locale.'
);
$test_locale = 'fr_FR';
expect(__('Surveys', 'askoria') === 'Sondages', 'Mocked French locale should retain the French interface.');
$test_locale = 'de_DE';
expect(__('Surveys', 'askoria') === 'Surveys', 'Unsupported locales should fall back to English source strings.');
$test_locale = 'en_US';
$default_survey_yaml = file_get_contents(ASKORIA_PATH . 'surveys/cadre-vie.yaml');
$polish_survey_yaml = file_get_contents(ASKORIA_PATH . 'surveys/cadre-vie-pl.yaml');
$default_survey = ASKORIA_Questions::decode($default_survey_yaml);
$polish_survey = ASKORIA_Questions::decode($polish_survey_yaml);
expect(
    is_array($default_survey)
        && $default_survey['survey_id'] === 'cadre-vie'
        && is_array($polish_survey)
        && $polish_survey['survey_id'] === 'cadre-vie-pl',
    'The existing default survey ID should remain unchanged and the Polish survey should use its separate stable ID.'
);
$question_shape = static fn(array $question): array => [
    'key' => $question['key'],
    'type' => $question['type'],
    'required' => $question['required'],
    'min' => $question['min'] ?? null,
    'max' => $question['max'] ?? null,
    'max_length' => $question['max_length'] ?? null,
    'visible_when' => $question['visible_when'] ?? null,
    'option_values' => array_column($question['options'] ?? [], 'value'),
];
$survey_shape = static fn(array $definition): array => array_map(
    static fn(array $page): array => [
        'id' => $page['id'],
        'questions' => array_map($question_shape, $page['questions']),
    ],
    $definition['pages']
);
expect(
    $survey_shape($default_survey) === $survey_shape($polish_survey),
    'The Polish survey should preserve page/question identities, validation rules, conditions, and option values.'
);
$legacy_email_yaml = str_replace('survey_id: cadre-vie', 'survey_id: legacy-email', $yaml)
    . "\nemail:\n  label: Legacy email\n  required: true\n";
$legacy_email_survey = ASKORIA_Questions::decode($legacy_email_yaml);
expect(
    !is_wp_error($legacy_email_survey) && !array_key_exists('email', $legacy_email_survey),
    'Legacy email settings should be ignored when loading a survey definition.'
);

$compact_options_yaml = <<<'YAML'
survey_id: compact-options
version: 1
title: Compact options
description: Compact option validation fixture
pages:
  - id: first-page
    title: First page
    questions:
      - key: contact
        label: Contact me?
        type: radio
        required: true
        options:
          - value: yes
            label: 'Yes, please contact me'
          - value: no
            label: 'No, do not contact me'
      - key: topics
        label: Topics
        type: checkbox
        required: false
        visible_when:
          question: contact
          equals: yes
        options:
          - value: option_1
            label: 'A very long option label that should not be stored in responses'
          - value: option_2
            label: 'Another long option label'
YAML;
$compact_survey = ASKORIA_Questions::decode($compact_options_yaml);
expect(!is_wp_error($compact_survey), 'Explicit value-label options should validate.');
expect(
    $compact_survey['pages'][0]['questions'][0]['options'][0]['value'] === 'yes',
    'Validated options should retain their stable values.'
);
$common_identifiers_yaml = str_replace(
    [
        'survey_id: compact-options',
        'id: first-page',
        'key: contact',
        'key: topics',
        'value: yes',
        'value: no',
        'question: contact',
        'equals: yes',
        'value: option_2',
    ],
    [
        'survey_id: 1_compact--options_',
        'id: first-page_1',
        'key: 3_contact-key',
        'key: topics_1',
        'value: 4_yes-option',
        'value: no-1',
        'question: 3_contact-key',
        'equals: 4_yes-option',
        'value: option-2',
    ],
    $compact_options_yaml
);
$common_identifiers_survey = ASKORIA_Questions::decode($common_identifiers_yaml);
expect(
    !is_wp_error($common_identifiers_survey)
        && $common_identifiers_survey['survey_id'] === '1_compact--options_'
        && $common_identifiers_survey['pages'][0]['id'] === 'first-page_1'
        && $common_identifiers_survey['pages'][0]['questions'][0]['key'] === '3_contact-key'
        && $common_identifiers_survey['pages'][0]['questions'][0]['options'][0]['value'] === '4_yes-option'
        && $common_identifiers_survey['pages'][0]['questions'][1]['options'][1]['value'] === 'option-2',
    'All identifier fields should accept the common lowercase, digit, hyphen, and underscore pattern.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('survey_id: compact-options', 'survey_id: ', $compact_options_yaml))),
    'Empty survey IDs must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('id: first-page', 'id: _first-page', $compact_options_yaml))),
    'Page IDs beginning with a separator must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('key: contact', 'key: _contact', $compact_options_yaml))),
    'Question keys beginning with a separator must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('value: yes', 'value: _yes', $compact_options_yaml))),
    'Option values beginning with a separator must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('survey_id: compact-options', 'survey_id: Compact-options', $compact_options_yaml))),
    'Uppercase identifiers must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('survey_id: compact-options', 'survey_id: "compact-options\\n"', $compact_options_yaml))),
    'Identifiers with trailing newlines must be rejected.'
);
$duplicate_question_key_yaml = str_replace('key: topics', 'key: contact', $compact_options_yaml);
expect(
    is_wp_error(ASKORIA_Questions::decode($duplicate_question_key_yaml)),
    'Question key uniqueness must remain enforced with the common pattern.'
);
$duplicate_page_id_yaml = $compact_options_yaml . "\n  - id: first-page\n    title: Duplicate page\n    questions: []\n";
expect(
    is_wp_error(ASKORIA_Questions::decode($duplicate_page_id_yaml)),
    'Page ID uniqueness must remain enforced with the common pattern.'
);
$bounded_options_yaml = str_replace(
    "        required: false\n        visible_when:",
    "        required: false\n        min: 1\n        max: 2\n        visible_when:",
    $compact_options_yaml
);
$bounded_survey = ASKORIA_Questions::decode($bounded_options_yaml);
expect(!is_wp_error($bounded_survey), 'Valid checkbox selection limits should be accepted.');
expect(
    ASKORIA_Questions::checkbox_selection_limits($bounded_survey['pages'][0]['questions'][1])
        === ['min' => 1, 'max' => 2],
    'Checkbox selection limits should resolve to their configured values.'
);
$max_only_yaml = str_replace(
    "        required: false\n        visible_when:",
    "        required: false\n        max: 1\n        visible_when:",
    $compact_options_yaml
);
$max_only_survey = ASKORIA_Questions::decode($max_only_yaml);
expect(
    !is_wp_error($max_only_survey)
        && ASKORIA_Questions::checkbox_selection_limits($max_only_survey['pages'][0]['questions'][1])
            === ['min' => 0, 'max' => 1],
    'Either checkbox limit may be configured independently.'
);
$min_only_yaml = str_replace("        max: 2\n", '', $bounded_options_yaml);
$min_only_survey = ASKORIA_Questions::decode($min_only_yaml);
expect(
    !is_wp_error($min_only_survey)
        && ASKORIA_Questions::checkbox_selection_limits($min_only_survey['pages'][0]['questions'][1])
            === ['min' => 1, 'max' => 2],
    'An omitted maximum should default to the number of options.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('min: 1', 'min: 2', $bounded_options_yaml))),
    'An explicit minimum equal to the option count must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('min: 1', 'min: -1', $bounded_options_yaml))),
    'A negative checkbox minimum must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('min: 1', 'min: 1.5', $bounded_options_yaml))),
    'A non-integer checkbox minimum must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('max: 2', 'max: 0', $bounded_options_yaml))),
    'A maximum below the effective minimum must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('max: 2', 'max: 3', $bounded_options_yaml))),
    'A maximum greater than the option count must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('max: 2', 'max: -1', $bounded_options_yaml))),
    'A negative checkbox maximum must be rejected.'
);
expect(
    is_wp_error(ASKORIA_Questions::decode(str_replace('max: 2', 'max: 1.5', $bounded_options_yaml))),
    'A non-integer checkbox maximum must be rejected.'
);
$zero_range_yaml = str_replace(
    ['min: 1', 'max: 2'],
    ['min: 0', 'max: 0'],
    $bounded_options_yaml
);
expect(!is_wp_error(ASKORIA_Questions::decode($zero_range_yaml)), 'An optional checkbox may allow zero selections only.');
$required_zero_yaml = str_replace(
    ['required: false', 'min: 1'],
    ['required: true', 'min: 0'],
    $bounded_options_yaml
);
expect(
    is_wp_error(ASKORIA_Questions::decode($required_zero_yaml)),
    'A required checkbox may not explicitly set its minimum to zero.'
);
$legacy_single_option_survey = $survey;
$legacy_single_option_survey['pages'][2]['questions'][0]['required'] = true;
$legacy_single_option_survey['pages'][2]['questions'][0]['options'] = array_slice(
    $legacy_single_option_survey['pages'][2]['questions'][0]['options'],
    0,
    1
);
$definition_validator = new ReflectionMethod(ASKORIA_Questions::class, 'validate');
$definition_validator->setAccessible(true);
expect(
    $definition_validator->invoke(null, $legacy_single_option_survey) === null,
    'Existing required checkbox questions with one option must remain valid when limits are omitted.'
);
expect(
    ASKORIA_Questions::checkbox_selection_limits($legacy_single_option_survey['pages'][2]['questions'][0])
        === ['min' => 1, 'max' => 1],
    'Omitted limits should preserve the existing required behavior.'
);
$legacy_options_yaml = str_replace(
    "          - value: yes\n            label: 'Yes, please contact me'\n          - value: no\n            label: 'No, do not contact me'",
    "          - 'Yes, please contact me'\n          - 'No, do not contact me'",
    $compact_options_yaml
);
expect(is_wp_error(ASKORIA_Questions::decode($legacy_options_yaml)), 'String-only legacy options must be rejected.');
$duplicate_option_yaml = str_replace('value: option_2', 'value: option_1', $compact_options_yaml);
expect(is_wp_error(ASKORIA_Questions::decode($duplicate_option_yaml)), 'Duplicate values within a question must be rejected.');
$invalid_option_yaml = str_replace('value: option_1', 'value: _option_1', $compact_options_yaml);
expect(is_wp_error(ASKORIA_Questions::decode($invalid_option_yaml)), 'Malformed option values must be rejected.');
$empty_option_label_yaml = str_replace("label: 'Another long option label'", "label: ''", $compact_options_yaml);
expect(is_wp_error(ASKORIA_Questions::decode($empty_option_label_yaml)), 'Empty option labels must be rejected.');

$public = new ASKORIA_Public();
$required_legacy_question = $legacy_single_option_survey['pages'][2]['questions'][0];
$required_legacy_data = ['answers' => []];
$_POST = [];
$required_legacy_args = [[$required_legacy_question], &$required_legacy_data, true];
$required_legacy_errors = invoke_private($public, 'capture_page_answers', $required_legacy_args);
expect(
    $required_legacy_errors['transport'] === 'The question "Transport" is required.',
    'An existing required checkbox without limits must keep its required-answer feedback.'
);
$bounded_question = $bounded_survey['pages'][0]['questions'][1];
$under_min_data = ['answers' => ['contact' => 'yes']];
$_POST = [];
$under_min_args = [[$bounded_question], &$under_min_data, true];
$under_min_errors = invoke_private($public, 'capture_page_answers', $under_min_args);
expect(
    isset($under_min_errors['topics'])
        && str_contains($under_min_errors['topics'], 'at least 1 option'),
    'Page validation must reject checkbox answers below the minimum with specific feedback.'
);
$test_locale = 'pl_PL';
$localized_under_min_data = ['answers' => ['contact' => 'yes']];
$_POST = [];
$localized_under_min_args = [[$bounded_question], &$localized_under_min_data, true];
$localized_under_min_errors = invoke_private($public, 'capture_page_answers', $localized_under_min_args);
expect(
    str_contains($localized_under_min_errors['topics'], 'co najmniej 1 opcję'),
    'Minimum-selection feedback should use the active locale.'
);
$test_locale = 'en_US';

$within_bounds_data = ['answers' => ['contact' => 'yes']];
$_POST = ['topics' => ['option_1']];
$within_bounds_args = [[$bounded_question], &$within_bounds_data, true];
$within_bounds_errors = invoke_private($public, 'capture_page_answers', $within_bounds_args);
expect(!$within_bounds_errors, 'Page validation must accept checkbox answers within the configured range.');

$max_one_question = $bounded_question;
$max_one_question['min'] = 0;
$max_one_question['max'] = 1;
$over_max_data = ['answers' => ['contact' => 'yes']];
$_POST = ['topics' => ['option_1', 'option_2']];
$over_max_args = [[$max_one_question], &$over_max_data, true];
$over_max_errors = invoke_private($public, 'capture_page_answers', $over_max_args);
expect(
    isset($over_max_errors['topics'])
        && str_contains($over_max_errors['topics'], 'no more than 1 option'),
    'Page validation must reject checkbox answers above the maximum with specific feedback.'
);

$render_bounded_args = [$bounded_question, ['option_1'], '', ['contact' => 'yes']];
ob_start();
invoke_private($public, 'render_question', $render_bounded_args);
$rendered_bounded_question = ob_get_clean();
expect(
    str_contains($rendered_bounded_question, 'Allowed number of selections: 1 to 2.')
        && str_contains($rendered_bounded_question, 'askoria-topics-selection-limits'),
    'Checkbox selection limits should be shown and associated with the inputs.'
);
$test_locale = 'pl_PL';
ob_start();
invoke_private($public, 'render_question', $render_bounded_args);
$rendered_polish_bounded_question = ob_get_clean();
expect(
    str_contains($rendered_polish_bounded_question, 'Dozwolona liczba zaznaczeń: od 1 do 2.'),
    'The checkbox selection instruction should use the active locale.'
);
$test_locale = 'en_US';

$complete_under_min_data = ['answers' => ['contact' => 'yes', 'topics' => []]];
$complete_under_min_args = [&$bounded_survey, &$complete_under_min_data];
[$complete_under_min_step, $complete_under_min_errors] = invoke_private(
    $public,
    'validate_complete_answers',
    $complete_under_min_args
);
expect(
    $complete_under_min_step === 1 && isset($complete_under_min_errors['topics']),
    'Final validation must reject checkbox answers below the minimum.'
);
$complete_within_bounds_data = ['answers' => ['contact' => 'yes', 'topics' => ['option_1']]];
$complete_within_bounds_args = [&$bounded_survey, &$complete_within_bounds_data];
[$complete_within_bounds_step, $complete_within_bounds_errors] = invoke_private(
    $public,
    'validate_complete_answers',
    $complete_within_bounds_args
);
expect(
    $complete_within_bounds_step === null && !$complete_within_bounds_errors,
    'Final validation must accept checkbox answers within the configured range.'
);
$max_one_survey_yaml = str_replace(
    ['min: 1', 'max: 2'],
    ['min: 0', 'max: 1'],
    $bounded_options_yaml
);
$max_one_survey = ASKORIA_Questions::decode($max_one_survey_yaml);
$complete_over_max_data = ['answers' => ['contact' => 'yes', 'topics' => ['option_1', 'option_2']]];
$complete_over_max_args = [&$max_one_survey, &$complete_over_max_data];
[$complete_over_max_step, $complete_over_max_errors] = invoke_private(
    $public,
    'validate_complete_answers',
    $complete_over_max_args
);
expect(
    $complete_over_max_step === 1 && isset($complete_over_max_errors['topics']),
    'Final validation must reject checkbox answers above the maximum.'
);

$bad_condition = str_replace('question: contact', 'question: missing_question', $yaml);
expect(is_wp_error(ASKORIA_Questions::decode($bad_condition)), 'Unknown condition references should be rejected.');

$missing_answers = ['answers' => []];
$complete_args = [&$survey, &$missing_answers];
[$invalid_step, $complete_errors] = invoke_private($public, 'validate_complete_answers', $complete_args);
expect($invalid_step === 1 && isset($complete_errors['commune_type']), 'Final validation should find missing required earlier answers.');

$long_question = [
    'key' => 'short_text',
    'label' => 'Short text',
    'type' => 'text',
    'max_length' => 3,
    'required' => false,
];
$data = ['answers' => []];
$_POST = ['short_text' => 'four'];
$capture_args = [[$long_question], &$data, true];
$capture_errors = invoke_private($public, 'capture_page_answers', $capture_args);
expect(isset($capture_errors['short_text']), 'Overlong text should be rejected server-side.');

$compact_questions = $compact_survey['pages'][0]['questions'];
$choice_data = ['answers' => []];
$_POST = ['contact' => 'yes', 'topics' => ['option_1', 'option_2']];
$choice_capture_args = [$compact_questions, &$choice_data, true];
$choice_errors = invoke_private($public, 'capture_page_answers', $choice_capture_args);
expect(!$choice_errors, 'Valid compact radio and checkbox values should pass page validation.');
expect($choice_data['answers']['contact'] === 'yes', 'Radio answers should store the option value, not its label.');
expect($choice_data['answers']['topics'] === ['option_1', 'option_2'], 'Checkbox answers should store only option values.');
expect(
    wp_json_encode($choice_data['answers']) === '{"contact":"yes","topics":["option_1","option_2"]}',
    'Submission JSON should contain only compact option values.'
);
expect(
    ASKORIA_Questions::format_answer($compact_questions[1], $choice_data['answers']['topics'])
        === 'A very long option label that should not be stored in responses, Another long option label',
    'Checkbox values should display as labels when resolved against their survey revision.'
);
$render_args = [$compact_questions[1], ['option_2'], '', ['contact' => 'yes']];
ob_start();
invoke_private($public, 'render_question', $render_args);
$rendered_question = ob_get_clean();
expect(
    str_contains($rendered_question, 'value="option_1"')
        && str_contains($rendered_question, 'A very long option label that should not be stored in responses')
        && str_contains($rendered_question, 'checked="checked"')
        && !str_contains($rendered_question, 'selection-limits'),
    'Checkboxes should submit compact values while rendering full labels and restoring selected values.'
);
$complete_choice_data = ['answers' => ['contact' => 'yes', 'topics' => ['option_1']]];
$complete_choice_args = [&$compact_survey, &$complete_choice_data];
[$invalid_choice_step, $invalid_choice_errors] = invoke_private($public, 'validate_complete_answers', $complete_choice_args);
expect($invalid_choice_step === null && !$invalid_choice_errors, 'Complete validation should preserve valid compact option values.');
$invalid_choice_data = ['answers' => ['contact' => 'yes', 'topics' => ['unknown_option']]];
$invalid_choice_args = [&$compact_survey, &$invalid_choice_data];
[$invalid_choice_step, $invalid_choice_errors] = invoke_private($public, 'validate_complete_answers', $invalid_choice_args);
expect($invalid_choice_step === 1 && isset($invalid_choice_errors['topics']), 'Unknown compact values must be rejected during final validation.');

$dependent_question = [
    'key' => 'follow_up',
    'label' => 'Follow-up',
    'type' => 'text',
    'required' => false,
    'visible_when' => ['question' => 'contact', 'equals' => 'yes'],
];
$data = ['answers' => ['contact' => 'no', 'follow_up' => 'old answer']];
$_POST = ['follow_up' => 'submitted answer'];
$capture_args = [[$dependent_question], &$data, true];
$capture_errors = invoke_private($public, 'capture_page_answers', $capture_args);
expect(!$capture_errors && $data['answers']['follow_up'] === '', 'Hidden conditional answers should be cleared and ignored.');

$token_args = ['cadre-vie'];
$completion_token = invoke_private($public, 'create_completion_token', $token_args);
$valid_token_args = ['cadre-vie', $completion_token];
expect(invoke_private($public, 'is_valid_completion_token', $valid_token_args), 'A signed completion token should be accepted.');
$unsigned_token_args = ['cadre-vie', '1'];
expect(!invoke_private($public, 'is_valid_completion_token', $unsigned_token_args), 'An unsigned completion marker must not show success.');
$tampered_token_args = ['another-survey', $completion_token];
expect(!invoke_private($public, 'is_valid_completion_token', $tampered_token_args), 'Completion tokens must be scoped to their survey.');

global $wpdb;
$wpdb = new FakeWpdb();
$activator = new ASKORIA_Activator();
$fresh_install_args = ['0'];
expect(
    invoke_private($activator, 'is_fresh_install', $fresh_install_args),
    'An empty database without legacy survey data should be recognized as a fresh installation.'
);
$wpdb->tables = ['wp_askoria_submissions'];
$fresh_install_args = ['0'];
expect(
    !invoke_private($activator, 'is_fresh_install', $fresh_install_args),
    'Existing Askoria tables should prevent fresh-install-only survey seeding.'
);
$wpdb->tables = [];
$test_options['ecv_survey_title'] = 'Legacy title';
$fresh_install_args = ['0'];
expect(
    !invoke_private($activator, 'is_fresh_install', $fresh_install_args),
    'Legacy survey options should prevent fresh-install-only survey seeding.'
);
$test_options = [];
$wpdb->legacy_table_exists = true;
$fresh_install_args = ['0'];
expect(
    !invoke_private($activator, 'is_fresh_install', $fresh_install_args),
    'A legacy submissions table should prevent fresh-install-only survey seeding.'
);
$wpdb->legacy_table_exists = false;
$fresh_install_args = ['0.5.0'];
expect(
    !invoke_private($activator, 'is_fresh_install', $fresh_install_args),
    'A previously initialized database should not be treated as a fresh installation.'
);
$wpdb->tables = [
    'wp_askoria_submissions',
    'wp_askoria_surveys',
    'wp_askoria_survey_revisions',
];
$required_tables_args = [];
expect(
    invoke_private(new ASKORIA_Activator(), 'required_tables_exist', $required_tables_args),
    'A complete Askoria table set should be detected.'
);
$wpdb->tables = ['wp_askoria_submissions', 'wp_askoria_survey_revisions'];
$required_tables_args = [];
expect(
    !invoke_private(new ASKORIA_Activator(), 'required_tables_exist', $required_tables_args),
    'A missing Askoria table should trigger schema repair.'
);
$wpdb->tables = [
    'wp_askoria_submissions',
    'wp_askoria_surveys',
    'wp_askoria_survey_revisions',
];
expect(ASKORIA_Questions::seed_polish(), 'The Polish survey should seed successfully when requested for a fresh installation.');
$seeded_polish_yaml = $wpdb->rows['cadre-vie-pl']['definition_yaml'];
expect(
    ASKORIA_Questions::seed_polish()
        && $wpdb->rows['cadre-vie-pl']['definition_yaml'] === $seeded_polish_yaml,
    'Seeding the Polish survey repeatedly should not overwrite its stored definition.'
);
$wpdb->rows['cadre-vie'] = [
    'definition_yaml' => $yaml,
];
$test_locale = 'pl_PL';
$_GET = [];
$translated_public_page = $public->render_shortcode(['survey_id' => 'cadre-vie']);
expect(
    str_contains($translated_public_page, 'Strona 1 z 5'),
    'Public progress text should use the mocked Polish locale.'
);
$feedback_draft = str_repeat('b', 32);
$feedback_key_args = ['cadre-vie', $feedback_draft];
$feedback_key = invoke_private($public, 'draft_key', $feedback_key_args);
$test_transients[$feedback_key] = [
    'survey_id' => 'cadre-vie',
    'survey_version' => $survey['version'],
    'answers' => ['commune_type' => 'urban'],
    'idempotency_token' => str_repeat('a', 32),
    '_feedback' => [
        'questions' => ['commune_type' => 'La question « Municipality type » est obligatoire.'],
        'global' => [],
    ],
];
$_GET = ['askoria_step' => '1', 'askoria_draft' => $feedback_draft];
$legacy_feedback_page = $public->render_shortcode(['survey_id' => 'cadre-vie']);
expect(
    !str_contains($legacy_feedback_page, 'La question')
        && str_contains($legacy_feedback_page, 'value="urban"')
        && !isset($test_transients[$feedback_key]['_feedback'])
        && $test_transients[$feedback_key]['answers']['commune_type'] === 'urban',
    'Legacy feedback without a locale should be cleared while preserving saved answers.'
);

$translated_feedback_draft = str_repeat('c', 32);
$translated_feedback_key_args = ['cadre-vie', $translated_feedback_draft];
$translated_feedback_key = invoke_private($public, 'draft_key', $translated_feedback_key_args);
$test_transients[$translated_feedback_key] = [
    'survey_id' => 'cadre-vie',
    'survey_version' => $survey['version'],
    'answers' => ['commune_type' => 'urban'],
    'idempotency_token' => str_repeat('d', 32),
    '_feedback' => [
        '_locale' => 'pl_PL',
        'questions' => ['commune_type' => 'Pytanie jest wymagane.'],
        'global' => [],
    ],
];
$_GET = ['askoria_step' => '1', 'askoria_draft' => $translated_feedback_draft];
$same_locale_feedback_page = $public->render_shortcode(['survey_id' => 'cadre-vie']);
expect(
    str_contains($same_locale_feedback_page, 'Pytanie jest wymagane.'),
    'Feedback created in the current locale should still be displayed.'
);

$foreign_feedback_draft = str_repeat('e', 32);
$foreign_feedback_key_args = ['cadre-vie', $foreign_feedback_draft];
$foreign_feedback_key = invoke_private($public, 'draft_key', $foreign_feedback_key_args);
$test_transients[$foreign_feedback_key] = [
    'survey_id' => 'cadre-vie',
    'survey_version' => $survey['version'],
    'answers' => ['commune_type' => 'urban'],
    'idempotency_token' => str_repeat('f', 32),
    '_feedback' => [
        '_locale' => 'fr_FR',
        'questions' => ['commune_type' => 'La question « Municipality type » est obligatoire.'],
        'global' => [],
    ],
];
$_GET = ['askoria_step' => '1', 'askoria_draft' => $foreign_feedback_draft];
$foreign_feedback_page = $public->render_shortcode(['survey_id' => 'cadre-vie']);
expect(
    !str_contains($foreign_feedback_page, 'La question')
        && str_contains($foreign_feedback_page, 'value="urban"'),
    'Feedback from another locale should not be shown, while draft answers remain available.'
);
$test_locale = 'en_US';
$test_transients = [];
$wpdb->rows['legacy-email'] = [
    'definition_yaml' => $legacy_email_yaml,
];
$wpdb->rows['legacy-survey'] = [
    'definition_yaml' => <<<'YAML'
survey_id: legacy-survey
version: 1
title: Legacy survey
description: Legacy survey description
pages:
  - id: contact-page
    title: Contact
    questions:
      - key: contact
        label: Contact me?
        type: radio
        required: true
        options:
          - value: yes
            label: 'Oui'
          - value: no
            label: 'Non'
YAML,
];
expect(ASKORIA_Questions::migrate_revision_history(), 'Existing survey definitions should be archived.');
expect(ASKORIA_Questions::migrate_revision_history(), 'Revision migration should be repeatable.');
expect(
    is_array(ASKORIA_Questions::get_revision('legacy-survey', 1)),
    'The revision migration should archive the current survey definition.'
);

expect(ASKORIA_Questions::save($compact_options_yaml) === 'compact-options', 'A survey with compact options should save.');
$compact_options_v2_yaml = str_replace(
    ['version: 1', 'A very long option label that should not be stored in responses'],
    ['version: 2', 'Updated display label with unchanged answer meaning'],
    $compact_options_yaml
);
expect(ASKORIA_Questions::save($compact_options_v2_yaml, 'compact-options') === 'compact-options', 'A label update should publish a new survey revision.');
$compact_revision_1 = ASKORIA_Questions::get_revision('compact-options', 1);
$compact_revision_2 = ASKORIA_Questions::get_revision('compact-options', 2);
expect(
    ASKORIA_Questions::format_answer($compact_revision_1['pages'][0]['questions'][1], ['option_1'])
        === 'A very long option label that should not be stored in responses'
        && ASKORIA_Questions::format_answer($compact_revision_2['pages'][0]['questions'][1], ['option_1'])
            === 'Updated display label with unchanged answer meaning',
    'Answer values should resolve using the exact label from each archived revision.'
);

$statistics_yaml = <<<'YAML'
survey_id: statistics-test
version: 1
title: Statistics fixture
description: Fixture for result calculations
pages:
  - id: page
    title: Page
    questions:
      - key: choice
        label: Choice
        type: radio
        required: false
        options:
          - value: yes
            label: Yes
          - value: no
            label: No
      - key: topics
        label: Topics
        type: checkbox
        required: false
        options:
          - value: a
            label: Topic A
          - value: b
            label: Topic B
      - key: rating
        label: Rating
        type: scale
        required: false
        min: 1
        max: 5
      - key: comment
        label: Comment
        type: text
        required: false
YAML;
$statistics_revision = ASKORIA_Questions::decode($statistics_yaml);
expect(!is_wp_error($statistics_revision), 'The statistics fixture should validate.');
$statistics = ASKORIA_Results::summarize($statistics_revision, [
    ['choice' => 'yes', 'topics' => ['a', 'b'], 'rating' => 1, 'comment' => 'A response'],
    ['choice' => 'no', 'topics' => ['a', 'b'], 'rating' => 3, 'comment' => ''],
    ['choice' => 'yes', 'topics' => ['a'], 'rating' => 99, 'comment' => '   '],
]);
expect($statistics['response_count'] === 3, 'Statistics should count every included response.');
expect(
    $statistics['questions']['choice']['option_counts']['yes']['count'] === 2
        && $statistics['questions']['choice']['option_counts']['yes']['percentage'] === 66.7,
    'Radio percentages should be based on valid answers to that question.'
);
expect(
    $statistics['questions']['topics']['option_counts']['a']['percentage'] === 100.0
        && $statistics['questions']['topics']['option_counts']['b']['percentage'] === 66.7,
    'Checkbox percentages should show each option share and may sum above 100%.'
);
expect(
    $statistics['questions']['rating']['average'] === 2.0
        && $statistics['questions']['rating']['observed_range'] === [1, 3]
    && $statistics['questions']['rating']['scale_counts'][1]['percentage'] === 50.0,
    'Scale statistics should ignore out-of-range values and compute distribution, mean, and observed range.'
);
expect(
    $statistics['questions']['comment']['answered_count'] === 1,
    'Free-text statistics should count non-empty responses without including their contents.'
);
expect(
    ASKORIA_Results::is_group_suppressed($statistics['questions']['choice'], 2)
        && ASKORIA_Results::is_group_suppressed($statistics['questions']['rating'], 2),
    'A question should be suppressed as a whole when one answer category is below threshold, preventing complementary disclosure.'
);
$empty_statistics = ASKORIA_Results::summarize($statistics_revision, []);
expect(
    $empty_statistics['response_count'] === 0
        && $empty_statistics['questions']['rating']['average'] === null
        && $empty_statistics['questions']['choice']['option_counts']['yes']['percentage'] === 0.0,
    'Empty datasets should not divide by zero or produce an average.'
);

$csv_revision_map = ['compact-options' => [1 => $compact_revision_1, 2 => $compact_revision_2]];
$other_survey_revision = ASKORIA_Questions::decode(
    str_replace('compact-options', 'other-survey', $compact_options_yaml)
);
$csv_revision_map['other-survey'] = [1 => $other_survey_revision];
$test_locale = 'pl_PL';
$csv_rows = ASKORIA_Results::build_csv_rows([
    [
        'id' => 1,
        'submitted_at' => '2025-01-01 00:00:00',
        'survey_id' => 'compact-options',
        'survey_version' => 1,
        'answers' => '{"contact":"yes","topics":["option_1"]}',
    ],
    [
        'id' => 2,
        'submitted_at' => '2025-01-02 00:00:00',
        'survey_id' => 'compact-options',
        'survey_version' => 2,
        'answers' => '{"contact":"no","topics":["option_1"]}',
    ],
    [
        'id' => 3,
        'submitted_at' => '2025-01-03 00:00:00',
        'survey_id' => 'other-survey',
        'survey_version' => 1,
        'answers' => '{"contact":"yes","topics":["option_1"]}',
    ],
], $csv_revision_map);
 $test_locale = 'en_US';
expect(!is_wp_error($csv_rows), 'Versioned response rows should build a valid CSV dataset.');
expect(
    array_slice($csv_rows[0], 0, 5) === [
        'ID',
        'Date UTC',
        'Survey ID',
        'Survey version',
        'Definition available',
    ],
    'CSV metadata headers should remain stable English across locale changes.'
);
expect(
    !in_array('E-mail', $csv_rows[0], true)
        && !in_array('Email included', $csv_rows[0], true)
        && str_contains(implode('|', $csv_rows[0]), 'compact-options — v1 —')
        && str_contains(implode('|', $csv_rows[0]), 'compact-options — v2 —')
        && str_contains(implode('|', $csv_rows[0]), 'other-survey — v1 —'),
    'CSV columns should be scoped by survey and version without personal contact columns.'
);
expect(
    in_array('A very long option label that should not be stored in responses', $csv_rows[1], true)
        && in_array('Updated display label with unchanged answer meaning', $csv_rows[2], true),
    'CSV values should resolve using the exact revision associated with each response.'
);
expect(
    $csv_rows[1][count($csv_rows[1]) - 1] === ''
        && in_array('A very long option label that should not be stored in responses', $csv_rows[3], true),
    'CSV answers from another survey must not populate columns belonging to a different survey/version.'
);
$invalid_utf8_export = ASKORIA_Results::build_csv_rows([
    [
        'id' => 1,
        'submitted_at' => '2025-01-01 00:00:00',
        'survey_id' => "invalid-\xFF",
        'survey_version' => 1,
        'answers' => '{}',
    ],
], $csv_revision_map);
expect(is_wp_error($invalid_utf8_export), 'CSV export should reject invalid UTF-8 in response metadata.');
foreach (['=1+1', '+cmd', '-1+2', '@SUM(A1)', " \t=1+1", "\r\n+cmd", "\0@SUM(A1)"] as $formula_cell) {
    expect(
        str_starts_with(ASKORIA_Results::csv_safe_cell($formula_cell), "'"),
        'CSV cells with formula markers after leading whitespace/control characters must be neutralized.'
    );
}
expect(
    ASKORIA_Results::csv_safe_cell('ordinary response') === 'ordinary response'
        && ASKORIA_Results::is_valid_utf8('réponse')
        && !ASKORIA_Results::is_valid_utf8("\xFF"),
    'CSV protection should preserve ordinary text and reject invalid UTF-8.'
);
$csv_stream = fopen('php://temp', 'w+b');
expect(
    ASKORIA_Results::write_csv_row($csv_stream, ['=1+1', 'line one; line two'])
        && rewind($csv_stream),
    'CSV rows should be written with a valid delimiter/enclosure format.'
);
$written_csv_row = fgetcsv($csv_stream, 0, ';', '"', '');
fclose($csv_stream);
expect(
    $written_csv_row === ["'=1+1", 'line one; line two'],
    'CSV serialization should preserve field boundaries while neutralizing formulas.'
);

$history_yaml = <<<'YAML'
survey_id: history-test
version: 1
title: History survey
description: Survey revision test
pages:
  - id: page
    title: Page
    questions:
      - key: answer
        label: Answer
        type: text
        required: false
YAML;
$created_survey_id = ASKORIA_Questions::save($history_yaml);
expect($created_survey_id === 'history-test', 'Creating a survey should store its first revision.');
expect(
    ASKORIA_Questions::get_revision_yaml('history-test', 1) === trim($history_yaml),
    'A new survey revision should preserve the submitted YAML.'
);

$same_version_yaml = str_replace('history-test', 'second-history-test', $history_yaml);
expect(ASKORIA_Questions::save($same_version_yaml) === 'second-history-test', 'Different surveys should be able to use the same version.');
expect(
    is_array(ASKORIA_Questions::get_revision('history-test', 1))
        && is_array(ASKORIA_Questions::get_revision('second-history-test', 1)),
    'Revision lookups should include the survey ID as well as the version.'
);

$history_v2_yaml = str_replace(
    ['version: 1', 'title: History survey'],
    ['version: 2', 'title: Updated history'],
    $history_yaml
);
expect(ASKORIA_Questions::save($history_v2_yaml, 'history-test') === 'history-test', 'A content change should publish a new version.');
expect(
    ASKORIA_Questions::get_revision_yaml('history-test', 1) === trim($history_yaml),
    'Publishing version 2 must not alter the archived version 1 YAML.'
);
expect(
    ASKORIA_Questions::verify_revision(ASKORIA_Questions::get('history-test')) === true,
    'The current survey definition should match its archived revision.'
);
$missing_revision_definition = ASKORIA_Questions::get('history-test');
$missing_revision_definition['version'] = 99;
expect(
    is_wp_error(ASKORIA_Questions::verify_revision($missing_revision_definition)),
    'A survey definition without an archived revision must not be accepted for a response.'
);

$formatted_v2_yaml = str_replace('title: Updated history', "title: 'Updated history'", $history_v2_yaml);
expect(ASKORIA_Questions::save($formatted_v2_yaml, 'history-test') === 'history-test', 'Presentation-only YAML changes may retain the version.');
expect(
    ASKORIA_Questions::get_revision_yaml('history-test', 2) === trim($history_v2_yaml),
    'A presentation-only save must not overwrite an immutable revision.'
);
$invalid_same_version_yaml = str_replace("'Updated history'", "'Mutated history'", $formatted_v2_yaml);
$reused_version_result = ASKORIA_Questions::save($invalid_same_version_yaml, 'history-test');
expect(is_wp_error($reused_version_result), 'Content changes must not reuse the current version.');
expect(
    ASKORIA_Questions::get_yaml('history-test') === trim($formatted_v2_yaml),
    'A rejected same-version update must leave the current survey unchanged.'
);

$_GET = ['askoria_step' => '6'];
$final_page_html = $public->render_shortcode(['survey_id' => 'cadre-vie']);
expect(
    str_contains($final_page_html, 'id="askoria-confirmation"')
        && str_contains($final_page_html, 'data-askoria-validation-message="Please confirm the submission of your responses."')
        && !str_contains($final_page_html, 'type="email"')
        && !str_contains($final_page_html, 'name="email"'),
    'The final page should render a localized confirmation-validation message and never render an email field.'
);
$confirmation_locale = $test_locale;
$test_locale = 'fr_FR';
$french_final_page_html = $public->render_shortcode(['survey_id' => 'cadre-vie']);
expect(
    str_contains($french_final_page_html, 'data-askoria-validation-message="Veuillez confirmer l’envoi de vos réponses."'),
    'The confirmation validation message should use the French locale.'
);
$test_locale = 'pl_PL';
$polish_final_page_html = $public->render_shortcode(['survey_id' => 'cadre-vie']);
expect(
    str_contains($polish_final_page_html, 'data-askoria-validation-message="Potwierdź przesłanie odpowiedzi."'),
    'The confirmation validation message should use the Polish locale.'
);
$test_locale = $confirmation_locale;

$_GET = ['askoria_step' => '5'];
$legacy_email_page = $public->render_shortcode(['survey_id' => 'legacy-email']);
expect(
    !str_contains($legacy_email_page, 'type="email"')
        && !str_contains($legacy_email_page, 'name="email"'),
    'Legacy email configuration must not activate an email field.'
);

class ASKORIA_FakeVerificationProvider implements ASKORIA_VerificationProvider {
    public bool $accept;
    public function __construct(bool $accept) {
        $this->accept = $accept;
    }
    public function verify(string $token): bool {
        return $this->accept;
    }
}

$accepting_public = new ASKORIA_Public(new ASKORIA_FakeVerificationProvider(true));
define('ASKORIA_TURNSTILE_SITE_KEY', 'test-site-key');
define('ASKORIA_TURNSTILE_SECRET_KEY', 'test-secret-key');
define('ASKORIA_TURNSTILE_HOSTNAME', 'survey.example.org');
$turnstile_verifier = new ASKORIA_TurnstileVerifier();
$cloudflare_test_response = [
    'success' => true,
    'challenge_ts' => '2022-02-28T15:14:30.096Z',
    'hostname' => 'example.com',
];
$test_secret_args = [$cloudflare_test_response, '1x0000000000000000000000000000000AA'];
expect(
    invoke_private($turnstile_verifier, 'validate_success_result', $test_secret_args),
    'Cloudflare test keys should accept their documented success response without action and with its fixed hostname and timestamp.'
);
$production_secret_args = [$cloudflare_test_response, 'production-secret'];
expect(
    !invoke_private($turnstile_verifier, 'validate_success_result', $production_secret_args),
    'Production keys must continue to require a matching action.'
);
$production_response = $cloudflare_test_response;
$production_response['action'] = 'askoria-submit';
$production_response['hostname'] = 'survey.example.org';
$production_response['challenge_ts'] = gmdate('c');
$valid_production_args = [$production_response, 'production-secret'];
expect(
    invoke_private($turnstile_verifier, 'validate_success_result', $valid_production_args),
    'Production keys should accept responses with valid action, hostname, and timestamp metadata.'
);
$stale_production_response = $production_response;
$stale_production_response['challenge_ts'] = '2022-02-28T15:14:30.096Z';
$stale_production_args = [$stale_production_response, 'production-secret'];
expect(
    !invoke_private($turnstile_verifier, 'validate_success_result', $stale_production_args),
    'Production keys must continue to reject stale challenge timestamps.'
);
$wrong_host_response = $production_response;
$wrong_host_response['hostname'] = 'other.example.org';
$wrong_host_args = [$wrong_host_response, 'production-secret'];
expect(
    !invoke_private($turnstile_verifier, 'validate_success_result', $wrong_host_args),
    'Production keys must continue to reject an unexpected hostname.'
);
$_POST['cf-turnstile-response'] = 'test-provider-token';
$verify_args = [];
expect(
    invoke_private($accepting_public, 'verify_turnstile', $verify_args),
    'The verification provider interface should be replaceable.'
);
unset($_POST['cf-turnstile-response']);

$_GET = ['askoria_step' => '5'];
$draft_page = $accepting_public->render_shortcode(['survey_id' => 'cadre-vie']);
preg_match('/name="idempotency_token" value="([A-Za-z0-9]{32,64})"/', $draft_page, $idempotency_match);
expect(isset($idempotency_match[1]), 'A final-page draft should render an unpredictable idempotency token.');

$wpdb->submissions = [];
for ($id = 1; $id <= 27; $id++) {
    $wpdb->submissions[] = [
        'id' => $id,
        'survey_id' => 'survey-one',
        'survey_version' => 1,
        'submitted_at' => sprintf('2025-01-%02d 00:00:00', ($id % 28) + 1),
        'answers' => '{}',
    ];
}
$wpdb->submissions[] = [
    'id' => 28,
    'survey_id' => 'survey-one',
    'survey_version' => 2,
    'submitted_at' => '2025-02-01 00:00:00',
    'answers' => '{}',
];
$wpdb->submissions[] = [
    'id' => 29,
    'survey_id' => 'survey-two',
    'survey_version' => 1,
    'submitted_at' => '2025-02-02 00:00:00',
    'answers' => '{}',
];
$admin = new ASKORIA_Admin();
$test_locale = 'pl_PL';
$template_args = [];
$new_survey_template = invoke_private($admin, 'new_survey_template', $template_args);
expect(
    str_contains($new_survey_template, "title: 'Nowa ankieta'")
        && str_contains($new_survey_template, "label: 'Twoje pytanie'"),
    'The new-survey admin template should use the mocked Polish locale.'
);
$test_locale = 'en_US';
$filter_context_args = [
    'wp_askoria_submissions',
    ['results_survey' => 'survey-one', 'results_version' => '1'],
];
$admin_filters = invoke_private($admin, 'response_filter_context', $filter_context_args);
expect(
    !is_wp_error($admin_filters)
        && $admin_filters['survey_id'] === 'survey-one'
        && $admin_filters['version'] === 1,
    'The response filters should accept only an available survey/version pair.'
);
$page_one_args = ['wp_askoria_submissions', $admin_filters, 1];
$response_page_one = invoke_private($admin, 'load_response_page', $page_one_args);
$page_two_args = ['wp_askoria_submissions', $admin_filters, 2];
$response_page_two = invoke_private($admin, 'load_response_page', $page_two_args);
expect(
    $response_page_one['count'] === 27
        && count($response_page_one['rows']) === 25
        && count($response_page_two['rows']) === 2
        && array_reduce(
            array_merge($response_page_one['rows'], $response_page_two['rows']),
            static fn($matches, $row) => $matches
                && $row->survey_id === 'survey-one'
                && (int) $row->survey_version === 1,
            true
        ),
    'Pagination should return all matching records across pages without leaking another survey or version.'
);
$invalid_filter_args = [
    'wp_askoria_submissions',
    ['results_survey' => 'survey-one', 'results_version' => '999'],
];
expect(
    is_wp_error(invoke_private($admin, 'response_filter_context', $invalid_filter_args)),
    'A version filter not present in the selected survey must fail explicitly.'
);

$test_current_user_can = true;
$_GET = [];
ob_start();
$admin->render_page();
$admin_page_html = ob_get_clean();
expect(
    str_contains($admin_page_html, 'Page 1 of 2')
        && str_contains($admin_page_html, 'Export scope:')
        && str_contains($admin_page_html, 'Statistics are hidden')
        && !str_contains($admin_page_html, 'include_email')
        && !str_contains($admin_page_html, 'E-mail facultatif'),
    'The admin page should show response controls without email collection or export options.'
);
$wpdb->revisions['statistics-test'][1] = ['definition_yaml' => $statistics_yaml];
for ($id = 30; $id <= 32; $id++) {
    $wpdb->submissions[] = [
        'id' => $id,
        'survey_id' => 'statistics-test',
        'survey_version' => 1,
        'submitted_at' => sprintf('2025-03-%02d 00:00:00', $id - 29),
        'answers' => '{"choice":"yes","topics":["a","b"],"rating":3,"comment":"private note"}',
    ];
}
define('ASKORIA_MIN_GROUP_SIZE', 3);
ob_start();
$admin->render_page();
$admin_stats_html = ob_get_clean();
expect(
    str_contains($admin_stats_html, 'Responses included: 3.')
        && str_contains($admin_stats_html, 'Average: 3.00; observed range: 3–3.')
        && !str_contains($admin_stats_html, 'private note'),
    'Configured statistics should respect the threshold and never expose free-text contents.'
);

$test_current_user_can = false;
try {
    $admin->render_page();
    expect(false, 'Response pages without manage_options should be denied.');
} catch (TestWpDie $error) {
    expect(
        str_contains($error->getMessage(), 'Access denied.')
            && $test_checked_capability === 'manage_options',
        'Response access should explicitly require manage_options.'
    );
}
try {
    $admin->export_csv();
    expect(false, 'Export requests without manage_options should be denied.');
} catch (TestWpDie $error) {
    expect(
        str_contains($error->getMessage(), 'Access denied.')
            && $test_checked_capability === 'manage_options',
        'Export authorization should explicitly require manage_options.'
    );
}
$test_current_user_can = true;
$test_nonce_valid = false;
try {
    $admin->export_csv();
    expect(false, 'Export requests with an invalid nonce should be denied.');
} catch (TestWpDie $error) {
    expect(
        str_contains($error->getMessage(), 'Nonce verification failed.')
            && $test_nonce_action === 'askoria_export_csv',
        'Export requests should verify the export nonce before reading or sending data.'
    );
}
$test_nonce_valid = true;

echo "Survey workflow, revision, and results tests passed.\n";
