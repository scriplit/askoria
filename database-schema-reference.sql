-- Illustrative reference: the table is created automatically when the plugin
-- is activated by includes/class-askoria-activator.php.
CREATE TABLE wp_askoria_submissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    survey_id VARCHAR(100) NOT NULL DEFAULT 'cadre-vie',
    survey_version INT UNSIGNED NOT NULL DEFAULT 1,
    answers LONGTEXT NOT NULL,
    idempotency_token VARCHAR(64) NULL,
    submitted_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY survey_id (survey_id),
    UNIQUE KEY idempotency_token (idempotency_token),
    KEY submitted_at (submitted_at)
);

CREATE TABLE wp_askoria_surveys (
    survey_id VARCHAR(100) NOT NULL,
    definition_yaml LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (survey_id)
);
