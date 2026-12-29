// A real upgrade: a shop that runs the release before, with a customer's agent connected, gets the new zip through
// Plugins > Add new > Upload ("Replace current with uploaded"). With every draft off, nothing that a provider, an agent
// or the customer can see may change: the same bytes at the published addresses, the same record of the connection,
// messages, replies and actions as before, and the conformance checker with the same connection before and after.
// Needs the shop on 127.0.0.1:8080 with the OLD version active (see test/README.md), and the same as e2e-02.mjs.
//   XAC=... WP=... WPCLI=... PLAYWRIGHT=... ZIP=/path/to/the-new.zip [PHP=php] node test/upgrade.mjs
import assert from "node:assert/strict";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
import { mkdtempSync, rmSync, readFileSync, writeFileSync, statSync, existsSync } from "node:fs";
import { startProvider, passkeyPage, OWNER } from "./provider.mjs";
const { XAC, WP, WPCLI, PLAYWRIGHT, ZIP, PHP = "php", FROM = "0.1.0", TO = "0.2.0", ADMIN = "admin:adminpass" } = process.env, SHOP = "http://localhost:8080", SITE = "https://shop.test";
const { chromium } = await import(PLAYWRIGHT ?? "playwright");
const wp = async (...a) => (await promisify(execFile)(PHP, ["-d", "memory_limit=512M", WPCLI, "--allow-root", `--path=${WP}`, ...a])).stdout.trim();
const php = code => wp("eval", code);
const problems = [], dir = mkdtempSync("/tmp/xac-upgrade-");
const dev = await startProvider({ XAC, onError: (e, w) => problems.push(`provider ${w}: ${e.message}`) });
const chrome = await chromium.launch();
const step = s => console.log("ok", s);
const until = async (what, test, ms = 15_000) => { for (const t = Date.now(); ;) { const v = await test(); if (v) return v; assert.ok(Date.now() - t < ms, `waited too long for ${what}`); await new Promise(r => setTimeout(r, 250)); } };
const me = '$u = (string) get_user_by("login", "ana")->ID; $k = Xac\\Wp\\Plugin::kit(); $h = $k->connections->ofAccount($u);';
const version = () => wp("plugin", "get", "connect-agent-for-woocommerce", "--field=version");
const log = `${WP}/wp-content/debug.log`, logSize = () => (existsSync(log) ? statSync(log).size : 0);
/** What anybody can read of the shop, byte for byte, and how it answers the addresses that only 0.2 has. */
const face = async () => {
  const out = {};
  for (const path of ["/.well-known/agent-client/client.json", "/agent/jwks.json"]) { const r = await fetch(SHOP + path); out[path] = [r.status, r.headers.get("content-type"), r.headers.get("cache-control"), await r.text()]; }
  for (const path of ["/.well-known/agent-client/playbook.json", "/agent/events"]) out[`GET ${path}`] = (await fetch(SHOP + path, { redirect: "manual" })).status;
  out["POST /agent/events"] = (await fetch(`${SHOP}/agent/events`, { method: "POST", headers: { "content-type": "application/secevent+jwt" }, body: "a.b.c", redirect: "manual" })).status;
  out["POST /mcp unsigned"] = (await fetch(`${SHOP}/mcp`, { method: "POST", headers: { "content-type": "application/json" }, body: "{}" })).status;
  return out;
};
const record = () => php(`${me} ksort($h["value"]); echo json_encode($h["value"]);`);
const check = async name => {
  const saved = `${dir}/conn.json`, report = `${dir}/${name}.json`;
  writeFileSync(saved, JSON.stringify({ iss: "https://provider.test", sub: JSON.parse(await record()).sub, privateJwk: dev.privateJwk }), { mode: 0o600 });
  // Not spawnSync: the provider lives in this process, and the shop asks it for its keys while the checker runs.
  const r = await promisify(execFile)(process.execPath, ["conformance/xac-check.mjs", "site", `${SITE}/.well-known/agent-client/client.json`, "--map", `${SITE}=${SHOP}`, "--connection", saved, "--call", "order_status", "--args", JSON.stringify({ order_id: order }), "--report", report], { cwd: XAC, encoding: "utf8" }).catch(e => e);
  const { counts, verdict } = JSON.parse(readFileSync(report, "utf8"));
  if (process.env.REPORT) writeFileSync(`${process.env.REPORT}-${name}.json`, readFileSync(report));
  if (verdict !== "pass") console.log(r.stdout, r.stderr);
  return { verdict, ...counts };
};
let order, page;
try {
  assert.equal(await version(), FROM, `the shop must run ${FROM} before this test`);
  await php('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}xac_records"); delete_metadata("user", 0, "_xac_wc_messages", "", true); as_unschedule_all_actions("xac_wc_send");');
  order = await php('$o = wc_create_order(["customer_id" => get_user_by("login", "ana")->ID]); $p = new WC_Product_Simple(); $p->set_name("Blue mug"); $p->set_regular_price("12"); $p->save(); $o->add_product($p, 1); $o->calculate_totals(); $o->save(); echo $o->get_id();');
  ({ page } = await passkeyPage(chrome));
  const see = text => page.getByText(text).first().waitFor({ timeout: 15_000 }), press = name => page.getByRole("button", { name, exact: true }).first().click();
  const notes = () => php(`echo implode("|", wp_list_pluck(wc_get_order_notes(["order_id" => ${order}]), "content"));`);
  const news = async status => { await php(`wc_get_order(${order})->update_status("${status}");`); await wp("action-scheduler", "run", "--hooks=xac_wc_send"); };
  const act = async (tool, args) => {
    for (let i = 0; i < 20; i++) { await page.goto(`${dev.browserOrigin}/ask?by=hand`); if (await page.locator('select[name="tool"]').count()) break; await page.waitForTimeout(500); }
    await page.selectOption('select[name="tool"]', await page.locator('select[name="tool"] option', { hasText: tool }).first().getAttribute("value"));
    await page.fill('textarea[name="instruction"]', `Please ${tool}`); await page.fill('textarea[name="args"]', JSON.stringify(args));
    await press("Prepare"); await see("Approve with passkey"); await press("Approve with passkey"); await page.waitForLoadState("networkidle"); await page.waitForTimeout(1500); await page.reload(); return page.locator("body").innerText();
  };

  // --- on the release before: connect, one message, one action ---
  await page.goto(`${dev.browserOrigin}/account/setup`); await page.locator("input:visible").first().fill(dev.code); await press("Create a passkey"); await page.waitForURL(/\/account$/);
  await page.goto(`${SHOP}/my-account/`); await page.fill("#username", "ana"); await page.fill("#password", "anapass"); await page.locator('button[name="login"]').click();
  await page.goto(`${SHOP}/my-account/connect-agent/`); await press("Connect Agent"); await page.getByLabel("Your agent’s address").fill("@you@provider.test"); await press("Continue");
  await see("Connect this site to your agent?"); await press("Connect with passkey"); await see("@you@provider.test");
  await news("processing");
  const first = (await until("the first message", async () => { const l = await dev.provider.messages.list(OWNER); return l.length ? l : null; }))[0];
  assert.match(await act("add_order_note", { order_id: order, note: "Before the upgrade" }), /shop now has your note/);
  const checkedBefore = await check("before"), faceBefore = await face(), recordBefore = await record(), settingsBefore = await php('echo json_encode(get_option("xac_wc_settings"));'), keyBefore = await php('echo get_option("xac_wc_key");');
  assert.equal(checkedBefore.verdict, "pass"); step(`${FROM}: connected, a message and an action went through; the checker: ${JSON.stringify(checkedBefore)}`);

  // --- the upgrade, as a shop owner does it ---
  const size = logSize(), admin = await (await chrome.newContext()).newPage(), [user, pass] = ADMIN.split(":");
  await admin.goto(`${SHOP}/wp-login.php`); await admin.fill("#user_login", user); await admin.fill("#user_pass", pass); await admin.click("#wp-submit");
  await admin.goto(`${SHOP}/wp-admin/plugin-install.php?tab=upload`); await admin.setInputFiles("#pluginzip", ZIP); await admin.click("#install-plugin-submit");
  await admin.getByRole("link", { name: "Replace current with uploaded" }).click(); await admin.getByText("Plugin updated successfully.").waitFor({ timeout: 60_000 });
  assert.equal(await version(), TO); assert.equal(await wp("plugin", "get", "connect-agent-for-woocommerce", "--field=status"), "active"); step(`upgraded to ${TO} by uploading the zip; still active`);

  // --- nothing that anybody can see has changed ---
  assert.deepEqual(await face(), faceBefore); step("the same bytes at client.json and jwks.json; the addresses of 0.2 answer as on the release before");
  assert.equal(await record(), recordBefore); assert.equal(await php('echo get_option("xac_wc_key");'), keyBefore); assert.equal(await php('echo json_encode(get_option("xac_wc_settings"));'), settingsBefore);
  step("the record of the connection, the key of the shop and the settings are untouched");
  await admin.goto(`${SHOP}/wp-admin/admin.php?page=xac-wc`); await admin.getByText("Your shop now speaks version").waitFor(); assert.match(await admin.locator("body").innerText(), /speaks version 0\.1\./);
  for (const name of ["receipts", "notices", "bell", "playbook[inform]", "playbook[ask]", "playbook[offer]"]) assert.equal(await admin.isChecked(`input[name="${name}"]`), false, name);
  assert.equal(await admin.isChecked('input[name="proofs"][value=""]'), true); assert.equal(await admin.isChecked('input[name="sign"][value=""]'), true); step("the settings screen: every draft off, version 0.1 only");
  await page.goto(`${SHOP}/my-account/connect-agent/`); await see("@you@provider.test"); assert.equal(await page.locator(".woocommerce-info").count(), 0); step("My account shows the same agent connected, and no notice");

  await news("on-hold");
  const second = await until("the message after the upgrade", async () => (await dev.provider.messages.list(OWNER)).find(m => m.id !== first.id));
  assert.match(await dev.provider.messages.untrustedText(OWNER, second.id), new RegExp(`Order ${order} at .* is now: On hold`));
  await page.goto(`${dev.browserOrigin}/connections/messages/${second.id}`); assert.equal(await page.getByText("The site marked this as").count(), 0); step("an order update goes out as the plain message of v0.1");
  await page.locator("textarea").first().fill("Leave it with the neighbour."); await press("Review reply"); await page.getByRole("button", { name: /Send/ }).first().click(); await page.waitForLoadState("networkidle");
  await page.waitForTimeout(31_000); // v0.1: the shop asks, at most every 30 seconds
  await page.goto(`${SHOP}/my-account/connect-agent/`); await see("Leave it with the neighbour."); assert.doesNotMatch(await notes(), /Reply from the customer/); step("the reply shows in My account as before, and nothing new is written on the order");
  assert.match(await act("add_order_note", { order_id: order, note: "After the upgrade" }), /shop now has your note/); assert.match(await notes(), /After the upgrade/); step("an action approved at the provider runs");
  const checkedAfter = await check("after"); assert.deepEqual(checkedAfter, checkedBefore); step(`the checker with the same connection: ${JSON.stringify(checkedAfter)}`);
  await php("Xac\\Wp\\Plugin::tick(); echo 'ticked';"); assert.equal(JSON.parse(await record()).grant, JSON.parse(recordBefore).grant); step("the hourly task runs, and the connection stands");
  const said = existsSync(log) ? readFileSync(log, "utf8").slice(size).split("\n").filter(l => /connect-agent-for-woocommerce|xagentconnect|Xac\\/.test(l)) : [];
  assert.deepEqual(said, []); step("nothing from the plugin in debug.log since the upgrade");
  await page.goto(`${SHOP}/my-account/connect-agent/`); await press("Disconnect"); await page.locator("connect-agent").waitFor();
  assert.equal(await php(`${me} echo $h ? "connected" : "gone";`), "gone"); step("disconnected");
  console.log("UPGRADE: passed");
} catch (e) { if (page) console.log(page.url(), (await page.locator("body").innerText().catch(() => "")).slice(0, 800)); throw e; }
finally { if (problems.length) console.log(problems.slice(0, 10).join("\n")); await chrome.close(); await dev.close(); rmSync(dir, { recursive: true }); }
