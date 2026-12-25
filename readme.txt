=== FormWatch Spoke ===
Contributors: formwatch
Tags: forms, monitoring, contact form 7, elementor, wpforms, gravity forms, fluent forms
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

Companion plugin for your FormWatch dashboard. Lets it test this site's forms safely and report problems.

== Description ==
* Accepts test submissions signed with your private secret and lets only those through CAPTCHA / spam checks (reCAPTCHA, Cloudflare Turnstile, hCaptcha, Akismet, CleanTalk).
* Keeps test leads out of the client's inbox (redirect/block) and removes them from entry lists (Gravity Forms, WPForms, Fluent Forms, Elementor Submissions, Flamingo, Ninja Forms).
* Reports whether WordPress could send the notification email, and when email sending fails for real visitors.
* Lists the site's forms (Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Elementor Pro Forms) so the dashboard can import them.

== Installation ==
1. Plugins → Add New → Upload Plugin → choose formwatch-spoke.zip → Activate.
2. Settings → FormWatch: paste the Dashboard URL, Site ID and Secret shown in your dashboard, then "Save & test connection".
