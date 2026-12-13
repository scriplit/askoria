# Askoria

Askoria (Anonymous Survey Kit for Online Research, Insights and Analytics) is
a WordPress plugin for creating and running multi-page surveys.
Respondents can complete surveys without a WordPress account.

## Disclaimer

This plugin allows you to create anonymous surveys, but **using this plugin does not automatically ensure compliance with any applicable data protection or privacy legislation**.

As the website administrator or plugin user, you are solely responsible for ensuring that your use of this plugin complies with all applicable laws and regulations in the countries where you operate, including GDPR requirements where applicable.

Please note that anonymity alone does not guarantee legal compliance. Your website configuration, hosting environment, server logs, cookies, analytics tools, and other third-party services may also affect the privacy and anonymity of survey respondents.

**The plugin author accepts no responsibility or liability for any misuse of the plugin, data processing practices, privacy violations, or legal consequences resulting from its use.**

By using this plugin, you acknowledge that you are responsible for ensuring its lawful use.

## Installation and setup

Askoria requires WordPress 6.2 or later and PHP 8.0 or later.

1. Upload the plugin ZIP under **Plugins > Add New > Upload Plugin**, then
   activate **Askoria**.
2. Create a Cloudflare Turnstile widget for your site's domain. Add its site
   and secret keys to `wp-config.php`, before the “That's all, stop editing”
   line:

   ```php
   define('ASKORIA_TURNSTILE_SITE_KEY', 'YOUR_PUBLIC_KEY');
   define('ASKORIA_TURNSTILE_SECRET_KEY', 'YOUR_SECRET_KEY');
   ```

3. Create a WordPress page and add the Askoria **shortcode**.

## Display a survey

Use `[askoria]` to display the default survey `cadre-vie`, provided as an example.
To display another survey, use its ID from the survey list in **Askoria**:

```text
[askoria survey_id="your-survey-id"]
```

The plugin interface follows the active WordPress site language. Respondent
survey text comes from the selected survey definition and does not change with
the site locale. On fresh installations, a Polish survey is available as
`cadre-vie-pl`:

```text
[askoria survey_id="cadre-vie-pl"]
```

To check the interface translations, select French or Polish under
**Settings > General > Site Language**, save, and reload the Askoria admin page.

## Manage surveys and responses

Users with the WordPress `manage_options` capability can create and edit
surveys in **Askoria**. The survey editor accepts validated YAML;
each survey's ID is used to select it in a shortcode.

The Askoria admin page lets authorized users filter responses by survey and
version, view individual responses, see available aggregate statistics, and
export matching responses as CSV.

## Generate survey YAML with an AI

Use [`AI-SURVEY-GENERATION.md`](./AI-SURVEY-GENERATION.md) to guide an AI
assistant from a free-form question list to Askoria YAML. In ChatGPT, attach or
paste the guide; in Copilot, reference it in the chat. Describe the survey and
questions, review the assistant's assumptions, then copy the YAML into the
survey editor in **Askoria**. The assistant returns YAML in the chat and does
not create a file by default.

### Example ChatGPT session

**You** (with `AI-SURVEY-GENERATION.md` attached):

> Create a short survey about customer service. Use the question “Was the
> service helpful?” and make it required. Infer reasonable answer choices.
> Return complete Askoria YAML and list your assumptions. Do not create a file.

**ChatGPT:**

Assumptions: I used a new survey ID and version 1, inferred one page and the
question key, and treated the question as a yes/no radio question.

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

Aggregate statistics remain unavailable until the data controller approves
a minimum group size and it is configured in `wp-config.php`:

```php
define('ASKORIA_MIN_GROUP_SIZE', 5);
```

Use only a controller-approved value. Respondents complete the survey's pages
and, on the final page, must pass Turnstile verification and confirm
submission.
