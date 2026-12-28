// The drafts for v0.2 on a real WordPress + WooCommerce, against the provider starter kit with the same drafts on, in
// Chromium with a virtual passkey. The shop owner turns everything on in WooCommerce > Connect Agent: no code.
// Needs the same as test/e2e.mjs, and the admin user (ADMIN=admin:adminpass).
//   XAC=/path/to/xagentconnect WP=/path/to/wordpress WPCLI=/path/to/wp-cli.phar node test/e2e-02.mjs [folder for pictures]
import assert from "node:assert/strict";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
const { XAC, WP, WPCLI, PLAYWRIGHT, ADMIN = "admin:adminpass", STOP_AT } = process.env, shots = process.argv[2], SHOP = "http://localhost:8080", OWNER = "owner";
const { chromium } = await import(PLAYWRIGHT ?? "playwright"), { startDev } = await import(`${XAC}/provider-kit/dev/server.mjs`);
const wp = async (...a) => (await promisify(execFile)("php", [WPCLI, "--allow-root", `--path=${WP}`, ...a])).stdout.trim();
const php = code => wp("eval", code);
const problems = [];
const dev = await startDev({ port: 4000, shopPort: 8080, onError: (e, w) => problems.push(`provider ${w}: ${e.message}`),
  experimental: { approvalProofs: true, receipts: true, revocationNotices: true, playbook: true, bell: true, messageProofs: true } });
const chrome = await chromium.launch();
let page, admin, n = 0;
const picture = async (name, p = page) => { if (shots) await p.screenshot({ path: `${shots}/${String(++n).padStart(2, "0")}-${name}.png`, fullPage: true, timeout: 10_000 }).catch(() => console.log("no picture of", name)); };
const see = (text, p = page) => p.getByText(text).first().waitFor({ timeout: 15_000 });
const press = (name, p = page) => p.getByRole("button", { name, exact: true }).first().click();
const step = s => console.log("ok", s);
const until = async (what, test, ms = 10_000) => { for (const t = Date.now(); ;) { const v = await test(); if (v) return v; assert.ok(Date.now() - t < ms, `waited too long for ${what}`); await new Promise(r => setTimeout(r, 250)); } };
const me = '$u = (string) get_user_by("login", "ana")->ID; $k = Xac\\Wp\\Plugin::kit(); $h = $k->connections->ofAccount($u);';
const text = () => page.locator("body").innerText();
try {
  await php('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}xac_records"); delete_metadata("user", 0, "_xac_wc_messages", "", true); delete_metadata("user", 0, "_xac_wc_notice", "", true); delete_option("xac_wc_settings"); as_unschedule_all_actions("xac_wc_send");');
  const order = await php('$o = wc_create_order(["customer_id" => get_user_by("login", "ana")->ID]); $p = new WC_Product_Simple(); $p->set_name("Blue mug"); $p->set_regular_price("12"); $p->save(); $o->add_product($p, 1); $o->calculate_totals(); $o->save(); echo $o->get_id();');

  // --- the shop owner: one screen, no code ---
  admin = await (await chrome.newContext()).newPage(); const [user, pass] = ADMIN.split(":");
  await admin.goto(`${SHOP}/wp-login.php`); await admin.fill("#user_login", user); await admin.fill("#user_pass", pass); await admin.click("#wp-submit");
  await admin.goto(`${SHOP}/wp-admin/admin.php?page=xac-wc`); await picture("admin-defaults", admin);
  const before = await (await fetch(`${SHOP}/.well-known/agent-client/client.json`)).json();
  assert.deepEqual(Object.keys(before).filter(k => k.startsWith("agent_")), ["agent_actions_mcp_url"]); assert.equal(before.agent_events_url, undefined); assert.equal(before.agent_playbook_url, undefined); step("all drafts off at first: the shop is a site of v0.1");
  await press("Check my shop", admin); await see("Your shop answers as it should.", admin); step("Check my shop");
  await admin.check('input[name="proofs"][value="required"]'); await admin.check('input[name="sign"][value="promise"]');
  for (const name of ["receipts", "notices", "bell", "playbook[inform]", "playbook[ask]", "playbook[offer]"]) await admin.check(`input[name="${name}"]`);
  await press("Save Changes", admin); await see("Saved.", admin); await see("0.1 and 0.2", admin); await picture("admin-on", admin);
  const meta = await (await fetch(`${SHOP}/.well-known/agent-client/client.json`)).json();
  assert.deepEqual(meta.agent_execution_receipts, ["execution-1"]); assert.deepEqual(meta.agent_message_proofs, ["message-1"]); assert.equal(meta.agent_approval_proof, "required"); assert.equal(meta.agent_events_url, "https://shop.test/agent/events");
  const playbook = await (await fetch(`${SHOP}${new URL(meta.agent_playbook_url).pathname}`)).json(); assert.deepEqual(playbook.moves.map(m => m.move), ["inform", "ask", "propose"]); step("drafts turned on from the admin screen");
  if (STOP_AT === "admin") process.exit(0);

  // --- the customer ---
  page = await (await chrome.newContext()).newPage();
  const cdp = await page.context().newCDPSession(page); await cdp.send("WebAuthn.enable");
  await cdp.send("WebAuthn.addVirtualAuthenticator", { options: { protocol: "ctap2", transport: "internal", hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true } });
  await page.goto(`${dev.browserOrigin}/account/setup`); await page.locator("input:visible").first().fill(dev.code); await press("Create a passkey"); await page.waitForURL(/\/account$/);
  await page.goto(`${SHOP}/my-account/`); await page.fill("#username", "ana"); await page.fill("#password", "anapass"); await page.locator('button[name="login"]').click();
  await page.goto(`${SHOP}/my-account/connect-agent/`);
  assert.equal(await page.locator("connect-agent").getByRole("button").first().innerText(), "Connect Agent");
  await press("Connect Agent"); await page.getByLabel("Your agent’s address").fill("@you@provider.test"); await press("Continue");
  await see("Connect this site to your agent?"); await picture("consent"); await press("Connect with passkey"); await see("Make the passkey"); await picture("site-passkey"); await press("Make the passkey");
  await see("@you@provider.test"); await picture("connected");
  assert.equal(await php(`${me} echo $h["value"]["version"], "|", empty($h["value"]["approvalKey"]) ? "no key" : "key", "|", empty($h["value"]["ref"]) ? "no ref" : "ref", "|", implode(" ", $h["value"]["scopes"]);`), "0.2|key|ref|openid agent:inbox agent:act");
  step("connected under 0.2, with a passkey for this shop");

  // --- news: nothing reaches the customer until they turn that kind on at their provider [0007, 3] ---
  const news = async status => { await php(`wc_get_order(${order})->update_status("${status}");`); await wp("action-scheduler", "run", "--hooks=xac_wc_send"); };
  await news("processing");
  // With the switch off the provider keeps it in the inbox without a notice: that part is the provider's. The shop sent it as a move.
  const first = (await until("the first news", async () => { const l = await dev.provider.messages.list(OWNER); return l.length ? l : null; }))[0];
  await page.goto(`${dev.browserOrigin}/connections/messages/${first.id}`); await see("The site marked this as news about something of yours."); step("news goes out as a move of the playbook");
  await page.goto(`${dev.browserOrigin}/connections/`); await page.getByRole("link", { name: "What this site may start" }).click(); await picture("playbook");
  for (const box of await page.locator('input[name="m"]').all()) await box.check();
  await page.locator("button.main").first().click(); await picture("playbook-review"); await press("Turn on with passkey"); await page.waitForLoadState("networkidle"); await picture("playbook-on");
  await news("on-hold");
  const message = await until("the news at the provider", async () => (await dev.provider.messages.list(OWNER)).find(m => m.id !== first.id));
  assert.match(await dev.provider.messages.untrustedText(OWNER, message.id), new RegExp(`Order ${order} at Tienda Prueba is now: On hold`)); step("news arrives as a move the customer turned on");

  // --- a signed message [0011]: the provider checked the signature of the shop, or it would have turned the message down ---
  const signed = await (await page.request.get(`${dev.browserOrigin}/connections/messages/${message.id}/proof`)).json();
  assert.match(signed.proof, /^[\w-]+\.[\w-]+\.[\w-]+$/); assert.equal(signed.message.parts[0].text.includes(`Order ${order} at Tienda Prueba`), true); step("the provider holds the message with the signature of the shop");

  // --- the bell [0009]: the reply reaches the shop when the provider rings, not at the next look ---
  await page.goto(`${dev.browserOrigin}/connections/messages/${message.id}`); await picture("provider-message");
  await page.locator("textarea").first().fill("Please leave it with the neighbour."); await press("Review reply"); await page.getByRole("button", { name: /Send/ }).first().click();
  const rung = Date.now(), notes = () => php(`echo implode("|", wp_list_pluck(wc_get_order_notes(["order_id" => ${order}]), "content"));`);
  // Without the ring the shop would first ask 30 seconds after sending, and nobody is looking at a page here.
  await until("the reply in the shop", async () => /Reply from the customer’s agent: Please leave it with the neighbour\./.test(await notes()), 12_000);
  assert.ok(Date.now() - rung < 12_000);
  await page.goto(`${SHOP}/my-account/connect-agent/`); await see("Please leave it with the neighbour."); await picture("reply"); step("the reply arrives on the ring, and is noted on the order");
  if (STOP_AT === "bell") process.exit(0);

  // --- an action: the shop itself checks the passkey signature [0001], and gives a receipt [0004] ---
  const ask = async (tool, args) => {
    for (let i = 0; i < 20; i++) { await page.goto(`${dev.browserOrigin}/ask?by=hand`); if (await page.locator('select[name="tool"]').count()) break; await page.waitForTimeout(500); }
    const value = await page.locator('select[name="tool"] option', { hasText: tool }).first().getAttribute("value");
    await page.selectOption('select[name="tool"]', value); await page.fill('textarea[name="instruction"]', `Please ${tool}`); await page.fill('textarea[name="args"]', JSON.stringify(args));
  };
  const act = async (tool, args) => {
    await ask(tool, args); await press("Prepare"); await see("Approve with passkey"); await press("Approve with passkey");
    await page.waitForLoadState("networkidle"); await page.waitForTimeout(1500); await page.reload(); await picture(`result-${tool}`); return text();
  };
  const said = await act("add_order_note", { order_id: order, note: "Ring twice" });
  assert.match(said, /Same action and values as you approved\./); assert.match(said, /The shop now has your note/); assert.match(await notes(), /Ring twice/);
  const [receipt] = await dev.provider.actions.receipts(OWNER); assert.equal(receipt.receipt, "valid"); assert.equal(receipt.says, "done");
  assert.equal(await php(`${me} echo empty($h["value"]["approvalKey"]) ? "no" : "yes";`), "yes"); step("action ran with the passkey signature checked by the shop, and a valid receipt");
  if (STOP_AT === "act") process.exit(0);

  // --- a question [0007]: the shop owner asks from the order screen; the customer lends a phone number with their passkey ---
  const orderAction = async value => {
    await admin.goto(`${SHOP}/wp-admin/admin.php?page=wc-orders&action=edit&id=${order}`);
    if (!await admin.locator('select[name="wc_order_action"]').count()) await admin.goto(`${SHOP}/wp-admin/post.php?post=${order}&action=edit`);
    await admin.selectOption('select[name="wc_order_action"]', value); await admin.locator("button.wc-reload").click(); await admin.waitForLoadState("load");
  };
  await orderAction("xac_wc_ask_phone"); await picture("order-asked", admin);
  assert.match(await notes(), /sent to the customer’s agent/);
  await page.goto(`${dev.browserOrigin}/connections/`); await picture("provider-home");
  await page.getByRole("link", { name: "From shop.test" }).first().click(); await see("A phone number for the courier"); await picture("ask");
  await page.locator('input[type="tel"], input[name="value"]').first().fill("+34600123456"); await press("Review"); await picture("ask-review"); await press("Lend it with passkey"); await page.waitForLoadState("networkidle");
  await until("the lent phone in the shop", async () => /The customer lent what you asked for/.test(await notes()), 12_000);
  assert.equal(await php(`${me} $l = $k->lent->of($u); echo count($l), "|", $l[0]["name"], "|", $l[0]["value"], "|", $l[0]["subject"];`), `1|tel|+34600123456|${order}`);
  await admin.reload(); await see("+34600123456", admin); await picture("order-phone", admin); step("the customer lent a phone number for one order, and the order screen shows it");
  if (STOP_AT === "ask") process.exit(0);

  // --- a proposal [0007]: the order is delayed; the customer picks one of the two actions and approves it ---
  await orderAction("xac_wc_offer_delay"); await picture("order-offered", admin);
  assert.match(await notes(), /sent to the customer’s agent/);
  await page.goto(`${dev.browserOrigin}/connections/`); await picture("provider-home-2");
  await page.getByText("Proposed by the site").first().locator("xpath=..").getByRole("link").first().click(); await see("Approve option 1 with passkey"); await picture("proposal");
  await press("Approve option 1 with passkey"); await page.waitForLoadState("networkidle");
  await until("the customer's choice in the shop", async () => /The customer wants to KEEP this order/.test(await notes()), 12_000);
  assert.doesNotMatch(await notes(), /asks to cancel|cancellation/i);
  assert.equal((await dev.provider.actions.receipts(OWNER)).filter(r => r.receipt === "valid" && r.says === "done").length, 2); await page.reload(); await picture("proposal-done");
  step("the customer chose to keep a delayed order: the action ran with their signature, and the other option did not");
  if (STOP_AT === "offer") process.exit(0);

  // --- the customer ends the connection at the provider [0003]: the shop confirms with a signed answer, and keeps nothing ---
  await page.goto(`${dev.browserOrigin}/connections/`); await press("End connection");
  const ended = await until("the answer of the shop", async () => (await dev.provider.connections.ended(OWNER)).find(e => !["telling", "not_told"].includes(e.state)), 15_000);
  assert.match(ended.say, /The site says that it stopped/); assert.equal(ended.actions.length, 2);
  assert.equal(await php(`${me} echo $h ? "connected" : "gone", "|", count($k->lent->of($u));`), "gone|0");
  await page.goto(`${dev.browserOrigin}/connections/`); await picture("ended"); await see("Had already run");
  await admin.reload(); assert.equal(await admin.getByText("+34600123456").count(), 0); step("ended at the provider: the shop answered, and the lent phone number is gone");
  console.log("E2E 0.2: passed");
} finally {
  if (problems.length) console.log(problems.join("\n"));
  await chrome.close(); await dev.close();
}
