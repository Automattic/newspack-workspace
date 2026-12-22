import { test, expect } from "@playwright/test";

import { logIn, getEditorCanvas } from "./utils-admin";

/**
 * Open the homepage in the editor and return its first Content Loop block, the
 * block's first title link, and a live list of attempts to navigate to it.
 *
 * Attempts are recorded as requests because the editor canvas is usually an
 * iframe, and Playwright doesn't wait for navigations inside one. The block can
 * still be on screen after a link has started to navigate the canvas, so
 * checking the block alone would let a regression pass.
 */
const openContentLoopInEditor = async (page) => {
  await logIn(page);
  await page.goto("/");
  await page.locator("#wp-admin-bar-edit a").click();

  const editor = await getEditorCanvas(page);
  // `data-block` exists only in the editor; front-end pages render the class too.
  const block = editor
    .locator(".wp-block-newspack-blocks-homepage-articles[data-block]")
    .first();
  await expect(block).toBeVisible();

  const title = block.locator(".entry-title a").first();
  // Guard: the anchor must carry a real destination. An href="#" anchor cannot
  // navigate the canvas whether or not the handler runs, so without this the
  // test would pass against a build with the handler removed.
  await expect(title).toHaveAttribute("href", /^https?:\/\//);

  const href = await title.evaluate((link) => link.href);
  const navigations: string[] = [];
  page.on("request", (request) => {
    if (request.isNavigationRequest() && request.url() === href) {
      navigations.push(request.url());
    }
  });

  return { block, title, navigations };
};

const expectEditorToStayPut = async (page, { block, navigations }) => {
  // Nothing signals that a navigation did not start, so allow time for one.
  await page.waitForTimeout(1000);
  expect(navigations).toEqual([]);
  await expect(block).toBeVisible();
  await expect(page).toHaveURL(/\/wp-admin\/post\.php/);
};

test(
  "Clicking a Content Loop preview link does not navigate the editor canvas",
  { tag: ["@vanilla"] },
  async ({ page }) => {
    const contentLoop = await openContentLoopInEditor(page);

    // Once with the block unselected, and again now that the click selected it.
    await contentLoop.title.click();
    await expectEditorToStayPut(page, contentLoop);
    await contentLoop.title.click();
    await expectEditorToStayPut(page, contentLoop);
  }
);

test(
  "Activating a Content Loop preview link by keyboard does not navigate the editor canvas",
  { tag: ["@vanilla"] },
  async ({ page }) => {
    const contentLoop = await openContentLoopInEditor(page);

    await contentLoop.title.focus();
    await contentLoop.title.press("Enter");
    await expectEditorToStayPut(page, contentLoop);
  }
);
