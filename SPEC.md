# Askoria: current implementation reference

This document describes the implementation present in the repository at the
time of inspection. It records source behavior, stored data, bundled
survey handling, and test coverage; it is not a target-state specification.

## 1. Plugin entry point

`askoria.php` identifies Askoria as version `0.7.0`, requires WordPress 6.2
and PHP 8.0, and defines `ASKORIA_VERSION`, `ASKORIA_FILE`, `ASKORIA_PATH`,
and `ASKORIA_URL`. It loads the activator, questions, results, public, and
admin classes. Activation calls `ASKORIA_Activator::activate()`. On
`plugins_loaded`, the plugin attempts a database upgrade and registers public
behavior; admin behavior is registered only when `is_admin()` is true.
The plugin uses the `askoria` text domain and loads local catalogs from
`languages/`; interface translations follow the active WordPress locale.

The plugin has one public shortcode, `[askoria]`. Its default survey ID is
`cadre-vie`; another survey is selected with an attribute such as
`[askoria survey_id="ptn"]`.

## 2. Database and upgrades

The database schema version stored in the `askoria_db_version` option is
`0.5.0`. This is distinct from the plugin version `0.7.0`. The activator
creates three tables using the active WordPress table prefix:

### `{prefix}askoria_submissions`

| Column | Definition / use |
| --- | --- |
| `id` | Unsigned auto-increment primary key |
| `survey_id` | `VARCHAR(100)`, defaults to `cadre-vie` |
| `survey_version` | Unsigned integer, defaults to `1` |
| `answers` | `LONGTEXT` containing JSON |
| `idempotency_token` | Nullable `VARCHAR(64)`, unique index |
| `submitted_at` | `DATETIME`, recorded in UTC by the submission handler |

There are additional indexes on `survey_id` and `submitted_at`. The table's
engine is not explicitly specified in the `CREATE TABLE` statement passed to
`dbDelta`.

### `{prefix}askoria_surveys`

Stores one current YAML definition per `survey_id`, with `created_at` and
`updated_at` timestamps. The activator explicitly changes this table to
InnoDB.

### `{prefix}askoria_survey_revisions`

Stores YAML snapshots keyed by `(survey_id, version)`, with a `created_at`
timestamp and an index on that timestamp. The activator explicitly changes
this table to InnoDB. Survey definitions and their revisions are saved in
transactions; the submissions table is not part of those transactions.

On activation and on `plugins_loaded`, upgrades are skipped only when the
stored schema version is current and all three tables exist. Otherwise the
activator loads WordPress's upgrade helpers, creates/updates tables, checks
that all three exist, and ensures the survey and revision tables use InnoDB.
Failure to create/verify tables or enable InnoDB ends through `wp_die`.

For a stored schema version older than `0.5.0`, the upgrade checks whether
the submissions table has a legacy `survey_key` column and, if so, copies it
to `survey_id`. Whenever the upgrade path runs (because the schema version
is old or a required table is missing), it also:

* Copies legacy `ecv_survey_title` and `ecv_survey_description` options into
  their `askoria_` equivalents when the latter do not already exist.
* Imports from `{prefix}ecv_submissions` only if that table exists and the
  Askoria submissions table has zero rows. The import copies `id`,
  `survey_key` as `survey_id`, `answers`, and `submitted_at`, and
  sets `survey_version` to `1`. It uses `INSERT IGNORE`.
* Seeds the default survey from `surveys/cadre-vie.yaml` if its ID is not
  already stored. Existing `askoria_survey_title` and
  `askoria_survey_description` options, when non-empty strings, replace the
  corresponding top-level YAML values during seeding.
* On a genuinely fresh installation only, also seeds
  `surveys/cadre-vie-pl.yaml` as the separate `cadre-vie-pl` survey. Existing
  Askoria tables, legacy survey data, or legacy survey options prevent this
  seed; current installations are not backfilled.
* Archives current survey definitions into the revisions table when their
  current revision is not yet present.

After these operations the activator writes `askoria_db_version = 0.5.0`.

## 3. Survey definitions, parsing, and revision history

Survey definitions are YAML strings stored in the database. The bundled
`surveys/cadre-vie.yaml` seeds the default survey, and
`surveys/cadre-vie-pl.yaml` seeds the separate Polish survey on fresh
installations only. Other YAML files in the `surveys` directory are not
automatically imported. At the time of inspection, `surveys/ptn.yaml` is
present in the worktree and validates as a survey definition, but default
seeding does not load it.

The custom parser accepts block-style mappings and sequences and scalar
strings, integers, booleans (`true`/`false`), `null`/`~`, and the empty list
`[]`. It handles single-quoted strings (including doubled apostrophes) and
JSON-compatible double-quoted strings. Blank lines and whole-line comments
are ignored. Indentation must use spaces in multiples of two. It rejects
tabs, duplicate mapping keys, and unsupported YAML syntax such as aliases,
anchors, tags, flow mappings, and multiline block scalars. The maximum YAML
document size is 250,000 bytes.

A valid survey has:

* A unique `survey_id` matching `^[a-z0-9][a-z0-9_-]*$`, at most 100
  characters; and an integer `version` of at least 1.
* Non-empty string `title` and `description`.
* A non-empty ordered `pages` list. Every page has a unique `id` matching
  `^[a-z0-9][a-z0-9_-]*$`, a non-empty title, and a question list.
* Questions with unique `key` values matching
  `^[a-z0-9][a-z0-9_-]*$`, non-empty labels, a supported type, and a boolean
  `required`.
* Optional string `help` and `accessible_description` fields.

The supported question types are:

* `text`: string answer; default maximum length 1,000 characters, configurable
  from 1 through 1,000.
* `textarea`: string answer; default maximum length 5,000 characters,
  configurable from 1 through 5,000.
* `radio`: one option value.
* `checkbox`: a list of option values, with optional integer `min` and `max`
  selection limits. An omitted `min` is 1 when `required` is true and 0
  otherwise; an omitted `max` is the number of options. An explicit `min`
  must be non-negative and strictly less than the number of options. `max`
  must be non-negative, no greater than the number of options, and at least
  the effective minimum. A required checkbox cannot explicitly set `min: 0`.
  Without explicit limits, existing required/optional behavior is preserved.
* `scale`: integer answer between integer `min` and `max`, where `min < max`.

Radio and checkbox questions require a non-empty list of mappings, each with
a unique stable `value` matching `^[a-z0-9][a-z0-9_-]*$` and a non-empty
display `label`. This is the same identifier pattern used by `survey_id`,
page IDs, and question keys: the first character is a lowercase letter or
digit, and subsequent characters may also include hyphens and underscores.
String-only legacy options are rejected. Text-length limits are rejected on
types other than text and textarea.

Questions support `visible_when`, containing exactly string fields `question`
and `equals`. The referenced source must be a radio question with that option
value, and must appear earlier in the flattened question order. Conditions
compare stable option values, not display labels. When a conditional question
is hidden, its submitted answer is cleared. The optional `completion` mapping
may contain a non-empty string `message`.

`ASKORIA_Questions` reads and validates current definitions from the surveys
table and reads archived definitions by `(survey_id, version)`. Revision
lookups validate that the YAML's ID and version agree with the database key.
For submissions, `verify_revision()` requires the current parsed definition
to match its archived revision after canonicalizing mappings; mapping key
order does not affect that comparison.

Creating a survey stores the current YAML and its first archived revision in
one transaction. Editing locks the current row, rejects a changed
`survey_id`, rejects decreasing versions, and requires a version increase
when parsed content changes. Formatting-only changes may keep the same
version. A new version is archived and the current definition updated within
one transaction. Archived revisions cannot be overwritten or reused. When
an older current definition has no archived copy, editing first archives it.

Radio values, checkbox values, and scale values are stored as compact answer
data. Display and export resolve radio and checkbox values to labels using
the exact survey revision for that response. If the revision is unavailable,
the admin response view falls back to answer keys and raw values.

## 4. Public questionnaire behavior

The public class registers the shortcode, `admin_post_nopriv_askoria_step`
and `admin_post_askoria_step` handlers, and frontend asset registration.
Bootstrap 5.3.3 CSS and JavaScript are registered from jsDelivr; Askoria's
own CSS and JavaScript are local. Those assets are enqueued when the shortcode
is rendered. Cloudflare's Turnstile script is enqueued on the final page.

The shortcode loads the selected survey from the database. An unavailable or
invalid survey produces a short error message. The initial page is step 1;
the requested step is clamped to the available page range. The form shows the
survey title/description, current page title, progress, and questions for
that page. It supports back and next navigation, radio/checkbox/scale/text/
textarea inputs, conditional visibility, restored draft values, and inline
validation feedback. The final page shows a Turnstile widget and a required
confirmation checkbox. When JavaScript is active, its browser validation uses
the localized Askoria confirmation message; the server also checks the value
during submission. No separate confirmation field is stored.

Each draft is identified by a random 32-character token. Draft contents are
stored as WordPress transients for two hours, under a key derived from the
survey ID and a SHA-256 hash of the token. Draft state includes the survey ID
and version, answers, and an idempotency token. A draft whose survey version
no longer matches cannot be resumed. Error feedback is placed in the
transient and shown after redirect.

Each POST is limited to 65,536 bytes by `CONTENT_LENGTH`. Navigation requests
are rate-limited to 60 per hour by default; final submissions to 10 per ten
minutes. The defaults can be overridden using:

* `ASKORIA_NAVIGATION_RATE_LIMIT`
* `ASKORIA_NAVIGATION_RATE_WINDOW` (seconds)
* `ASKORIA_SUBMISSION_RATE_LIMIT`
* `ASKORIA_SUBMISSION_RATE_WINDOW` (seconds)

Rate-limit state is held in transients. Logged-in requests are keyed by
WordPress user ID; other requests are keyed by `REMOTE_ADDR`. Forwarded
addresses are considered only when the direct address is in the array
`ASKORIA_TRUSTED_PROXY_IPS`; the first `X-Forwarded-For` value is preferred,
otherwise `CF-Connecting-IP` is considered. Invalid/missing addresses use
the identity `unknown`.

Every step checks a step-specific WordPress nonce. Input is unslashed and
sanitized, then validated server-side. The handler validates option
membership, checkbox list shape, uniqueness, and configured selection limits,
scale bounds, and text lengths. Configured checkbox limits are shown to
respondents and enforced on each step and during final validation. On the final
page the handler also revalidates the complete answer set, including earlier
steps. Hidden conditional answers are cleared. A changed survey version
rejects the draft.

Final submissions require the confirmation checkbox and a successful
Turnstile verification. Turnstile uses the Cloudflare Siteverify endpoint
with a 10-second timeout. Production responses must have the expected action
(default `askoria-submit`), a challenge timestamp no older than five minutes
or more than one minute in the future, and—when configured—a matching
hostname. `ASKORIA_TURNSTILE_HOSTNAME` is preferred; the legacy
`ASKORIA_TURNSTILE_EXPECTED_HOST` is also recognized. Three exact Cloudflare
test secret keys are treated specially: action/hostname checks and freshness
checks are skipped, but a parseable challenge timestamp is still required.
`ASKORIA_TURNSTILE_SITE_KEY` and `ASKORIA_TURNSTILE_SECRET_KEY` must both be
defined for the form to pass verification. Provider and metadata failures
are logged with generic messages.

The final insert stores `survey_id`, `survey_version`, JSON answers, the
idempotency token, and a UTC `submitted_at`. The unique token index and
pre/post-insert lookups make repeated requests with the same token redirect
to success rather than creating another response. If an insert fails for
another reason, the error is logged and the draft is retained for retry. On
success the draft is deleted and the respondent is redirected with a signed
completion token. The token is scoped to the survey, expires after ten
minutes, and is verified with an HMAC using the WordPress auth salt.

## 5. Administration and response access

The admin menu is registered under **Askoria** and requires the
`manage_options` capability. Its single page lists surveys, IDs, titles,
versions, page counts, shortcodes, and response counts. The YAML editor
supports creating and editing surveys. The handler checks capability and a
nonce, validates the requested operation, and calls the survey save logic.
On validation/save failure it temporarily stores the submitted YAML and
error for the current user, then redirects back to the editor.

Responses can be filtered by survey and, after choosing a survey, version.
Invalid or unavailable filter values produce an error. Results are ordered
newest-first by submission time and ID and paginated 25 rows at a time. The
list shows response ID, survey, version, UTC date, and a link to view
answers. Individual response details are loaded by ID and displayed using
the exact archived revision. If that revision is missing, a warning is shown
and keys/values are displayed without revision labels.

Both individual response access and the response list are inside the
`manage_options`-protected admin page. CSV export separately checks
`manage_options` and an export nonce. Export scope follows the selected
survey/version filters.

## 6. Statistics

Statistics are hidden unless `ASKORIA_MIN_GROUP_SIZE` is defined as an
integer or digit-only string greater than or equal to 1. With an absent or
invalid value, the admin page displays an explanatory notice and does not
render aggregates.

The aggregation scope follows the selected response filters and is bounded
to the maximum response ID found when the page is rendered. Rows are read in
batches of 250 and grouped by exact survey ID and version. If a group's
revision is unavailable, the page can show its total response count after
the threshold is met, but cannot calculate question statistics.

For an available revision, statistics include:

* Radio and checkbox option counts and percentages.
* Scale count/percentage distribution, mean, and observed range. Values
  outside the definition's range are ignored.
* Counts of non-empty text/textarea answers; text contents are not included
  in the aggregate output.
* A per-question count of responses with usable answers.

Percentages use usable answers for that question as the denominator.
Checkbox options are counted independently, so their percentages can sum to
more than 100%. A question's aggregates are suppressed if its usable-answer
count is below the configured threshold or if any nonzero answer-category
count is below it. Zero-count categories do not trigger suppression.

## 7. CSV export

CSV generation snapshots the maximum matching response ID, then reads rows
in ascending ID batches of 250. It builds question columns for each
available survey/version revision represented in the export. Columns are
scoped by survey ID and version; a response does not populate columns for a
different revision. Missing revisions are indicated by a `Definition
available` field, and have no question columns inferred from a newer
definition.

Base columns are ID, UTC date, survey ID, survey version, and definition
availability. Headers identify survey, version, and question label. Answer
values use revision-specific labels where possible.

The response is UTF-8 CSV with a byte-order mark and semicolon delimiter.
CSV is first written to a PHP temporary stream with a 2 MiB in-memory
threshold, then streamed as a dated download. Invalid UTF-8 in headers or
values and invalid JSON answers fail the export. Cells beginning with
spreadsheet formula markers (`=`, `+`, `-`, or `@`) after leading whitespace
or control characters are prefixed with an apostrophe.

## 9. Frontend assets

`assets/js/app.js` reads saved answers from a form data attribute, evaluates
each `data-askoria-condition-question` against the source radio answer, and
hides/shows conditional fields. It disables controls in hidden containers
and refreshes on `change`, `input`, and initial load. It does not implement
submission validation.

`assets/css/style.css` sets the survey card maximum width to 860px, adjusts
card styling, progress-bar height, fieldset/legend layout, and minimum scale
button width. Bootstrap styling and JavaScript are loaded remotely from
jsDelivr version 5.3.3.

## 10. Test harness and test coverage

`tests/run.php` is a standalone PHP test script. It defines WordPress
function stubs, a `WP_Error` substitute, a `TestWpDie` exception, and a
`FakeWpdb`; it then loads the plugin classes directly. It does not boot a
WordPress installation or exercise a real database, web server, browser, or
Cloudflare endpoint.

The test script covers survey YAML validation; stable option values;
condition evaluation and hidden-answer clearing; server-side answer
validation; rendering of final-page controls;
draft completion tokens and their survey scoping; table detection and
migration behavior; revision creation, immutability, and version checks;
statistics calculations and suppression; CSV schema, revision-specific
labels, formula neutralization, and UTF-8 rejection;
Turnstile response metadata and provider substitution; response filtering,
pagination, statistics gating, admin capability checks, and export nonce
checks.

The harness's fake database implements only the query patterns needed by
these tests. Passing the script verifies the exercised class-level behavior,
not WordPress integration or deployment configuration.

## 11. Supporting schema reference

`database-schema-reference.sql` is an illustrative SQL reference for the
submissions and surveys tables. It does not include the survey revisions
table. The activator source is authoritative for the schema actually
created, including WordPress's runtime table prefix and the revision table.
