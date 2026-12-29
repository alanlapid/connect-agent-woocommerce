// Attacks on the 0.2 drafts, from outside, against a real shop with every draft on and a real connection of 0.2:
// forged, replayed and flooding events at the one address for events [0009, 0003], a provider that answers a look with
// hostile text, with ever new replies, or slowly, and the settings screen without its nonce. The provider here holds its
// own signing key, so it can also play a provider that turned against the shop: a customer can be their own provider.
// Needs the same as e2e-02.mjs.   XAC=... WP=... WPCLI=... PLAYWRIGHT=... [PHP=php] node test/security-02.mjs
import assert from "node:assert/strict";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
import { createHmac, generateKeyPairSync, randomUUID } from "node:crypto";
import { startProvider, passkeyPage, ISSUER } from "./provider.mjs";
const { XAC, WP, WPCLI, PLAYWRIGHT, PHP = "php", ADMIN = "admin:adminpass" } = process.env, SHOP = "http://localhost:8080", CLIENT = "https://shop.test/.well-known/agent-client/client.json";
const { chromium } = await import(PLAYWRIGHT ?? "playwright"), { signJwt, b64 } = await import(`${XAC}/conformance/lib/jwt.mjs`);
const wp = async (...a) => (await promisify(execFile)(PHP, ["-d", "memory_limit=512M", WPCLI, "--allow-root", `--path=${WP}`, ...a])).stdout.trim();
const php = code => wp("eval", code);
const step = s => console.log("ok", s), sleep = ms => new Promise(r => setTimeout(r, ms));
const until = async (what, test, ms = 15_000) => { for (const t = Date.now(); ;) { const v = await test(); if (v) return v; assert.ok(Date.now() - t < ms, `waited too long for ${what}`); await sleep(250); } };
const me = '$u = (string) get_user_by("login", "ana")->ID; $k = Xac\\Wp\\Plugin::kit(); $h = $k->connections->ofAccount($u);';

// What the provider answers to GetTask while `evil.task` is set: fn(id) => task, after `evil.delay` ms. `evil.now` and `evil.most` count the looks under way.
const evil = { task: null, delay: 0, now: 0, most: 0, looks: 0, path: null, seen: new Set() };
const wrap = inner => (req, res) => {
  if (!evil.task || req.method !== "POST" || new URL(req.url, "http://x").pathname !== evil.path) return inner(req, res);
  let body = ""; req.on("data", c => { body += c; }).on("end", async () => {
    const m = JSON.parse(body); if (m.method !== "GetTask") return void res.writeHead(500).end();
    evil.looks++; evil.seen.add(m.params.id); evil.most = Math.max(evil.most, ++evil.now); await sleep(evil.delay); evil.now--;
    res.writeHead(200, { "content-type": "application/json" }).end(JSON.stringify({ jsonrpc: "2.0", id: m.id, result: evil.task(m.params.id) }));
  });
};
const dev = await startProvider({ XAC, wrap, experimental: { approvalProofs: true, receipts: true, revocationNotices: true, playbook: true, bell: true, messageProofs: true } });
const chrome = await chromium.launch();
let page;
try {
  await php('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}xac_records"); delete_metadata("user", 0, "_xac_wc_messages", "", true); delete_metadata("user", 0, "_xac_wc_notice", "", true); as_unschedule_all_actions("xac_wc_send");'
    + 'update_option("xac_wc_settings", ["actions" => Xac\\Wp\\ShopActions::ALL, "statuses" => ["on-hold", "processing", "completed"], "notes" => true, "providers" => [], "proofs" => "required", "receipts" => true, "notices" => true, "bell" => true, "sign" => "sign", "playbook" => ["inform" => true, "ask" => true, "offer" => true]]);');
  const order = await php('$o = wc_create_order(["customer_id" => get_user_by("login", "ana")->ID]); $o->save(); echo $o->get_id();');
  const settings = () => php('echo json_encode(get_option("xac_wc_settings"));'), notes = async () => JSON.parse(await php(`echo json_encode(wp_list_pluck(wc_get_order_notes(["order_id" => ${order}]), "content"));`));

  // --- the settings screen: only with its nonce, only for who manages the shop ---
  const admin = await (await chrome.newContext()).newPage(), [user, pass] = ADMIN.split(":"), before = await settings();
  await admin.goto(`${SHOP}/wp-login.php`); await admin.fill("#user_login", user); await admin.fill("#user_pass", pass); await admin.click("#wp-submit");
  for (const action of ["xac_wc_save", "xac_wc_check"]) assert.equal((await admin.request.post(`${SHOP}/wp-admin/admin-post.php`, { form: { action, bell: "", proofs: "" } })).status(), 403);
  assert.equal((await admin.request.post(`${SHOP}/wp-admin/admin-post.php`, { form: { action: "xac_wc_save", _wpnonce: "0123456789" } })).status(), 403);
  ({ page } = await passkeyPage(chrome));
  const see = text => page.getByText(text).first().waitFor({ timeout: 15_000 }), press = name => page.getByRole("button", { name, exact: true }).first().click();
  await page.goto(`${SHOP}/my-account/`); await page.fill("#username", "ana"); await page.fill("#password", "anapass"); await page.locator('button[name="login"]').click(); await page.waitForLoadState("networkidle");
  await page.goto(`${SHOP}/wp-admin/admin.php?page=xac-wc`); const nonce = await admin.goto(`${SHOP}/wp-admin/admin.php?page=xac-wc`).then(() => admin.locator('form:has(input[value="xac_wc_save"]) input[name="_wpnonce"]').inputValue());
  assert.notEqual((await page.request.post(`${SHOP}/wp-admin/admin-post.php`, { form: { action: "xac_wc_save", _wpnonce: nonce } })).status(), 200); // a customer, with the nonce of the admin
  assert.equal(await settings(), before); step("settings: refused without the nonce, and to a customer; nothing changed");

  // --- a real connection of 0.2 ---
  await page.goto(`${dev.browserOrigin}/account/setup`); await page.locator("input:visible").first().fill(dev.code); await press("Create a passkey"); await page.waitForURL(/\/account$/);
  await page.goto(`${SHOP}/my-account/connect-agent/`); await press("Connect Agent"); await page.getByLabel("Your agent’s address").fill("@you@provider.test"); await press("Continue");
  await see("Connect this site to your agent?"); await press("Connect with passkey"); await see("Make the passkey"); await press("Make the passkey"); await see("@you@provider.test");
  const c = JSON.parse(await php(`${me} echo json_encode(["sub" => $h["value"]["sub"], "ref" => $h["value"]["ref"], "inbox" => $h["value"]["inbox"], "grant" => $h["value"]["grant"], "version" => $h["value"]["version"]]);`));
  assert.equal(c.version, "0.2"); evil.path = new URL(c.inbox).pathname;
  const tasks = [];
  for (const status of ["processing", "on-hold", "completed"]) { await php(`wc_get_order(${order})->update_status("${status}");`); await wp("action-scheduler", "run", "--hooks=xac_wc_send"); }
  for (const m of JSON.parse(await php('echo json_encode(get_user_meta(get_user_by("login", "ana")->ID, "_xac_wc_messages", true));'))) tasks.push(m.id);
  assert.equal(tasks.length, 3); step("connected under 0.2; three messages about one order are out");

  // --- events ---
  const kid = dev.privateJwk.kid, TASK = "urn:agent-handle:event:task-updated", END = "urn:agent-handle:event:connection-revoked", t = () => Math.floor(Date.now() / 1000);
  const set = (events, claims = {}, header = {}, key = dev.privateJwk) => signJwt({ typ: "secevent+jwt", alg: "ES256", kid, ...header }, { iss: ISSUER, sub: c.sub, aud: CLIENT, iat: t(), jti: randomUUID(), events, ...claims }, key);
  const post = (token, type = "application/secevent+jwt") => fetch(`${SHOP}/agent/events`, { method: "POST", headers: { "content-type": type }, body: token });
  let minute = 0, used = 0; // the shop takes 60 events of a connection in a minute: the tests before the one about that stay below
  const ring = async (task, ...more) => { const now = Math.floor(Date.now() / 60_000); if (now !== minute) { minute = now; used = 0; } if (++used > 50) { await sleep(60_000 - Date.now() % 60_000 + 500); minute = Math.floor(Date.now() / 60_000); used = 1; } return post(set({ [TASK]: { task } }, ...more)); };
  const stranger = { ...generateKeyPairSync("ec", { namedCurve: "P-256" }).privateKey.export({ format: "jwk" }), kid };
  const good = set({ [TASK]: { task: tasks[0] } }), [h64, c64] = good.split(".");
  const none = `${b64({ typ: "secevent+jwt", alg: "none", kid })}.${c64}.`, hs = `${b64({ typ: "secevent+jwt", alg: "HS256", kid })}.${c64}`;
  const jwks = await (await fetch(`${dev.browserOrigin}/.well-known/jwks.json`).catch(() => null))?.text().catch(() => "") ?? "";
  const forged = {
    "signed by a stranger's key under the provider's kid": set({ [TASK]: { task: tasks[0] } }, {}, {}, stranger),
    "alg none": none, "HS256 with the public key as the secret": `${hs}.${createHmac("sha256", jwks || kid).update(hs).digest("base64url")}`,
    "the signature of another token": `${set({ [TASK]: { task: tasks[1] } }).split(".").slice(0, 2).join(".")}.${good.split(".")[2]}`,
    "for another site": set({ [TASK]: { task: tasks[0] } }, { aud: "https://other.test/.well-known/agent-client/client.json" }),
    "a call token's type": set({ [TASK]: { task: tasks[0] } }, {}, { typ: "agent-call+jwt" }), "no type": set({ [TASK]: { task: tasks[0] } }, {}, { typ: undefined }),
    "issued 5 minutes ago": set({ [TASK]: { task: tasks[0] } }, { iat: t() - 300 }), "issued in 5 minutes": set({ [TASK]: { task: tasks[0] } }, { iat: t() + 300 }),
    "another person's sub": set({ [TASK]: { task: tasks[0] } }, { sub: "somebody-else" }), "another issuer": set({ [TASK]: { task: tasks[0] } }, { iss: "https://evil.test" }),
    "an unknown kid": set({ [TASK]: { task: tasks[0] } }, {}, { kid: "nobody" }), "a crit header": set({ [TASK]: { task: tasks[0] } }, {}, { crit: ["x"], x: 1 }),
    "two events": set({ [TASK]: { task: tasks[0] }, [END]: { connection: c.ref, revocation_id: "r1", approvals: [] } }),
    "the end of the connection, by a stranger": set({ [END]: { connection: c.ref, revocation_id: "r1", approvals: [] } }, {}, {}, stranger),
    "the end of a connection with another name": set({ [END]: { connection: "not-this-one", revocation_id: "r1", approvals: [] } }),
    "not a token": "hello", "empty": "", "larger than the limit": `${h64}.${"A".repeat(20_000)}.x`,
  };
  const answers = new Set();
  for (const [what, token] of Object.entries(forged)) { const r = await post(token); assert.equal(r.status, 400, what); answers.add(`${r.headers.get("content-type")} ${await r.text()}`); }
  assert.equal((await post(good, "application/jwt")).status, 400); assert.equal((await post(good, "text/plain")).status, 400);
  assert.equal(answers.size, 1, "every refusal reads the same"); assert.equal(evil.looks, 0);
  assert.equal(JSON.parse(await php(`${me} echo json_encode($h["value"]["grant"] ?? null);`)), c.grant); assert.deepEqual(await notes().then(n => n.filter(x => /Reply/.test(x))), []);
  step(`${Object.keys(forged).length + 2} forged events: each refused with the same answer, nothing looked up, the connection stands`);

  // --- a look answered with hostile text: it reaches the order as text ---
  const hostile = '<script>alert(1)</script><img src=x onerror=alert(2)><a href="javascript:alert(3)">x</a>\u202Egnp.exe" onmouseover="alert(4)';
  evil.task = id => ({ id, status: { state: "TASK_STATE_WORKING" }, artifacts: [{ artifactId: "a1", parts: [{ text: hostile }], metadata: { agent_ai_generated: "<b>yes</b>" } }] });
  const first = await ring(tasks[0]); assert.equal(first.status, 202);
  await until("the hostile reply on the order", async () => (await notes()).some(n => /Reply from the customer/.test(n)));
  const noted = (await notes()).find(n => /Reply from the customer/.test(n));
  assert.ok(!/<script|<img|<a /i.test(noted) && noted.includes("&lt;script&gt;") && noted.includes("\\u{202e}"), noted);
  const alerts = []; for (const p of [admin, page]) p.on("dialog", d => { alerts.push(d.message()); d.dismiss(); });
  await admin.goto(`${SHOP}/wp-admin/admin.php?page=wc-orders&action=edit&id=${order}`); if (!await admin.locator("#woocommerce-order-notes").count()) await admin.goto(`${SHOP}/wp-admin/post.php?post=${order}&action=edit`);
  await admin.locator("#woocommerce-order-notes").getByText("<script>alert(1)</script>").first().waitFor();
  assert.equal(await admin.locator("#woocommerce-order-notes ul.order_notes").locator("script, img, a[href^=javascript], [onmouseover], [onerror]").count(), 0);
  await page.goto(`${SHOP}/my-account/connect-agent/`); await see("<script>alert(1)</script>"); assert.equal(await page.locator("blockquote").locator("script, img, a, [onmouseover]").count(), 0);
  await page.goto(`${SHOP}/my-account/view-order/${order}/`); await sleep(500); assert.deepEqual(alerts, []); step("a hostile reply shows as text on the order screen and in My account: no element, no script");

  // --- the same token again ---
  const once = set({ [TASK]: { task: tasks[0] } }); assert.equal((await post(once)).status, 202); used++; assert.equal((await post(once)).status, 400); assert.equal((await post(once)).status, 400); step("a ring is taken once: the same token again is refused");

  // --- a provider that has ever new replies: the order is not buried in notes ---
  let turn = 0; evil.task = id => ({ id, status: { state: "TASK_STATE_WORKING" }, artifacts: Array.from({ length: 50 }, (_, i) => ({ artifactId: `f${i}`, parts: [{ text: `flood ${turn} ${i} ${"x".repeat(1900)}` }] })) });
  for (turn = 1; turn <= 8; turn++) { assert.equal((await ring(tasks[1])).status, 202); await sleep(2100); }
  await sleep(3000); const flood = (await notes()).filter(n => /flood/.test(n)).length;
  assert.ok(flood <= 10, `${flood} notes on one order from one message, after 8 rings with 50 new replies each`); step(`ever new replies to one message: ${flood} notes on the order, and no more`);

  // --- a provider that answers a look slowly, and rings many times: it holds few of the shop's workers ---
  evil.task = id => ({ id, status: { state: "TASK_STATE_WORKING" }, artifacts: [] }); evil.delay = 6000; evil.most = 0; evil.looks = 0; evil.seen.clear();
  const burst = []; for (let i = 0; i < 18; i++) burst.push(ring(tasks[i % 3]).then(r => r.status).catch(() => 0));
  await sleep(1500); const began = Date.now(), alive = await fetch(`${SHOP}/.well-known/agent-client/client.json`, { signal: AbortSignal.timeout(8000) }).then(r => r.status).catch(() => 0), took = Date.now() - began;
  await Promise.all(burst); await until("the looks to end", async () => evil.now === 0, 60_000); evil.delay = 0;
  assert.ok(evil.most <= 2, `${evil.most} looks at once for one connection`); assert.deepEqual([...evil.seen].sort(), [...tasks].sort(), "each message that was rung about was looked at"); assert.equal(alive, 200); assert.ok(took < 3000, `the shop took ${took} ms to answer meanwhile`);
  step(`18 rings at once, each look 6 s slow: at most ${evil.most} looks at a time, ${evil.looks} in all, and the shop answered others in ${took} ms`);

  // --- more events in a minute than the shop takes ---
  await sleep(60_000 - Date.now() % 60_000 + 300); const codes = [];
  for (let i = 0; i < 70; i++) { const r = await post(set({ [TASK]: { task: `unknown-${i}` } })); codes.push(r.status); if (r.status === 503) assert.ok(Number(r.headers.get("retry-after")) > 0); }
  assert.equal(codes.filter(x => x === 202).length, 60); assert.equal(codes.filter(x => x === 503).length, 10); assert.deepEqual(codes.slice(0, 60), Array(60).fill(202));
  step("70 rings in one minute: 60 taken, the rest told to come later");

  evil.task = null; await page.goto(`${SHOP}/my-account/connect-agent/`); await press("Disconnect"); await page.locator("connect-agent").waitFor();
  console.log("SECURITY 0.2: passed");
} catch (e) { if (page) console.log(page.url(), (await page.locator("body").innerText().catch(() => "")).slice(0, 600)); throw e; }
finally { evil.task = null; await chrome.close(); await dev.close(); }
