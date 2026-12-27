# Byline Block

A Gutenberg block that displays post author attribution with support for multiple authorship systems.

## Overview

The byline block automatically detects and displays the appropriate author information based on what's available for the post. It follows a priority-based approach to determine which byline source to use.

## Byline priority

The block checks for author information in the following order:

1. **Newspack Custom Bylines** - If the custom byline feature is enabled for the post (`_newspack_byline_active` meta), the block displays the custom byline content. Custom bylines support free-text editing with embedded author links using shortcode syntax.

2. **CoAuthors Plus** - If CoAuthors Plus is active and the post has authors assigned through CAP, the block displays all co-authors with proper formatting (e.g., "Author1, Author2, and Author3"). This works with both WordPress users and CAP Guest Authors.

3. **Default WordPress Author** - Falls back to the standard WordPress post author when neither custom bylines nor CoAuthors Plus authors are available.

## Sponsored posts

With Newspack Sponsors active, a post with native sponsors shows them in the same block:

- **Sponsors replace the authors** (the sponsor's or post's byline setting shows the sponsor only): "Sponsored by Acme", with no author names.
- **Sponsors sit alongside the authors**: "By Jane Doe · Sponsored by Acme".

The label ("Sponsored by") comes from each sponsor's settings, and every sponsor links to its site with `rel="sponsored nofollow"`. The block adds an `is-sponsored` class when it shows sponsors. Without Newspack Sponsors, or on an unsponsored post, the byline is unchanged.

The sponsors come from the `newspack_byline_sponsors` filter, which Newspack Sponsors hooks, so neither plugin depends on the other. It receives `null` and the post ID, and returns `null` or:

```php
[
	'show_authors' => false, // Whether the authors show alongside the sponsors.
	'sponsors'     => [
		[
			'name'   => 'Acme',
			'url'    => 'https://example.com',
			'byline' => 'Sponsored by',
			'logo'   => [ 'src' => 'https://example.com/logo.png', 'width' => 240, 'height' => 80 ], // Or null.
		],
	],
]
```

The editor reads the same data from the read-only `newspack_byline_sponsors` field on the post's REST record, so it reflects the saved sponsorship.

## Block attributes

| Attribute | Type | Default | Description |
|-----------|------|---------|-------------|
| `prefix` | string | `"By"` | Text displayed before author names. A space is added automatically after the prefix. An empty or whitespace-only prefix shows no prefix. Hidden in inspector when custom byline is active. |
| `linkToAuthorArchive` | boolean | `true` | Whether to link author names to their archive pages. Hidden in inspector when custom byline is active. |

When a custom byline is enabled, both settings are hidden in the block inspector since custom bylines control their own prefix and link behavior.

## Editor behavior

The block reads from the CoAuthors Plus data store (`cap/authors`) for real-time updates in the editor. When authors are added or removed via the Authors panel in the sidebar, the byline block updates immediately without requiring a page refresh.

## Availability

This block replaces the Post Author block in block themes. It is registered on classic themes too but stays out of the inserter there, so plugins such as Rolling Coverage can use it in their own layouts. The classic theme's own bylines still come from the `pre_newspack_posted_by` filter.

Custom bylines are available on posts. Another post type can opt in with the `newspack_bylines_post_types` filter; it needs `custom-fields` support.

## Usage with block theme patterns

The block theme post-meta patterns are configured to use this block when available:

```html
<!-- wp:newspack/byline {"prefix":"By"} /-->
```

For patterns that include avatars, use the `newspack/avatar` block as a sibling:

```html
<!-- wp:group {"layout":{"type":"flex"}} -->
<div class="wp-block-group">
  <!-- wp:newspack/avatar {"size":48} /-->
  <!-- wp:newspack/byline /-->
</div>
<!-- /wp:group -->
```

## Developer notes

For CAP authors, the block applies the `coauthors_posts_link` filter for each author link, matching CAP's own `coauthors_posts_links_single()` behavior.

## Related

- **Newspack Avatar Block** (`newspack/avatar`) - Displays author avatar(s) with support for CoAuthors Plus
- **Newspack Bylines Feature** - The underlying custom bylines system in Newspack (`includes/class-bylines.php`)
