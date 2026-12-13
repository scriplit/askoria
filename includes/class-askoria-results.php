<?php
if (!defined('ABSPATH')) {
    exit;
}

class ASKORIA_Results {
    public static function summarize(array $revision, array $response_answers): array {
        $summary = self::new_summary($revision);
        foreach ($response_answers as $answers) {
            self::add_response($summary, is_array($answers) ? $answers : []);
        }
        return self::finalize_summary($summary);
    }

    public static function new_summary(array $revision): array {
        $questions = [];

        foreach ($revision['pages'] as $page) {
            foreach ($page['questions'] as $question) {
                $summary = [
                    'label' => $question['label'],
                    'type' => $question['type'],
                    'answered_count' => 0,
                    'option_counts' => [],
                    'scale_counts' => [],
                    'average' => null,
                    'observed_range' => null,
                    'scale_sum' => 0,
                    'scale_min' => null,
                    'scale_max' => null,
                    'min' => $question['min'] ?? null,
                    'max' => $question['max'] ?? null,
                ];

                if (in_array($question['type'], ['radio', 'checkbox'], true)) {
                    foreach ($question['options'] as $option) {
                        $summary['option_counts'][$option['value']] = [
                            'label' => $option['label'],
                            'count' => 0,
                        ];
                    }
                }

                $questions[$question['key']] = $summary;
            }
        }

        return [
            'response_count' => 0,
            'questions' => $questions,
        ];
    }

    public static function add_response(array &$summary, array $answers): void {
        $summary['response_count']++;
        foreach ($summary['questions'] as $key => &$question) {
            if (!array_key_exists($key, $answers)) {
                continue;
            }
            $answer = $answers[$key];

            if ($question['type'] === 'radio' && is_string($answer)
                && isset($question['option_counts'][$answer])) {
                $question['option_counts'][$answer]['count']++;
                $question['answered_count']++;
            } elseif ($question['type'] === 'checkbox' && is_array($answer)) {
                $selected = [];
                foreach ($answer as $value) {
                    if (is_string($value) && isset($question['option_counts'][$value])) {
                        $selected[$value] = true;
                    }
                }
                foreach (array_keys($selected) as $value) {
                    $question['option_counts'][$value]['count']++;
                }
                if ($selected) {
                    $question['answered_count']++;
                }
            } elseif ($question['type'] === 'scale') {
                if (!is_int($answer) && !is_string($answer)) {
                    continue;
                }
                $value = filter_var($answer, FILTER_VALIDATE_INT);
                if ($value === false || $value < $question['min'] || $value > $question['max']) {
                    continue;
                }
                $question['scale_counts'][$value] = ($question['scale_counts'][$value] ?? 0) + 1;
                $question['answered_count']++;
                $question['scale_sum'] += $value;
                $question['scale_min'] = $question['scale_min'] === null
                    ? $value
                    : min($question['scale_min'], $value);
                $question['scale_max'] = $question['scale_max'] === null
                    ? $value
                    : max($question['scale_max'], $value);
            } elseif (in_array($question['type'], ['text', 'textarea'], true)
                && is_string($answer) && trim($answer) !== '') {
                $question['answered_count']++;
            }
        }
        unset($question);
    }

    public static function finalize_summary(array $summary): array {
        foreach ($summary['questions'] as &$question) {
            if ($question['type'] === 'scale' && $question['answered_count'] > 0) {
                ksort($question['scale_counts'], SORT_NUMERIC);
                $question['average'] = (float) ($question['scale_sum'] / $question['answered_count']);
                $question['observed_range'] = [$question['scale_min'], $question['scale_max']];
            }
            unset(
                $question['scale_sum'],
                $question['scale_min'],
                $question['scale_max'],
                $question['min'],
                $question['max']
            );

            foreach ($question['option_counts'] as &$option) {
                $option['percentage'] = $question['answered_count'] > 0
                    ? round($option['count'] * 100 / $question['answered_count'], 1)
                    : 0.0;
            }
            unset($option);

            foreach ($question['scale_counts'] as $value => $count) {
                $question['scale_counts'][$value] = [
                    'count' => $count,
                    'percentage' => $question['answered_count'] > 0
                        ? round($count * 100 / $question['answered_count'], 1)
                        : 0.0,
                ];
            }
        }
        unset($question);
        return $summary;
    }

    public static function is_group_suppressed(array $question, int $threshold): bool {
        if ($question['answered_count'] < $threshold) {
            return true;
        }

        $counts = $question['type'] === 'scale'
            ? array_column($question['scale_counts'], 'count')
            : array_column($question['option_counts'], 'count');
        foreach ($counts as $count) {
            if ($count > 0 && $count < $threshold) {
                return true;
            }
        }
        return false;
    }

    public static function csv_safe_cell($value): string {
        $cell = is_scalar($value) ? (string) $value : '';
        if (preg_match('/^[\s\p{C}]*[=+\-@]/u', $cell) === 1
            || preg_match('/^[\x00-\x20\x7F]*[=+\-@]/', $cell) === 1) {
            return "'" . $cell;
        }
        return $cell;
    }

    public static function write_csv_row($stream, array $cells): bool {
        return fputcsv(
            $stream,
            array_map([self::class, 'csv_safe_cell'], $cells),
            ';',
            '"',
            ''
        ) !== false;
    }

    public static function is_valid_utf8(string $value): bool {
        return preg_match('//u', $value) === 1;
    }

    public static function csv_schema(
        array $response_revisions,
        array $revisions
    ): array {
        $columns = [];
        $unique_revisions = [];
        foreach ($response_revisions as $response_revision) {
            $survey_id = (string) $response_revision['survey_id'];
            $version = (int) $response_revision['survey_version'];
            $unique_revisions[$survey_id . "\0" . $version] = [
                'survey_id' => $survey_id,
                'version' => $version,
            ];
        }

        foreach ($unique_revisions as $response_revision) {
            $survey_id = $response_revision['survey_id'];
            $version = $response_revision['version'];
            $revision = $revisions[$survey_id][$version] ?? null;
            if (!is_array($revision)) {
                continue;
            }
            foreach ($revision['pages'] as $page) {
                foreach ($page['questions'] as $question) {
                    $column_key = $survey_id . "\0" . $version . "\0" . $question['key'];
                    $columns[$column_key] = [
                        'survey_id' => $survey_id,
                        'survey_version' => $version,
                        'key' => $question['key'],
                        'label' => $survey_id . ' — v' . $version . ' — ' . $question['label'],
                        'question' => $question,
                    ];
                }
            }
        }

        $headers = ['ID', 'Date UTC', 'Survey ID', 'Survey version', 'Definition available'];
        foreach ($columns as $column) {
            $headers[] = $column['label'];
        }

        foreach ($headers as $header) {
            if (!self::is_valid_utf8($header)) {
                return new WP_Error('askoria_export_encoding', __('An export header is not valid UTF-8.', 'askoria'));
            }
        }
        return ['headers' => $headers, 'columns' => $columns];
    }

    public static function csv_data_row(
        array $row,
        array $columns,
        array $revisions
    ) {
        $answers = json_decode((string) $row['answers'], true);
        if (!is_array($answers)) {
            return new WP_Error('askoria_export_answers', __('A response contains invalid answer data and cannot be exported.', 'askoria'));
        }
        $survey_id = (string) $row['survey_id'];
        $version = (int) $row['survey_version'];
        $revision_available = isset($revisions[$survey_id][$version]);
        $line = [
            $row['id'],
            $row['submitted_at'],
            $row['survey_id'],
            $row['survey_version'],
            $revision_available ? 'Yes' : 'No',
        ];
        foreach ($columns as $column) {
            $value = $column['survey_id'] === $survey_id
                && $column['survey_version'] === $version
                ? ($answers[$column['key']] ?? '')
                : '';
            $line[] = ASKORIA_Questions::format_answer($column['question'], $value);
        }

        foreach ($line as $cell) {
            $cell = is_scalar($cell) ? (string) $cell : '';
            if (!self::is_valid_utf8($cell)) {
                return new WP_Error('askoria_export_encoding', __('An export value is not valid UTF-8.', 'askoria'));
            }
        }
        return $line;
    }

    public static function build_csv_rows(
        array $rows,
        array $revisions
    ) {
        $response_revisions = [];
        foreach ($rows as $row) {
            $survey_id = (string) $row['survey_id'];
            $response_revisions[] = [
                'survey_id' => $survey_id,
                'survey_version' => (int) $row['survey_version'],
            ];
        }
        $schema = self::csv_schema($response_revisions, $revisions);
        if (is_wp_error($schema)) {
            return $schema;
        }
        $csv_rows = [$schema['headers']];
        foreach ($rows as $row) {
            $line = self::csv_data_row($row, $schema['columns'], $revisions);
            if (is_wp_error($line)) {
                return $line;
            }
            $csv_rows[] = $line;
        }
        return $csv_rows;
    }
}
