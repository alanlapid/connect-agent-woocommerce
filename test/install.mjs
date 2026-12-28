// The path of a shop owner who writes no code: upload the zip, activate, one screen. On a shop where the plugin is not installed.
//   PLAYWRIGHT=... ZIP=/path/to/connect-agent-for-woocommerce-x.y.z.zip node test/install.mjs [folder for pictures]
import assert from "node:assert/strict";
const { PLAYWRIGHT, ZIP, ADMIN = "admin:adminpass" } = process.env, shots = process.argv[2], SHOP = "http://localhost:8080";
const { chromium } = await import(PLAYWRIGHT ?? "playwright"), chrome = await chromium.launch(); let n = 0;
try {
  const page = await (await chrome.newContext()).newPage(), [user, pass] = ADMIN.split(":");
  const picture = async name => { if (shots) await page.screenshot({ path: `${shots}/${++n}-${name}.png`, fullPage: true, timeout: 10_000 }).catch(() => {}); };
  await page.goto(`${SHOP}/wp-login.php`); await page.fill("#user_login", user); await page.fill("#user_pass", pass); await page.click("#wp-submit");
  await page.goto(`${SHOP}/wp-admin/plugin-install.php?tab=upload`); await page.setInputFiles("#pluginzip", ZIP); await page.click("#install-plugin-submit");
  await page.getByText("Plugin installed successfully.").waitFor({ timeout: 60_000 }); await picture("installed"); console.log("ok zip uploaded and installed");
  await page.getByRole("link", { name: "Activate Plugin" }).click(); await page.getByText("Connect Agent is on").waitFor(); await picture("activated"); console.log("ok activated: the notice says what to do next");
  assert.equal(await page.locator('tr[data-slug="connect-agent-for-woocommerce"] .row-actions a', { hasText: "Settings" }).count(), 1);
  await page.locator('tr[data-slug="connect-agent-for-woocommerce"] .row-actions a', { hasText: "Settings" }).click(); await page.getByRole("heading", { name: "Connect Agent", level: 1 }).waitFor();
  await page.getByRole("button", { name: "Check my shop" }).click(); await page.getByText("Your shop answers as it should.").waitFor(); await picture("checked"); console.log("ok one screen: Check my shop");
  const meta = await (await fetch(`${SHOP}/.well-known/agent-client/client.json`)).json(); assert.deepEqual(Object.keys(meta).filter(k => k.startsWith("agent_")), ["agent_actions_mcp_url"]);
  const shop = await (await chrome.newContext()).newPage();
  await shop.goto(`${SHOP}/my-account/`); await shop.fill("#username", "ana"); await shop.fill("#password", "anapass"); await shop.locator('button[name="login"]').click();
  await shop.getByRole("link", { name: "Your agent" }).first().click();
  assert.equal(await shop.locator("connect-agent").getByRole("button").first().innerText(), "Connect Agent"); if (shots) await shop.screenshot({ path: `${shots}/${++n}-my-account.png`, fullPage: true });
  console.log("ok the customer sees the button Connect Agent, without any setting touched\nINSTALL: passed");
} finally { await chrome.close(); }
