# Security Policy

This repository holds Newspack's plugins and themes. Please direct security reports to Automattic's bug bounty program on HackerOne—we will not accept those as GitHub issues or pull requests.

Full details of the Automattic security policy are on [automattic.com/security](https://automattic.com/security/).

## Reporting a vulnerability

**Submit reports about Newspack code through [Automattic's HackerOne program](https://hackerone.com/automattic).** For the program's current scope and rules, see its policy page. Reports filed there may be eligible for a bounty per program rules.

Do not open a public issue, pull request or discussion about a vulnerability.

For vulnerabilities in WordPress itself, please refer to [the WordPress handbook](https://make.wordpress.org/core/handbook/testing/reporting-security-vulnerabilities/) for further guidance.

## Supported versions

Fixes go into the latest stable release, published from this repository. Fixes may not be backported to older releases, so check that a finding reproduces on the latest release before reporting it.

The standalone Newspack plugin and theme repositories are archived, and this is now the canonical home for them. Report issues in that code against this repository.

## Content gating

Newspack's content gate controls access to content behind a login or paywall, not confidential content, so we don't treat it as a security boundary. Reports of gated content being accessed without meeting the gate's requirements, including through third-party plugins, are configuration or product issues rather than security issues.

This covers only content a site has published behind its gate. Reading drafts, private posts or other readers' data, or getting a paid product without paying at checkout, are still security issues.

## Guidelines

- **Test on your own installation.** Newspack runs on news publishers' sites. Install the plugins and themes on a WordPress site you control and test there, never against a publisher's site.
- Follow [HackerOne's disclosure guidelines](https://www.hackerone.com/disclosure-guidelines), and give us reasonable time to fix an issue before disclosing it.
