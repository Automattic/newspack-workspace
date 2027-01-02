# Security Policy

This repository holds Newspack's plugins and themes. Please direct security reports to Automattic's bug bounty program on HackerOne—we will not accept those as GitHub issues or pull requests.

Full details of the Automattic security policy are on [automattic.com/security](https://automattic.com/security/).

## Reporting a vulnerability

**Submit reports about Newspack code through [Automattic's HackerOne program](https://hackerone.com/automattic).** The program page sets its current scope and rules. Reports filed there may be eligible for a bounty per program rules.

Do not open a public issue, pull request or discussion about a vulnerability.

For vulnerabilities in WordPress itself, please refer to [the WordPress handbook](https://make.wordpress.org/core/handbook/testing/reporting-security-vulnerabilities/) for further guidance.

## Supported versions

We support the latest stable release, published from this repository. Fixes go into that release and may not be backported to older ones, so check that a finding reproduces on the latest release before reporting it.

Code that is not in a stable release, such as development branches, alpha builds and open pull requests, is not supported yet. Neither is code in a stable release that runs only when a feature constant is defined, unless the [Newspack help center](https://help.newspack.com/) describes that feature as available. A feature it describes, including as experimental or still rolling out, is supported even when Newspack has to turn it on for a site. Code behind a setting that a site can change in wp-admin is released and supported, even when the setting is off by default.

The standalone repositories for the plugins and themes in this repository are archived, and this is now the canonical home for that code. When reporting an issue in that code, name this repository.

## Scope

This policy covers Newspack code: the plugins and themes in this repository, and the shared packages built into them where the fix would be made in this repository's code. The local development environment is not covered. Other software on a Newspack site, including WooCommerce and its extensions, Jetpack, and the WP Cloud hosting environment, is not covered by it, even when an issue is found on a Newspack site. When the flaw is in how Newspack code uses that software, report it as a Newspack issue.

## Reader accounts

Newspack sites let visitors register reader accounts, and many sell subscriptions or memberships that grant a role. A role that anyone can get by registering or paying is treated as a customer or subscriber account under the program rules, whatever the role is called.

## Content gating

Newspack's content gate controls access to content behind a login or paywall, not confidential content, so we don't treat it as a security boundary. Reports of gated content being accessed without meeting the gate's requirements, including through third-party plugins, are configuration or product issues rather than security issues.

This covers only content a site has published behind its gate. Reading drafts, private posts or other readers' data, or getting an order, subscription or membership without paying for it, are still security issues.

## Newspack Network

A Network links a Hub site and its Node sites. We support a Network only when one organization runs all of its sites, and we treat that Network as one site, so a report must reproduce on a Network that one organization runs.

- A Node reading from and writing to its Hub through the Network's sync features is expected behavior. So is an administrator of one site in the Network using its features to change another site.
- Attacks that require control of the connection between a Hub and a Node, such as intercepting or changing its traffic, are out of scope.
- Flaws in the sync protocol itself are in scope when they start from a reader account or no account and need no such control, for example a forged sync request, sent directly to a site in the Network, that the site accepts.
- A user who gains a role or privilege they do not have on any site in the Network is a security issue, as it would be on a single site.

## Guidelines

- **Test on your own installation.** Newspack runs on news publishers' sites. Install the plugins and themes on a WordPress site you control and test there, never against a publisher's site.
- Follow [HackerOne's disclosure guidelines](https://www.hackerone.com/disclosure-guidelines), and give us reasonable time to fix an issue before disclosing it.
