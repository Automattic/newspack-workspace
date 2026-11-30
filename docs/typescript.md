# TypeScript

Every plugin, theme and shared package in this monorepo has its source in TypeScript. Each unit's `typescript:check` script type-checks it (CI runs the check per unit), and each unit's `tsconfig.json` sets `allowJs:false`, so a stray `.js` under a source directory fails the check the moment a `.ts` file imports it. A unit's config extends `newspack-scripts/config/tsconfig.json` and includes its source directories plus `node_modules/newspack-scripts/types`, where the shared ambient declarations live (the globals WordPress localizes, the block-editor shim).

## Conventions

- No `@ts-ignore` or `@ts-expect-error`. Where a value's type is genuinely unknown, type it `unknown` and narrow. `@typescript-eslint/no-explicit-any` is a lint error. `.d.ts` files are the exception: ESLint ignores them, and `skipLibCheck` hides their type errors, so an explicit `any` or a type name that doesn't resolve there goes unflagged.
- A single `as` assertion is for a real boundary only — a WordPress global, `window.*`, an untyped third-party module, a DOM `querySelector` generic. Never `as unknown as`. Narrow immediately after.
- Declaration files (`*.d.ts`) hold ambient globals and the shapes of untyped dependencies. A declaration that supplies types for an untyped npm module (`declare module '…'`) must sit in a file with no top-level `import`/`export`, or TypeScript treats it as an augmentation of the real module instead of its type source.
- Test files keep the `.js`/`.jsx` extension. They are outside the `allowJs:false` type program, so a `.test.js` never has to convert. A test that reads a source file by path, or imports one by an explicit `.js` specifier, is the exception that does need the new extension.

## Not converted

The migration covers each unit's type-checked source — the directories its `tsconfig.json` includes: `src/` for the plugins and packages, and the source trees in the themes (`newspack-theme`'s `js/src`, the block theme's `src` and `includes/blocks`). JavaScript outside that tree is not type-checked and stays JavaScript:

- **Node config and build tooling.** Each unit's `webpack.config.js`, `babel.config.js`, `release.config.js` and the like, and all of `packages/scripts` — the toolchain every unit's `tsconfig` extends. Converting the tool that compiles everything is out of scope.
- **Test and build infrastructure.** Jest mocks under `__mocks__/`, webpack shims, and `.test.js` files.
- **Buildless published packages.** `packages/colors/index.js` and `packages/motion/index.js` ship raw for consumers to import; `packages/motion` carries a hand-written `index.d.ts` for its types.
- **The private `packages/playground`**, which is never published.
- **Front-end assets enqueued without a build step**, living outside any `src/` tree, so there is no webpack entry to compile a `.ts` through: `plugins/super-cool-ad-inserter`'s `blocks/` and `assets/`, `plugins/republication-tracker-tool/assets/`, `plugins/newspack-listings/amp/`, and `plugins/newspack-network/includes/hub/admin/js/event-log.js`.
- **Vendored code.** `themes/newspack-theme/newspack-theme/js/originals/skip-link-focus-fix.js` is a copy of a WordPress core script, inlined by the theme's `functions.php`.

## git blame

`.git-blame-ignore-revs` lists the conversion commits. The renames and annotations carry no logic change, so blame skips them and points at each line's real author. A local checkout opts in once:

```sh
git config blame.ignoreRevsFile .git-blame-ignore-revs
```

The GitHub blame view applies the file automatically.
