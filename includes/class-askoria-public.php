<?php
if (!defined('ABSPATH')) {
    exit;
}

interface ASKORIA_VerificationProvider {
    public function verify(string $token): bool;
}

class ASKORIA_TurnstileVerifier implements ASKORIA_VerificationProvider {
    private const TEST_SECRET_KEYS = [
        '1x0000000000000000000000000000000AA',
        '2x0000000000000000000000000000000AA',
        '3x0000000000000000000000000000000AA',
    ];

    public function verify(string $token): bool {
        if (!defined('ASKORIA_TURNSTILE_SECRET_KEY') || $token === '') {
            return false;
        }

        $response = wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
            'timeout' => 10,
            'body' => [
                'secret' => ASKORIA_TURNSTILE_SECRET_KEY,
                'response' => $token,
            ],
        ]);
        if (is_wp_error($response)) {
            error_log('Askoria: Turnstile verification request failed.');
            return false;
        }
        if (wp_remote_retrieve_response_code($response) !== 200) {
            error_log('Askoria: Turnstile verification returned a non-200 response.');
            return false;
        }

        $body = wp_remote_retrieve_body($response);
        $result = json_decode($body, true);
        if (!is_array($result)) {
            error_log('Askoria: Turnstile verification returned invalid JSON.');
            return false;
        }
        if (empty($result['success'])) {
            $error_codes = $result['error-codes'] ?? [];
            error_log('Askoria: Turnstile verification rejected; provider error codes present: ' . (is_array($error_codes) ? count($error_codes) : 0));
            return false;
        }

        return $this->validate_success_result($result, ASKORIA_TURNSTILE_SECRET_KEY);
    }

    private function validate_success_result(array $result, string $secret_key): bool {
        $is_test_key = in_array($secret_key, self::TEST_SECRET_KEYS, true);
        $expected_action = defined('ASKORIA_TURNSTILE_ACTION') ? ASKORIA_TURNSTILE_ACTION : 'askoria-submit';
        if (!$is_test_key && ($result['action'] ?? null) !== $expected_action) {
            error_log('Askoria: Turnstile verification action mismatch.');
            return false;
        }

        $hostname = $result['hostname'] ?? null;
        $expected_hostname = null;
        if (defined('ASKORIA_TURNSTILE_HOSTNAME')) {
            $expected_hostname = ASKORIA_TURNSTILE_HOSTNAME;
        } elseif (defined('ASKORIA_TURNSTILE_EXPECTED_HOST')) {
            $expected_hostname = ASKORIA_TURNSTILE_EXPECTED_HOST;
        }
        if (!$is_test_key && $expected_hostname !== null
            && (!is_string($hostname) || !hash_equals(strtolower((string) $expected_hostname), strtolower($hostname)))) {
            error_log('Askoria: Turnstile verification host mismatch.');
            return false;
        }

        if (!isset($result['challenge_ts']) || !is_string($result['challenge_ts'])) {
            error_log('Askoria: Turnstile verification did not include a challenge timestamp.');
            return false;
        }
        $challenge_time = strtotime($result['challenge_ts']);
        if ($challenge_time === false
            || (!$is_test_key && ($challenge_time < time() - 300 || $challenge_time > time() + 60))) {
            error_log('Askoria: Turnstile verification challenge timestamp is invalid or expired.');
            return false;
        }
        return true;
    }
}

class ASKORIA_Public {
    private const SHORTCODE = 'askoria';
    private const TRANSIENT_TTL = 2 * HOUR_IN_SECONDS;
    private const MAX_REQUEST_SIZE = 65536;
    private const SUBMISSION_LIMIT = 10;
    private const SUBMISSION_WINDOW = 600;
    private const NAVIGATION_LIMIT = 60;
    private const NAVIGATION_WINDOW = 3600;
    private ASKORIA_VerificationProvider $verification_provider;

    public function __construct(?ASKORIA_VerificationProvider $verification_provider = null) {
        $this->verification_provider = $verification_provider ?: new ASKORIA_TurnstileVerifier();
    }

    public function register(): void {
        add_shortcode(self::SHORTCODE, [$this, 'render_shortcode']);
        add_action('admin_post_nopriv_askoria_step', [$this, 'handle_step']);
        add_action('admin_post_askoria_step', [$this, 'handle_step']);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
    }

    public function register_assets(): void {
        wp_register_style('askoria-bootstrap', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css', [], '5.3.3');
        wp_register_style('askoria-style', ASKORIA_URL . 'assets/css/style.css', ['askoria-bootstrap'], ASKORIA_VERSION);
        wp_register_script('askoria-bootstrap', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js', [], '5.3.3', true);
        wp_register_script('askoria-app', ASKORIA_URL . 'assets/js/app.js', [], ASKORIA_VERSION, true);
    }

    public function render_shortcode($atts = []): string {
        wp_enqueue_style('askoria-bootstrap');
        wp_enqueue_style('askoria-style');
        wp_enqueue_script('askoria-bootstrap');
        wp_enqueue_script('askoria-app');

        $atts = shortcode_atts(['survey_id' => 'cadre-vie'], $atts, self::SHORTCODE);
        $survey_id = sanitize_key($atts['survey_id']);
        $survey = ASKORIA_Questions::get($survey_id);
        if (is_wp_error($survey) || $survey === null) {
            return '<p class="askoria-error">' . esc_html__('This survey is unavailable.', 'askoria') . '</p>';
        }
        $completion_token = isset($_GET['askoria_done'])
            ? sanitize_text_field(wp_unslash($_GET['askoria_done']))
            : '';
        if ($this->is_valid_completion_token($survey_id, $completion_token)) {
            $message = $survey['completion']['message'] ?? __('Thank you for participating. Your responses have been recorded.', 'askoria');
            return '<div class="askoria-wrapper container my-4"><div class="alert alert-success" role="status" aria-live="polite"><h1 class="h3">' .
                esc_html__('Thank you', 'askoria') . '</h1><p class="mb-0">' . esc_html($message) . '</p></div></div>';
        }
        $pages = array_combine(range(1, count($survey['pages'])), $survey['pages']);
        $step = isset($_GET['askoria_step']) ? absint($_GET['askoria_step']) : 1;
        $step = max(1, min(count($pages), $step));
        $draft = isset($_GET['askoria_draft']) ? sanitize_text_field(wp_unslash($_GET['askoria_draft'])) : '';
        $draft_data = $draft ? get_transient($this->draft_key($survey_id, $draft)) : [];
        $restart_message = '';
        if ($draft !== '' && !is_array($draft_data)) {
            $restart_message = __('Your draft has expired or is invalid. You can restart the survey.', 'askoria');
            $draft_data = [];
            $draft = '';
            $step = 1;
        } elseif (!is_array($draft_data)
            || (isset($draft_data['survey_id']) && $draft_data['survey_id'] !== $survey_id)
            || (isset($draft_data['survey_version']) && $draft_data['survey_version'] !== $survey['version'])) {
            $restart_message = __('This survey definition has changed. Your previous draft cannot be resumed; please start again.', 'askoria');
            $draft_data = [];
            $draft = '';
            $step = 1;
        }

        $has_feedback = isset($draft_data['_feedback']) && is_array($draft_data['_feedback']);
        $feedback = $has_feedback ? $draft_data['_feedback'] : [];
        if ($has_feedback) {
            $feedback_locale = $feedback['_locale'] ?? null;
            unset($feedback['_locale']);
            if (!is_string($feedback_locale) || $feedback_locale !== get_locale()) {
                $feedback = [];
            }
            unset($draft_data['_feedback']);
            if ($draft !== '') {
                set_transient($this->draft_key($survey_id, $draft), $draft_data, self::TRANSIENT_TTL);
            }
        }
        $token = $draft ?: wp_generate_password(32, false, false);
        $idempotency_token = isset($draft_data['idempotency_token'])
            && is_string($draft_data['idempotency_token'])
            && preg_match('/^[A-Za-z0-9]{32,64}$/', $draft_data['idempotency_token'])
            ? $draft_data['idempotency_token']
            : wp_generate_password(32, false, false);
        $draft_data['idempotency_token'] = $idempotency_token;
        if ($draft !== '') {
            set_transient($this->draft_key($survey_id, $draft), $draft_data, self::TRANSIENT_TTL);
        }
        $values = isset($draft_data['answers']) && is_array($draft_data['answers'])
            ? $draft_data['answers']
            : [];
        $question_errors = isset($feedback['questions']) && is_array($feedback['questions'])
            ? $feedback['questions']
            : [];
        $global_errors = isset($feedback['global']) && is_array($feedback['global'])
            ? $feedback['global']
            : [];

        ob_start();
        ?>
        <div class="askoria-wrapper container my-4">
            <div class="askoria-card card shadow-sm mx-auto">
                <div class="card-body p-4 p-md-5">
                    <h1 class="h3 mb-2"><?php echo esc_html($survey['title']); ?></h1>
                    <p class="text-secondary mb-4"><?php echo esc_html($survey['description']); ?></p>
                    <?php if ($restart_message !== ''): ?>
                        <div class="alert alert-warning" role="status"><?php echo esc_html($restart_message); ?></div>
                    <?php endif; ?>
                    <?php
                    $all_errors = array_merge(array_values($global_errors), array_values($question_errors));
                    if ($all_errors):
                    ?>
                        <div class="alert alert-danger" role="alert" aria-labelledby="askoria-error-heading">
                            <h2 class="h5" id="askoria-error-heading"><?php echo esc_html__('Please correct the following:', 'askoria'); ?></h2>
                            <ul class="mb-0">
                                <?php foreach ($global_errors as $message): ?>
                                    <li><?php echo esc_html($message); ?></li>
                                <?php endforeach; ?>
                                <?php foreach ($question_errors as $key => $message): ?>
                                    <li><a href="#askoria-question-<?php echo esc_attr($key); ?>"><?php echo esc_html($message); ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <div class="d-flex justify-content-between small text-secondary mb-2">
                        <span><?php echo esc_html($pages[$step]['title']); ?></span>
                        <span><?php echo esc_html(sprintf(__('Page %d of %d', 'askoria'), $step, count($pages))); ?></span>
                    </div>
                    <div class="progress mb-4" role="progressbar" aria-valuenow="<?php echo esc_attr((string) $step); ?>" aria-valuemin="0" aria-valuemax="<?php echo esc_attr((string) count($pages)); ?>">
                        <div class="progress-bar" style="width: <?php echo esc_attr((string) (($step / count($pages)) * 100)); ?>%"></div>
                    </div>

                    <form class="askoria-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                        data-askoria-answers="<?php echo esc_attr(wp_json_encode($values, JSON_UNESCAPED_UNICODE)); ?>">
                        <input type="hidden" name="action" value="askoria_step">
                        <input type="hidden" name="step" value="<?php echo esc_attr((string) $step); ?>">
                        <input type="hidden" name="survey_id" value="<?php echo esc_attr($survey_id); ?>">
                        <input type="hidden" name="draft" value="<?php echo esc_attr($token); ?>">
                        <input type="hidden" name="idempotency_token" value="<?php echo esc_attr($idempotency_token); ?>">
                        <?php wp_nonce_field('askoria_step_' . $step, 'askoria_nonce'); ?>

                        <?php foreach ($pages[$step]['questions'] as $question): ?>
                            <?php $this->render_question($question, $values[$question['key']] ?? null, $question_errors[$question['key']] ?? '', $values); ?>
                        <?php endforeach; ?>

                        <?php if ($step === count($pages)): ?>
                            <div class="mb-3">
                                <div class="cf-turnstile" data-sitekey="<?php echo esc_attr(defined('ASKORIA_TURNSTILE_SITE_KEY') ? ASKORIA_TURNSTILE_SITE_KEY : ''); ?>" data-action="<?php echo esc_attr(defined('ASKORIA_TURNSTILE_ACTION') ? ASKORIA_TURNSTILE_ACTION : 'askoria-submit'); ?>"></div>
                                <?php if (!defined('ASKORIA_TURNSTILE_SITE_KEY') || !defined('ASKORIA_TURNSTILE_SECRET_KEY')): ?>
                                    <p class="small text-warning mt-2"><?php echo esc_html__('Turnstile is not configured. Add both keys to wp-config.php before going live.', 'askoria'); ?></p>
                                <?php endif; ?>
                            </div>
                            <div class="form-check mb-4">
                                <input class="form-check-input" type="checkbox" name="confirmation" id="askoria-confirmation" value="1" required data-askoria-validation-message="<?php echo esc_attr__('Please confirm the submission of your responses.', 'askoria'); ?>">
                                <label class="form-check-label" for="askoria-confirmation"><?php echo esc_html__('I confirm that I answered freely and agree to submit my responses.', 'askoria'); ?></label>
                            </div>
                        <?php endif; ?>

                        <div class="d-flex justify-content-between gap-2 mt-4">
                            <?php if ($step > 1): ?>
                                <button class="btn btn-outline-secondary" type="submit" name="direction" value="back"><?php echo esc_html__('Previous', 'askoria'); ?></button>
                            <?php else: ?>
                                <span></span>
                            <?php endif; ?>
                            <button class="btn btn-primary" type="submit" name="direction" value="next">
                                <?php echo esc_html($step === count($pages) ? __('Submit my responses', 'askoria') : __('Next', 'askoria')); ?>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <?php
        if ($step === count($pages)) {
            wp_enqueue_script('askoria-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', [], null, true);
        }
        return (string) ob_get_clean();
    }

    private function render_question(array $q, $value, string $error, array $answers): void {
        $key = $q['key'];
        $required = !empty($q['required']);
        $show_selection_limits = $q['type'] === 'checkbox'
            && (array_key_exists('min', $q) || array_key_exists('max', $q));
        $selection_limits = $q['type'] === 'checkbox'
            ? ASKORIA_Questions::checkbox_selection_limits($q)
            : [];
        $id = 'askoria-' . sanitize_html_class($key);
        $visible = ASKORIA_Questions::question_is_visible($q, $answers);
        $description_ids = [];
        if (!empty($q['help'])) {
            $description_ids[] = $id . '-help';
        }
        if ($show_selection_limits) {
            $description_ids[] = $id . '-selection-limits';
        }
        if (!empty($q['accessible_description'])) {
            $description_ids[] = $id . '-description';
        }
        if ($error !== '') {
            $description_ids[] = $id . '-error';
        }
        $description_attribute = $description_ids
            ? ' aria-describedby="' . esc_attr(implode(' ', $description_ids)) . '"'
            : '';
        ?>
        <fieldset class="mb-4" id="askoria-question-<?php echo esc_attr($key); ?>"
            data-askoria-question-key="<?php echo esc_attr($key); ?>"
            <?php if (isset($q['visible_when'])): ?>
                data-askoria-condition-question="<?php echo esc_attr($q['visible_when']['question']); ?>"
                data-askoria-condition-equals="<?php echo esc_attr($q['visible_when']['equals']); ?>"
            <?php endif; ?>
            <?php echo $visible ? '' : 'hidden'; ?>
            <?php echo $description_attribute; ?>>
            <legend class="form-label fs-6 fw-semibold">
                <?php echo esc_html($q['label']); ?>
                <?php if ($required): ?><span class="text-danger" aria-hidden="true">*</span><?php endif; ?>
            </legend>
            <?php if ($q['type'] === 'radio' || $q['type'] === 'checkbox'): ?>
                <?php foreach ($q['options'] as $i => $option):
                    $input_id = $id . '-' . $i;
                    $checked = $q['type'] === 'checkbox'
                        ? (is_array($value) && in_array($option['value'], $value, true))
                        : ($value === $option['value']);
                ?>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="<?php echo esc_attr($q['type']); ?>"
                            name="<?php echo esc_attr($key . ($q['type'] === 'checkbox' ? '[]' : '')); ?>"
                            id="<?php echo esc_attr($input_id); ?>"
                            value="<?php echo esc_attr($option['value']); ?>"
                            <?php disabled(!$visible); ?>
                            <?php echo $error !== '' ? 'aria-invalid="true"' : ''; ?>
                            <?php echo $description_attribute; ?>
                            <?php checked($checked); ?>>
                        <label class="form-check-label" for="<?php echo esc_attr($input_id); ?>"><?php echo esc_html($option['label']); ?></label>
                    </div>
                <?php endforeach; ?>
                <?php if ($show_selection_limits): ?>
                    <p class="form-text" id="<?php echo esc_attr($id . '-selection-limits'); ?>">
                        <?php echo esc_html(sprintf(
                            __('Allowed number of selections: %1$d to %2$d.', 'askoria'),
                            $selection_limits['min'],
                            $selection_limits['max']
                        )); ?>
                    </p>
                <?php endif; ?>
            <?php elseif ($q['type'] === 'scale'): ?>
                <div class="d-flex flex-wrap gap-2">
                    <?php for ($n = (int) $q['min']; $n <= (int) $q['max']; $n++): ?>
                        <label class="askoria-scale-option">
                            <input class="btn-check" type="radio" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr((string) $n); ?>" <?php disabled(!$visible); ?> <?php echo $error !== '' ? 'aria-invalid="true"' : ''; ?><?php echo $description_attribute; ?> <?php checked((string) $value, (string) $n); ?>>
                            <span class="btn btn-outline-primary"><?php echo esc_html((string) $n); ?></span>
                        </label>
                    <?php endfor; ?>
                </div>
            <?php elseif ($q['type'] === 'textarea'): ?>
                <textarea class="form-control" name="<?php echo esc_attr($key); ?>" rows="4" maxlength="<?php echo esc_attr((string) ($q['max_length'] ?? 5000)); ?>" <?php disabled(!$visible); ?> <?php echo $error !== '' ? 'aria-invalid="true"' : ''; ?><?php echo $description_attribute; ?>><?php echo esc_textarea(is_string($value) ? $value : ''); ?></textarea>
            <?php else: ?>
                <input class="form-control" type="text" name="<?php echo esc_attr($key); ?>" maxlength="<?php echo esc_attr((string) ($q['max_length'] ?? 1000)); ?>" value="<?php echo esc_attr(is_string($value) ? $value : ''); ?>" <?php disabled(!$visible); ?> <?php echo $error !== '' ? 'aria-invalid="true"' : ''; ?><?php echo $description_attribute; ?>>
            <?php endif; ?>
            <?php if (!empty($q['help'])): ?>
                <p class="form-text" id="<?php echo esc_attr($id . '-help'); ?>"><?php echo esc_html($q['help']); ?></p>
            <?php endif; ?>
            <?php if (!empty($q['accessible_description'])): ?>
                <span class="visually-hidden" id="<?php echo esc_attr($id . '-description'); ?>"><?php echo esc_html($q['accessible_description']); ?></span>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <p class="askoria-field-error text-danger" id="<?php echo esc_attr($id . '-error'); ?>"><?php echo esc_html($error); ?></p>
            <?php endif; ?>
        </fieldset>
        <?php
    }

    public function handle_step(): void {
        $content_length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        if ($content_length > self::MAX_REQUEST_SIZE) {
            wp_die(esc_html__('The request is too large.', 'askoria'), __('Request Too Large', 'askoria'), ['response' => 413]);
        }
        if ($this->is_public_rate_limited('navigation')) {
            wp_die(esc_html__('Too many requests. Please wait before trying again.', 'askoria'), __('Too Many Requests', 'askoria'), ['response' => 429]);
        }

        $step = isset($_POST['step']) ? absint($_POST['step']) : 1;
        $survey_id = isset($_POST['survey_id']) ? sanitize_key(wp_unslash($_POST['survey_id'])) : '';
        $survey = ASKORIA_Questions::get($survey_id);
        if (is_wp_error($survey) || $survey === null) {
            wp_die(esc_html__('Unknown survey.', 'askoria'), 400);
        }
        $revision_status = ASKORIA_Questions::verify_revision($survey);
        if (is_wp_error($revision_status)) {
            wp_die(esc_html($revision_status->get_error_message()), '', ['response' => 500]);
        }
        $pages = array_combine(range(1, count($survey['pages'])), $survey['pages']);
        if (!isset($pages[$step])) {
            wp_die(esc_html__('Unknown step.', 'askoria'), 400);
        }

        check_admin_referer('askoria_step_' . $step, 'askoria_nonce');

        $draft = isset($_POST['draft']) ? sanitize_text_field(wp_unslash($_POST['draft'])) : '';
        if (!preg_match('/^[A-Za-z0-9]{20,64}$/', $draft)) {
            wp_die(esc_html__('Invalid survey identifier.', 'askoria'), 400);
        }

        $key = $this->draft_key($survey_id, $draft);
        $data = get_transient($key);
        if (!is_array($data)) {
            $data = [
                'survey_id' => $survey_id,
                'survey_version' => $survey['version'],
                'answers' => [],
            ];
        } elseif (($data['survey_id'] ?? null) !== $survey_id
            || ($data['survey_version'] ?? null) !== $survey['version']) {
            wp_die(esc_html__('The survey definition has changed since this draft was started. Please start again.', 'askoria'), 400);
        }
        if (!isset($data['answers']) || !is_array($data['answers'])) {
            $data['answers'] = [];
        }
        $submitted_idempotency = isset($_POST['idempotency_token']) ? sanitize_text_field(wp_unslash($_POST['idempotency_token'])) : '';
        $server_idempotency = isset($data['idempotency_token']) ? $data['idempotency_token'] : '';
        if (!is_string($server_idempotency) || !preg_match('/^[A-Za-z0-9]{32,64}$/', $server_idempotency)) {
            $server_idempotency = preg_match('/^[A-Za-z0-9]{32,64}$/', $submitted_idempotency)
                ? $submitted_idempotency
                : wp_generate_password(32, false, false);
            $data['idempotency_token'] = $server_idempotency;
            set_transient($key, $data, self::TRANSIENT_TTL);
        }
        if ($submitted_idempotency === '') {
            $submitted_idempotency = $server_idempotency;
        }
        if ($submitted_idempotency !== $server_idempotency) {
            wp_die(esc_html__('Invalid response identifier.', 'askoria'), 400);
        }

        $direction = isset($_POST['direction']) ? sanitize_key(wp_unslash($_POST['direction'])) : 'next';
        if (!in_array($direction, ['back', 'next'], true)) {
            wp_die(esc_html__('Invalid navigation direction.', 'askoria'), 400);
        }

        if ($direction === 'back' && $step > 1) {
            $this->capture_page_answers($pages[$step]['questions'], $data, false);
            set_transient($key, $data, self::TRANSIENT_TTL);
            $this->redirect_to_step($step - 1, $draft);
        }

        $question_errors = $this->capture_page_answers($pages[$step]['questions'], $data, true);
        if ($question_errors) {
            $this->redirect_with_feedback($key, $data, $draft, $step, $question_errors);
        }

        if ($step < count($pages)) {
            set_transient($key, $data, self::TRANSIENT_TTL);
            $this->redirect_to_step($step + 1, $draft);
        }

        [$invalid_step, $complete_errors] = $this->validate_complete_answers($survey, $data);
        if ($invalid_step !== null) {
            $this->redirect_with_feedback($key, $data, $draft, $invalid_step, $complete_errors);
        }

        $global_errors = [];
        $confirmed = isset($_POST['confirmation']) && is_string($_POST['confirmation'])
            && wp_unslash($_POST['confirmation']) === '1';
        if (!$confirmed) {
            $global_errors[] = __('Please confirm the submission of your responses.', 'askoria');
        }
        if ($global_errors) {
            $this->redirect_with_feedback($key, $data, $draft, $step, [], $global_errors);
        }
        global $wpdb;
        $table = $wpdb->prefix . 'askoria_submissions';
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE idempotency_token = %s",
            $server_idempotency
        ));
        if ($existing !== null) {
            delete_transient($key);
            $this->redirect_success($survey_id);
        }
        if ($this->is_public_rate_limited('submission')) {
            wp_die(esc_html__('Too many submission attempts. Please wait before trying again.', 'askoria'), __('Too Many Requests', 'askoria'), ['response' => 429]);
        }

        if (!$this->verify_turnstile()) {
            $this->redirect_with_feedback(
                $key,
                $data,
                $draft,
                $step,
                [],
                [__('Security verification failed. Please try again or contact the administrator if the problem persists.', 'askoria')]
            );
        }

        $inserted = $wpdb->insert(
            $table,
            [
                'survey_id' => $survey_id,
                'survey_version' => $survey['version'],
                'answers' => wp_json_encode($data['answers'], JSON_UNESCAPED_UNICODE),
                'idempotency_token' => $server_idempotency,
                'submitted_at' => current_time('mysql', true),
            ],
            ['%s', '%d', '%s', '%s', '%s']
        );

        if ($inserted === false) {
            $existing_after_error = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE idempotency_token = %s",
                $server_idempotency
            ));
            if ($existing_after_error !== null) {
                delete_transient($key);
                $this->redirect_success($survey_id);
            }
            error_log('Askoria: submission could not be stored.');
            $this->redirect_with_feedback(
                $key,
                $data,
                $draft,
                $step,
                [],
                [__('An error occurred while saving. Your responses have been kept; please try again.', 'askoria')]
            );
        }

        delete_transient($key);
        $this->redirect_success($survey_id);
    }

    private function capture_page_answers(array $questions, array &$data, bool $check_required): array {
        $errors = [];
        foreach ($questions as $q) {
            $key = $q['key'];
            if (!ASKORIA_Questions::question_is_visible($q, $data['answers'])) {
                $data['answers'][$key] = $q['type'] === 'checkbox' ? [] : '';
                continue;
            }
            $raw = $_POST[$key] ?? null;
            $error = null;
            if ($q['type'] === 'checkbox') {
                $option_values = ASKORIA_Questions::option_values($q);
                $value = [];
                if ($raw !== null && (!is_array($raw) || !$this->is_list($raw))) {
                    $error = sprintf(__('The answer to "%s" is invalid.', 'askoria'), $q['label']);
                } elseif (is_array($raw)) {
                    foreach (wp_unslash($raw) as $option) {
                        if (!is_string($option)) {
                            $error = sprintf(__('The answer to "%s" is invalid.', 'askoria'), $q['label']);
                            continue;
                        }
                        $option = sanitize_text_field($option);
                        if (!in_array($option, $option_values, true)) {
                            $error = sprintf(__('The answer to "%s" contains an invalid choice.', 'askoria'), $q['label']);
                            continue;
                        }
                        if (!in_array($option, $value, true)) {
                            $value[] = $option;
                        }
                    }
                }
            } elseif ($q['type'] === 'scale') {
                $value = '';
                if ($raw !== null && $raw !== '') {
                    $raw = is_string($raw) ? wp_unslash($raw) : '';
                    if ($raw === '' || !preg_match('/^[0-9]+$/', $raw)) {
                        $error = sprintf(__('The answer to "%s" must be a valid value.', 'askoria'), $q['label']);
                    } else {
                        $value = (int) $raw;
                    }
                }
                if ($value !== '' && ($value < $q['min'] || $value > $q['max'])) {
                    $error = sprintf(__('The answer to "%1$s" must be between %2$d and %3$d.', 'askoria'), $q['label'], $q['min'], $q['max']);
                    $value = '';
                }
            } elseif ($q['type'] === 'textarea') {
                $value = $raw !== null && is_string($raw) ? sanitize_textarea_field(wp_unslash($raw)) : '';
                if ($raw !== null && !is_string($raw)) {
                    $error = sprintf(__('The answer to "%s" is invalid.', 'askoria'), $q['label']);
                }
            } else {
                $value = $raw !== null && is_string($raw) ? sanitize_text_field(wp_unslash($raw)) : '';
                if ($raw !== null && !is_string($raw)) {
                    $error = sprintf(__('The answer to "%s" is invalid.', 'askoria'), $q['label']);
                }
                if ($value !== '' && isset($q['options'])
                    && !in_array($value, ASKORIA_Questions::option_values($q), true)) {
                    $error = sprintf(__('The answer to "%s" contains an invalid choice.', 'askoria'), $q['label']);
                    $value = '';
                }
            }

            if (in_array($q['type'], ['text', 'textarea'], true) && $value !== '') {
                $default_max = $q['type'] === 'textarea' ? 5000 : 1000;
                $max_length = $q['max_length'] ?? $default_max;
                if ($this->string_length($value) > $max_length) {
                    $error = sprintf(__('The answer to "%s" exceeds the maximum length of %d characters.', 'askoria'), $q['label'], $max_length);
                }
            }

            $empty = $value === '' || $value === [];
            if ($check_required && $q['type'] === 'checkbox' && $error === null) {
                $error = $this->checkbox_selection_error($q, $value);
            } elseif ($check_required && !empty($q['required']) && $empty && $error === null) {
                $error = sprintf(__('The question "%s" is required.', 'askoria'), $q['label']);
            }
            $data['answers'][$key] = $value;
            if ($error !== null) {
                $errors[$key] = $error;
            }
        }
        return $errors;
    }

    private function validate_complete_answers(array $survey, array &$data): array {
        foreach ($survey['pages'] as $index => $page) {
            $step = $index + 1;
            $errors = [];
            foreach ($page['questions'] as $question) {
                $key = $question['key'];
                if (!ASKORIA_Questions::question_is_visible($question, $data['answers'])) {
                    $data['answers'][$key] = $question['type'] === 'checkbox' ? [] : '';
                    continue;
                }

                $value = $data['answers'][$key] ?? ($question['type'] === 'checkbox' ? [] : '');
                $empty = $value === '' || $value === [];
                if ($empty && $question['type'] !== 'checkbox') {
                    if (!empty($question['required'])) {
                        $errors[$key] = sprintf(__('The question "%s" is required.', 'askoria'), $question['label']);
                    } else {
                        $data['answers'][$key] = $question['type'] === 'checkbox' ? [] : '';
                    }
                    continue;
                }

                $error = null;
                if (!is_string($value) && !is_int($value) && !is_array($value)) {
                    $error = sprintf(__('The answer to "%s" is invalid.', 'askoria'), $question['label']);
                } elseif ($question['type'] === 'checkbox') {
                    $option_values = ASKORIA_Questions::option_values($question);
                    if (!is_array($value) || !$this->is_list($value)
                        || count(array_filter($value, 'is_string')) !== count($value)
                        || array_diff($value, $option_values)
                        || count($value) !== count(array_unique($value))) {
                        $error = sprintf(__('The answer to "%s" contains invalid choices.', 'askoria'), $question['label']);
                    }
                } elseif ($question['type'] === 'scale') {
                    if (!is_int($value) || $value < $question['min'] || $value > $question['max']) {
                        $error = sprintf(__('The answer to "%1$s" must be between %2$d and %3$d.', 'askoria'), $question['label'], $question['min'], $question['max']);
                    }
                } elseif (in_array($question['type'], ['radio'], true)) {
                    if (!is_string($value) || !in_array($value, ASKORIA_Questions::option_values($question), true)) {
                        $error = sprintf(__('The answer to "%s" contains an invalid choice.', 'askoria'), $question['label']);
                    }
                } elseif (!is_string($value)) {
                    $error = sprintf(__('The answer to "%s" is invalid.', 'askoria'), $question['label']);
                } else {
                    $max_length = $question['max_length'] ?? ($question['type'] === 'textarea' ? 5000 : 1000);
                    if ($this->string_length($value) > $max_length) {
                        $error = sprintf(__('The answer to "%s" exceeds the maximum length of %d characters.', 'askoria'), $question['label'], $max_length);
                    }
                }

                if ($error === null && $question['type'] === 'checkbox') {
                    $error = $this->checkbox_selection_error($question, $value);
                }

                if ($error !== null) {
                    $errors[$key] = $error;
                } else {
                    $data['answers'][$key] = $value;
                }
            }
            if ($errors) {
                return [$step, $errors];
            }
        }
        return [null, []];
    }

    private function redirect_with_feedback(
        string $draft_key,
        array $data,
        string $draft,
        int $step,
        array $question_errors = [],
        array $global_errors = []
    ): void {
        $data['_feedback'] = [
            '_locale' => get_locale(),
            'questions' => $question_errors,
            'global' => $global_errors,
        ];
        set_transient($draft_key, $data, self::TRANSIENT_TTL);
        $this->redirect_to_step($step, $draft);
    }

    private function checkbox_selection_error(array $question, array $value): ?string {
        $limits = ASKORIA_Questions::checkbox_selection_limits($question);
        $selected_count = count($value);

        if ($selected_count < $limits['min']) {
            if ($selected_count === 0
                && !array_key_exists('min', $question)
                && !empty($question['required'])) {
                return sprintf(__('The question "%s" is required.', 'askoria'), $question['label']);
            }

            return sprintf(
                _n(
                    'The answer to "%2$s" must include at least %1$d option.',
                    'The answer to "%2$s" must include at least %1$d options.',
                    $limits['min'],
                    'askoria'
                ),
                $limits['min'],
                $question['label']
            );
        }

        if ($selected_count > $limits['max']) {
            return sprintf(
                _n(
                    'The answer to "%2$s" may include no more than %1$d option.',
                    'The answer to "%2$s" may include no more than %1$d options.',
                    $limits['max'],
                    'askoria'
                ),
                $limits['max'],
                $question['label']
            );
        }

        return null;
    }

    private function is_list(array $value): bool {
        return array_keys($value) === ($value ? range(0, count($value) - 1) : []);
    }

    private function string_length(string $value): int {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }
        preg_match_all('/./us', $value, $matches);
        return count($matches[0]);
    }

    private function verify_turnstile(): bool {
        if (!defined('ASKORIA_TURNSTILE_SECRET_KEY') || !defined('ASKORIA_TURNSTILE_SITE_KEY')) {
            return false;
        }
        $token = isset($_POST['cf-turnstile-response']) ? sanitize_text_field(wp_unslash($_POST['cf-turnstile-response'])) : '';
        if (!$token) {
            return false;
        }
        return $this->verification_provider->verify($token);
    }

    private function redirect_success(string $survey_id): void {
        $referer = wp_get_referer() ?: home_url('/');
        $url = remove_query_arg(['askoria_step', 'askoria_draft', 'askoria_done'], $referer);
        wp_safe_redirect(add_query_arg('askoria_done', $this->create_completion_token($survey_id), $url));
        exit;
    }

    private function is_public_rate_limited(string $kind): bool {
        $limit = $kind === 'submission'
            ? (defined('ASKORIA_SUBMISSION_RATE_LIMIT') ? (int) ASKORIA_SUBMISSION_RATE_LIMIT : self::SUBMISSION_LIMIT)
            : (defined('ASKORIA_NAVIGATION_RATE_LIMIT') ? (int) ASKORIA_NAVIGATION_RATE_LIMIT : self::NAVIGATION_LIMIT);
        $window = $kind === 'submission'
            ? (defined('ASKORIA_SUBMISSION_RATE_WINDOW') ? (int) ASKORIA_SUBMISSION_RATE_WINDOW : self::SUBMISSION_WINDOW)
            : (defined('ASKORIA_NAVIGATION_RATE_WINDOW') ? (int) ASKORIA_NAVIGATION_RATE_WINDOW : self::NAVIGATION_WINDOW);
        $identity = $this->rate_limit_identity();
        $key = 'askoria_rate_' . $kind . '_' . hash('sha256', $identity);
        $state = get_transient($key);
        $now = time();
        if (!is_array($state) || !isset($state['started_at'], $state['count'])
            || (int) $state['started_at'] + $window <= $now) {
            $state = ['started_at' => $now, 'count' => 0];
        }
        $count = (int) $state['count'];
        if ($count >= $limit) {
            return true;
        }
        $state['count'] = $count + 1;
        set_transient($key, $state, $window);
        return false;
    }

    private function rate_limit_identity(): string {
        if (function_exists('is_user_logged_in') && is_user_logged_in()
            && function_exists('get_current_user_id')) {
            $user_id = (int) get_current_user_id();
            if ($user_id > 0) {
                return 'user:' . $user_id;
            }
        }

        $ip = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : '';
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            $ip = 'unknown';
        }
        if (defined('ASKORIA_TRUSTED_PROXY_IPS') && is_array(ASKORIA_TRUSTED_PROXY_IPS)) {
            $trusted = ASKORIA_TRUSTED_PROXY_IPS;
            if ($ip !== 'unknown' && in_array($ip, $trusted, true)) {
                $forwarded = null;
                if (isset($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                    $parts = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
                    $forwarded = $parts[0] ?? null;
                } elseif (isset($_SERVER['HTTP_CF_CONNECTING_IP']) && is_string($_SERVER['HTTP_CF_CONNECTING_IP'])) {
                    $forwarded = trim($_SERVER['HTTP_CF_CONNECTING_IP']);
                }
                if (is_string($forwarded) && filter_var($forwarded, FILTER_VALIDATE_IP)) {
                    $ip = $forwarded;
                }
            }
        }
        return 'ip:' . $ip;
    }

    private function draft_key(string $survey_id, string $draft): string {
        return 'askoria_draft_' . hash('sha256', $survey_id . ':' . $draft);
    }

    private function create_completion_token(string $survey_id): string {
        $expires = time() + 600;
        $nonce = wp_generate_password(32, false, false);
        $signature = hash_hmac('sha256', $survey_id . '|' . $expires . '|' . $nonce, wp_salt('auth'));
        return $expires . '.' . $nonce . '.' . $signature;
    }

    private function is_valid_completion_token(string $survey_id, string $token): bool {
        if (!preg_match('/^([0-9]{10})\.([A-Za-z0-9]{32})\.([a-f0-9]{64})$/', $token, $matches)) {
            return false;
        }

        $expires = (int) $matches[1];
        if ($expires < time() || $expires > time() + 600) {
            return false;
        }
        $expected = hash_hmac('sha256', $survey_id . '|' . $matches[1] . '|' . $matches[2], wp_salt('auth'));
        return hash_equals($expected, $matches[3]);
    }

    private function redirect_to_step(int $step, string $draft): void {
        $referer = wp_get_referer() ?: home_url('/');
        $url = remove_query_arg(['askoria_done'], $referer);
        $url = add_query_arg(['askoria_step' => $step, 'askoria_draft' => $draft], $url);
        wp_safe_redirect($url);
        exit;
    }
}
