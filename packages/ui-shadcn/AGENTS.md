# newspack-ui-shadcn: agent instructions

Read `README.md` and `DECISIONS.md` before changing this package.

## The live site

The Newspack Design System site, https://npds.space.fast/, is built from this package, `packages/components` and newspack-ui by a separate, internal repository, `newspack-design-system-site`, and published to Spacefast by hand. Merging a pull request here doesn't update it.

The site is built from more than this package, so republish it after a pull request merges that changes any of:

- `packages/ui-shadcn`;
- newspack-ui, in `plugins/newspack-plugin/src/newspack-ui`;
- `packages/components`;
- `packages/colors` or `packages/motion`.

A pull request that adds, removes or changes a component in `packages/components` or newspack-ui also needs that component's page on the site updated, then a republish. Not every component in `packages/components` has a page: a new one needs either a page or a place on the site's list of undocumented components. A new newspack-ui stylesheet always needs a page. Both the pages and the list live in the site repository.

Follow "After a pull request merges through you" in the site repository's `AGENTS.md`. That file also says where the site and this monorepo need to be checked out.

When you open a pull request that changes any of those paths, add this line to its "What changes" section, before the issue reference:

> Merging won't update https://npds.space.fast/. Republish it with the steps in the newspack-design-system-site repository's `AGENTS.md`.
