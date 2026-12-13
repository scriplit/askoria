# Askoria survey YAML generation guide

Use this guide to turn a user's survey brief or free-form questions into a
complete Askoria survey definition. Generate the survey in the user's language.
Return the YAML in the conversation; do not create or modify files unless the
user explicitly asks.

## Generation instructions

- Treat details supplied by the user as authoritative. Infer reasonable
  question types, technical identifiers, metadata, and answer choices when
  details are missing; list those inferences after the YAML.
- Do not invent conditional visibility logic. Add `visible_when` only when
  the user requests or describes it.
- Use a unique `survey_id`. For a new survey, use version `1`; derive
  lowercase, stable IDs and question keys from the content when not supplied.
- Use `^[a-z0-9][a-z0-9_-]*$` for `survey_id`, page IDs, question keys, and
  option values. Each identifier starts with a lowercase letter or digit;
  underscores and hyphens are allowed after the first character. Keep
  separators simple and readable rather than repeating or trailing them.
- Make `required` explicit for every question. Infer it from the brief and
  identify the inference after the YAML.
- Use only the fields and types described below. Keep comments and explanations
  outside the YAML so the definition can be copied directly into Askoria.
- If the user requests a feature the schema does not support, explain the
  limitation and suggest the closest supported alternative rather than
  producing invalid YAML.

## Definition schema

The top-level YAML document is a mapping with:

- `survey_id`: unique identifier matching `^[a-z0-9][a-z0-9_-]*$`, at most
  100 characters.
- `version`: integer greater than or equal to 1.
- `title` and `description`: non-empty strings.
- `pages`: non-empty ordered list of pages.
- Optional `completion`: mapping with a non-empty string `message`.

Each page has:

- `id`: unique identifier matching `^[a-z0-9][a-z0-9_-]*$`.
- `title`: non-empty string.
- `questions`: ordered list of questions.

Each question has a unique `key` matching `^[a-z0-9][a-z0-9_-]*$`, a
non-empty `label`, a supported `type`, and a boolean `required`. Optional
`help` and `accessible_description` values must be strings.

Supported question types:

- `text`: string answer. Optional `max_length` is an integer from 1 to 1,000;
  the default is 1,000.
- `textarea`: string answer. Optional `max_length` is an integer from 1 to
  5,000; the default is 5,000.
- `radio`: one selected option.
- `checkbox`: a list of selected options. Optional integer `min` and `max`
  limit the number selected. If `min` is omitted, its effective value is 1
  when `required: true` and 0 otherwise. If `max` is omitted, its effective
  value is the number of options. An explicit `min` must be non-negative and
  strictly less than the number of options. A required checkbox cannot have
  explicit `min: 0`. An explicit `max` must be non-negative, no greater than
  the number of options, and at least the effective minimum.
- `scale`: integer answer between integer `min` and `max`; `min` must be less
  than `max`.

`radio` and `checkbox` questions require a non-empty `options` list. Every
option must be a mapping with exactly:

- `value`: unique stable value matching `^[a-z0-9][a-z0-9_-]*$`.
- `label`: non-empty string shown to the respondent.

Optional `max_length` applies only to `text` and `textarea`.

## Conditional questions

Use `visible_when` only when requested. It must contain exactly a `question`
and an `equals` string. The referenced question must be an earlier `radio`
question, and `equals` must match one of its stable option values:

```yaml
visible_when:
  question: service_helped
  equals: very_helpful
```

## Accepted YAML syntax

Askoria uses a restricted YAML parser. Generate block-style mappings and
sequences with spaces and indentation in multiples of two. Supported scalars
include strings, integers, `true`/`false`, `null`/`~`, and `[]`. For strings,
use single quotes (escape an apostrophe by doubling it) or JSON-compatible
double quotes. Avoid tabs, duplicate keys, aliases, anchors, tags, flow
mappings, and multiline block scalars. The complete YAML document must not
exceed 250,000 bytes.

## Complete example

```yaml
survey_id: service_feedback
version: 1
title: Service feedback
description: A short survey about the customer service experience.
pages:
  - id: customer_experience
    title: Experience
    questions:
      - key: service_helped
        label: Was the service helpful?
        type: radio
        required: true
        options:
          - value: very_helpful
            label: Yes
          - value: not_helpful
            label: No
```

When generating a survey, return the complete YAML first, followed by a short
list of assumptions such as inferred IDs, question types, or answer choices.
