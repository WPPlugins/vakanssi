# Security policy

Vakanssi stores candidate personal data, including CV files. Security reports are
welcome and taken seriously.

## Reporting a vulnerability

Email **security@vakanssi.com**. Please do not open a public issue, a WordPress.org
support-forum thread, or a social-media post before we have had a chance to ship a fix.

Helpful things to include, as far as you have them:

- The Vakanssi version, plus WordPress and PHP versions.
- Steps to reproduce, ideally against a clean install.
- What an attacker gains: whose data, and what privileges they need to start with.
- Any proof-of-concept request, payload, or patch you are willing to share.

Please test only against sites you own or have written permission to test. Do not
access, modify, or exfiltrate other people's candidate data while investigating.

## What to expect

Vakanssi is maintained by one person, so these are realistic commitments rather than
enterprise SLAs:

| Stage | Target |
| --- | --- |
| Acknowledgement that your report arrived | 3 business days |
| Initial assessment, with a severity and a rough timeline | 7 days |
| Fix released | Depends on severity; critical issues take priority over all other work |

If you have not heard back within a week, please assume the mail went astray and send
a follow-up rather than concluding the report was ignored.

## Supported versions

Only the most recent release receives security fixes. Vakanssi is pre-1.0 and ships
small, frequent releases, so there are no maintenance branches and no backports. If
you are running an older version, updating is the fix.

## Scope

**In scope:** the plugin's own PHP, JavaScript, REST routes, admin screens,
candidate-facing templates, file storage and download paths, and its build output.

**Out of scope:** the host's server configuration, other plugins and themes,
WordPress core itself, social engineering, self-XSS, missing security headers with no
demonstrated impact, and anything that requires an already-compromised administrator
account.

## Design decisions that are not vulnerabilities

These are deliberate and documented. Reporting them is not wasted effort, but the
answer will be that they are working as intended:

- **CV access is capability-based.** Any user holding the hiring capability can view
  any candidate's CV. This is a documented design choice, not an access-control flaw,
  and the plugin's documentation does not claim otherwise.
- **Storage inside the web root.** By default Vakanssi stores candidate files in a
  guarded `uploads/vakanssi` folder, under random 128-bit names. It verifies
  over HTTP whether that folder is actually reachable, and warns the administrator with
  the exact rule to add if it is. A site that ignores that warning is misconfigured, and
  the plugin says so.
- **`VAKANSSI_STORAGE_DIR` pointed at a web-served path.** A site owner may point
  storage elsewhere with this constant in wp-config.php. Pointing it somewhere the web
  server will serve is an operator error; the plugin detects and reports it rather than
  silently accepting it.

## Disclosure

We aim to release a fix before technical details are published, and to coordinate
timing with you. You will be credited in the changelog for the release that contains
the fix, unless you would rather not be.
