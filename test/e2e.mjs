// The plugin on a real WordPress + WooCommerce, against the provider starter kit, in Chromium with a virtual passkey.
// Needs: the shop on 127.0.0.1:8080 (XAC_WC_LOCAL as in test/README.md), customer ana/anapass, admin, wp-cli.
//   XAC=/path/to/xagentconnect WP=/path/to/wordpress WPCLI=/path/to/wp-cli.phar node test/e2e.mjs [folder for pictures]
import assert from "node:assert/strict";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
const { XAC, WP, WPCLI, PLAYWRIGHT } = process.env, shots = process.argv[2], SHOP = "http://localhost:8080";
const { chromium } = await import(PLAYWRIGHT ?? "playwright"), { startDev } = await import(`${XAC}/provider-kit/dev/server.mjs`);
// Asynchronous: the provider lives in this process and must answer while the shop's command runs.
const wp = async (...a) => (await promisify(execFile)("php", [WPCLI, "--allow-root", `--path=${WP}`, ...a])).stdout.trim();
const php = code => wp("eval", code);
const problems = [];
const dev = await startDev({ port: 4000, shopPort: 8080, onError: (e, w) => problems.push(`provider ${w}: ${e.message}`) });
const chrome = await chromium.launch();
let page, n = 0;
const picture = async name => { if (shots) await page.screenshot({ path: `${shots}/${++n}-${name}.png`, fullPage: true }); };
const see = text => page.getByText(text).first().waitFor({ timeout: 15_000 });
const press = name => page.getByRole("button", { name, exact: true }).first().click();
const step = s => console.log("ok", s);
try {
  page = await (await chrome.newContext()).newPage();
  const cdp = await page.context().newCDPSession(page); await cdp.send("WebAuthn.enable");
  await cdp.send("WebAuthn.addVirtualAuthenticator", { options: { protocol: "ctap2", transport: "internal", hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true } });
  await page.goto(`${dev.browserOrigin}/account/setup`); await page.locator("input:visible").first().fill(dev.code); await press("Create a passkey"); await page.waitForURL(/\/account$/);

  await php("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->prefix}xac_records\"); delete_metadata(\"user\", 0, \"_xac_wc_messages\", \"\", true); as_unschedule_all_actions(\"xac_wc_send\");");
  const order = await php('$o = wc_create_order(["customer_id" => get_user_by("login", "ana")->ID]); $p = new WC_Product_Simple(); $p->set_name("Blue mug"); $p->set_regular_price("12"); $p->save(); $o->add_product($p, 1); $o->calculate_totals(); $o->save(); echo $o->get_id();');
  const other = await php('$o = wc_create_order(["customer_id" => 1]); $o->save(); echo $o->get_id();');

  await page.goto(`${SHOP}/my-account/`); await page.fill("#username", "ana"); await page.fill("#password", "anapass"); await page.locator('button[name="login"]').click();
  await page.goto(`${SHOP}/my-account/connect-agent/`);
  assert.equal(await page.locator("connect-agent").getByRole("button").first().innerText(), "Connect Agent"); await picture("account");
  await press("Connect Agent"); await page.getByLabel("Your agent’s address").fill("@you@provider.test"); await picture("panel"); await press("Continue");
  await see("Connect this site to your agent?"); await picture("consent"); await press("Connect with passkey");
  await see("@you@provider.test"); await picture("connected"); step("connected from My account");

  await php(`wc_get_order(${order})->update_status("processing");`);
  await wp("action-scheduler", "run", "--hooks=xac_wc_send");
  await page.goto(`${SHOP}/my-account/connect-agent/`); await see(`Order ${order} at Tienda Prueba is now: Processing.`); step("order update sent");

  await page.goto(`${dev.browserOrigin}/connections/`); await see("From shop.test"); await picture("provider-messages");
  await page.getByRole("link", { name: "From shop.test" }).first().click().catch(() => {});
  await picture("provider-message");
  await page.locator("textarea").first().fill("Please leave it with the neighbour."); await press("Review reply"); await picture("provider-review");
  await page.getByRole("button", { name: /Send/ }).first().click(); await page.waitForLoadState("networkidle"); await picture("provider-sent");
  // The shop asks for replies at most every 30 seconds.
  await page.waitForTimeout(31_000);
  await page.goto(`${SHOP}/my-account/connect-agent/`); await see("Please leave it with the neighbour."); await picture("reply"); step("reply shown in the shop");

  // An access token that ran out: the page does not renew it, the task it asks for does.
  // A fresh message, so that the page has something to ask the provider about.
  await php(`wc_get_order(${order})->update_status("on-hold");`);
  await wp("action-scheduler", "run", "--hooks=xac_wc_send");
  await php('$u = (string) get_user_by("login", "ana")->ID; $c = Xac\\Wp\\Plugin::kit()->connections; $h = $c->ofAccount($u); $c->update($h["id"], $h["value"]["grant"], fn ($v) => ["access" => "expired"] + $v);');
  await page.waitForTimeout(31_000); // a new message is first asked about after a while
  await page.goto(`${SHOP}/my-account/connect-agent/`);
  await wp("cron", "event", "run", "--due-now"); // the page view may have spawned it already
  await page.waitForTimeout(2_000);
  assert.equal(await php('$u = (string) get_user_by("login", "ana")->ID; echo Xac\\Wp\\Plugin::kit()->connections->ofAccount($u)["value"]["access"] === "expired" ? "expired" : "renewed";'), "renewed"); step("an expired token is renewed by the task the page asks for");

  const ask = async (tool, args) => {
    for (let i = 0; i < 20; i++) {
      await page.goto(`${dev.browserOrigin}/ask?by=hand`);
      if (await page.locator('select[name="tool"]').count()) break; await page.waitForTimeout(500);
    }
    const value = await page.locator('select[name="tool"] option', { hasText: tool }).first().getAttribute("value");
    await page.selectOption('select[name="tool"]', value);
    await page.fill('textarea[name="instruction"]', `Please ${tool}`); await page.fill('textarea[name="args"]', JSON.stringify(args));
    await picture(`ask-${tool}`);
  };
  globalThis.ask = ask;
  const act = async (tool, args) => {
    await ask(tool, args); await press("Prepare"); await see("Approve with passkey"); await picture(`proposal-${tool}`); await press("Approve with passkey");
    await page.waitForLoadState("networkidle"); await page.waitForTimeout(1500); await page.reload(); await picture(`result-${tool}`);
    return page.locator("body").innerText();
  };
  assert.match(await act("order_status", { order_id: order }), /Blue mug/); step("order_status ran after approval");
  assert.match(await act("add_order_note", { order_id: order, note: "Ring twice <b>" }), /shop now has your note/);
  assert.match(await php(`echo implode("|", wp_list_pluck(wc_get_order_notes(["order_id" => ${order}]), "content"));`), /Ring twice &lt;b&gt;/); step("note added to the order, escaped");
  assert.match(await act("request_cancellation", { order_id: order }), /not cancelled yet/);
  assert.equal(await php(`echo wc_get_order(${order})->get_status();`), "on-hold"); step("cancellation asked, order unchanged");
  assert.match(await act("order_status", { order_id: other }), /no such order on this account/); step("another customer's order is refused");

  await page.goto(`${SHOP}/my-account/connect-agent/`); await press("Disconnect"); await page.locator("connect-agent").waitFor(); await picture("disconnected"); step("disconnected");
  console.log("E2E: passed");
} catch (e) { if (page) { await picture("failed"); console.log(page.url(), (await page.locator("body").innerText()).slice(0, 1500)); } throw e; }
finally { console.log(problems.slice(0, 10).join("\n")); await chrome.close(); await dev.close(); }
