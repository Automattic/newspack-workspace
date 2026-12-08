import { test, expect } from "@playwright/test";

import { logIn, getEditorCanvas } from "./utils-admin";

/**
 * Open the homepage in the editor and return the Content Loop block locator.
 *
 * The block is matched on its editor-only `data-block` attribute, which
 * Gutenberg adds via useBlockProps. That is what makes the assertions below
 * discriminating: the homepage front end renders the same block class, so a
 * canvas that had navigated to it would still match on class alone.
 */
const openContentLoopInEditor = async (page) => {
  await logIn(page);
  await page.goto("/");
  await page.locator("#wp-admin-bar-edit a").click();

  const editor = await getEditorCanvas(page);
  const block = editor
    .locator(".wp-block-newspack-blocks-homepage-articles[data-block]")
    .first();
  await expect(block).toBeVisible();

  return { editor, block };
};

test(
  "Clicking a Content Loop preview link does not navigate the editor canvas",
  { tag: ["@vanilla"] },
  async ({ page }) => {
    const { block } = await openContentLoopInEditor(page);

    const title = block.locator(".entry-title a").first();
    // Guard: the anchor must carry a real destination. An href="#" anchor cannot
    // navigate the canvas whether or not the handler runs, so without this the
    // test would pass against a build with the handler removed.
    await expect(title).toHaveAttribute("href", /^https?:\/\//);

    // The first click selects the block; only the second reaches the anchor.
    await title.click();
    await title.click();

    await expect(block).toBeVisible();
    await expect(page).toHaveURL(/\/wp-admin\/post\.php/);
  }
);

test(
  "Activating a Content Loop preview link by keyboard does not navigate the editor canvas",
  { tag: ["@vanilla"] },
  async ({ page }) => {
    const { block } = await openContentLoopInEditor(page);

    const title = block.locator(".entry-title a").first();
    await expect(title).toHaveAttribute("href", /^https?:\/\//);

    await title.click();
    await title.focus();
    await title.press("Enter");

    await expect(block).toBeVisible();
    await expect(page).toHaveURL(/\/wp-admin\/post\.php/);
  }
);
