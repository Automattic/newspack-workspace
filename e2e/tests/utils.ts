import { expect } from "@playwright/test";

export const randomString = (length = 8) =>
  Math.random()
    .toString(36)
    .substring(2, length + 2);

export const randomEmailAddress = () => `test-${randomString()}@example.com`;

// The /_email sendbox is gated behind a per-run shared secret (see e2e-plugin.php
// and e2e-setup.sh). The suite sends it as a request header — never in the URL — so
// it stays out of access logs, published Playwright artifacts and browser history.
// The value is read from the environment, falling back to the committed local-dev
// default that e2e-setup.sh also uses for local targets, so zero-config local runs
// work.
export const SENDBOX_SECRET_HEADER = "X-Newspack-E2E-Sendbox-Secret";
export const emailSendboxSecret = (): string =>
  process.env.E2E_EMAIL_SENDBOX_SECRET || "newspack-e2e-local";

// Open an email in the dev "Email Sendbox" (/_email) by its subject + recipient.
// Emails are saved asynchronously and the sendbox is a static page, so we reload
// until the message shows up instead of trusting a single load (otherwise a
// message that arrives after the page render is never seen). The secret header is
// scoped to these sendbox reads and cleared before returning, so it never rides the
// reader's subsequent navigations (which load assets from other hosts).
export const openEmail = async (page, subjectPrefix, emailAddress) => {
  const emailLink = page.getByText(`${subjectPrefix} (${emailAddress}`);
  await page.setExtraHTTPHeaders({ [SENDBOX_SECRET_HEADER]: emailSendboxSecret() });
  try {
    await expect(async () => {
      await page.goto(`/_email?cachebust=${emailAddress}-${Date.now()}`);
      await expect(emailLink).toBeVisible({ timeout: 1000 });
    }).toPass({ timeout: 30000 });
    await emailLink.click();
  } finally {
    // Clearing replaces the whole extra-header set, which is fine while this is the
    // only code that sets page-level headers (playwright.config.ts sets none). If a
    // global header is ever added there, capture and restore it here instead —
    // otherwise this clear silently drops it for the rest of the page's life.
    await page.setExtraHTTPHeaders({});
  }
};

// Navigate to the reader's My Account page. We go directly rather than clicking
// the header link: that link is collapsed behind the nav toggle on mobile, and
// auth events (registration, magic-link or password sign-in) trigger an
// asynchronous reload that can swallow the click. A direct navigation is
// reliable on every viewport.
export const goToMyAccount = async (page) => {
  await page.goto("/my-account/");
  await page.waitForURL(/my-account/);
};

// Navigate to a front-end URL while bypassing the page cache. Anonymous
// responses are served from Batcache, so a page loaded right after an
// admin-side change can come back stale -- a signed-out assertion would then be
// checking a copy rendered before the change. A unique query string lands in
// its own cache bucket and forces a fresh render.
export const goToUncached = async (page, url) => {
  const separator = url.includes("?") ? "&" : "?";
  await page.goto(
    `${url}${separator}cachebust=${Date.now()}-${randomString(4)}`
  );
};

export const clickLinkURL = async (page, linkText) => {
  const logInElement = await page.getByRole("link", { name: linkText });
  const logInURL = await logInElement.getAttribute("href");
  await page.goto(logInURL);
};

// Trash a single item from a WP admin list table (edit.php), found by searching
// for `title`, and confirm it is gone. Reads the row's Trash action URL straight
// from the DOM and navigates to it, rather than clicking the hover-reveal "Trash"
// link (visibility:hidden until the row is hovered on desktop) or driving the
// bulk-action <select> (hidden on the narrow mobile admin viewport) -- both are
// unreliable across viewports. The Trash link (`a.submitdelete`) is always in the
// DOM with its nonce, and the trash action is a plain GET, so navigating to its
// href performs the trash the same way on any viewport or post type.
export const trashListedItem = async (page, listUrl, title) => {
  const separator = listUrl.includes("?") ? "&" : "?";
  await page.goto(`${listUrl}${separator}s=${encodeURIComponent(title)}`);
  const row = page.getByRole("row").filter({ hasText: title }).first();
  await expect(row).toBeVisible();
  const trashLink = row.locator("a.submitdelete").first();
  await expect(trashLink).toHaveAttribute("href", /.+/);
  const trashUrl = await trashLink.getAttribute("href");
  await page.goto(trashUrl);
  await expect(page.getByRole("row").filter({ hasText: title })).toHaveCount(0);
};

// Read the just-published post/page permalink out of the publish snackbar.
// Scope to the snackbar: an unscoped "View Page"/"View Post" role lookup also
// matches admin chrome links that resolve to the same accessible name but point
// at the list table. `linkName` is the snackbar link's accessible name.
export const getPublishedPermalink = async (page, linkName) => {
  const permalink = page
    .getByTestId("snackbar")
    .getByRole("link", { name: linkName });
  // Assert the href before reading it, so a missing snackbar link fails here
  // with the locator in the message rather than further down on a null URL.
  await expect(permalink).toHaveAttribute("href", /.+/);
  return await permalink.getAttribute("href");
};

// The modal checkout -- opened by the Donate block, the Checkout Button block
// and anything else that sells a product -- renders in its own iframe.
export const getModalCheckout = (page) =>
  page.frameLocator('iframe[name="newspack_modal_checkout_iframe"]');

// The card fields are a Stripe Elements iframe nested inside the modal checkout.
// Stripe renders an extra aria-hidden "Secure payment input frame" (the ACH
// bank-search results frame) alongside the card input frame, so exclude hidden
// frames to keep this matching a single element.
export const getStripeCardFields = (page) =>
  getModalCheckout(page).frameLocator(
    `[data-payment-method-type="card"] [title="Secure payment input frame"]:not([aria-hidden="true"])`
  );

// Pay with Stripe's test card. The site runs on Stripe test keys, so this is the
// card that always succeeds.
export const fillStripeTestCard = async (page) => {
  const cardFields = getStripeCardFields(page);
  await cardFields
    .getByPlaceholder("1234 1234 1234 1234")
    .fill("4242 4242 4242 4242");
  await cardFields.getByPlaceholder("MM / YY").fill("04 / 44");
  await cardFields.getByLabel("Security code").fill("333");

  // Depending on geo, Stripe may want a ZIP code, too.
  const zipCode = cardFields.getByPlaceholder("12345");
  if (await zipCode.isVisible()) {
    await zipCode.fill("12345");
  }
};

// Fill the modal checkout's billing step and move on to payment.
export const fillModalCheckoutBillingDetails = async (page, emailAddress) => {
  const modalCheckout = getModalCheckout(page);
  await modalCheckout.getByLabel("Email address *").fill(emailAddress);
  await modalCheckout.getByLabel("First name *").fill("John");
  await modalCheckout.getByLabel("Last name *").fill("Doe");
  await modalCheckout.getByRole("button", { name: "Continue" }).click();
};

export const addClickIndicator = async ({ page }) => {
  await page.addInitScript(() => {
    document.addEventListener(
      "click",
      (event) => {
        const clickWidth = 30;
        const clickIndicator = document.createElement("div");
        clickIndicator.style.position = "absolute";
        clickIndicator.style.width = `${clickWidth}px`;
        clickIndicator.style.height = `${clickWidth}px`;
        clickIndicator.style.backgroundColor = "red";
        clickIndicator.style.borderRadius = "50%";
        clickIndicator.style.top = `${event.clientY - clickWidth / 2}px`;
        clickIndicator.style.left = `${event.clientX - clickWidth / 2}px`;
        clickIndicator.style.zIndex = "9999";
        clickIndicator.style.pointerEvents = "none";
        clickIndicator.style.transition = "opacity 1s ease-out";
        document.body.appendChild(clickIndicator);

        // Remove the indicator
        setTimeout(() => {
          clickIndicator.style.opacity = "0";
          setTimeout(() => clickIndicator.remove(), 1000);
        }, 1000);
      },
      { capture: true }
    );
  });
};

export const isMobile = async (page) =>
  await page.getByRole("button", { name: "Open navigation" }).isVisible();

export const clickMyAccountMenuItem = async (page, label) => {
  const link = page.getByRole("link", { name: label });

  // On a phone the account menu is a drawer parked off-screen, so the item has
  // to be revealed before it can be clicked. An unrevealed item still counts as
  // visible -- it has a box and is not hidden -- it just sits beyond the
  // viewport with no scroll that can reach it, so a plain click retries until
  // it times out.
  //
  // Retry the whole reveal-and-click rather than deciding once up front: some
  // callers arrive mid-navigation (e.g. straight after "Save password"), and a
  // single check against the transitional page finds no nav toggle, so the
  // drawer stays shut and the item stays unreachable. The toggle renames itself
  // to "Close navigation" once open, so retrying can never close it again.
  await expect(async () => {
    if (await isMobile(page)) {
      await page.getByRole("button", { name: "Open navigation" }).click();
    }
    await link.click({ timeout: 5000 });
  }).toPass({ timeout: 30000 });
};

// Locate a snackbar notice by its message text. Snackbar messages are mirrored
// into a visually-hidden ARIA live region (#newspack-ui__sr-live-polite / -assertive)
// for screen readers, so a bare page.getByText() resolves to two elements and
// trips Playwright's strict mode; scoping to the snackbar container keeps the
// locator unique.
export const getSnackbar = (page, text) =>
  page.locator(".newspack-ui__snackbar").getByText(text);

// Locate an inline notice by its message text. On the account page, a signed-in
// reader's info, warning and error notices print inline in the page rather than
// as snackbars, so getSnackbar() never finds them.
export const getNotice = (page, text) =>
  page.locator(".newspack-ui__notice").getByText(text);
