// What the shop starts [proposal 0007] and the doorbell [0009], beyond the straight path of e2e-02.mjs: on a real
// WordPress + WooCommerce, against the provider starter kit, in Chromium with a virtual passkey. Three runs:
//   bell off   a reply and a lent phone number reach the shop without a ring, by its own looks; a question asked twice;
//              "none of these"; a proposal sent twice, and taken back
//   bell on    "do not give it" and no ring; the other option of the proposal (cancel); a kind the customer turned off;
//              the customer disconnects at the shop
//   0.1        a provider without the drafts: the shop offers neither button, and sends nothing if one is forced
// Needs the same as test/e2e-02.mjs. ONLY=off|on|0.1 runs one of them. Takes about 4 minutes.
//   XAC=/path/to/xagentconnect WP=/path/to/wordpress WPCLI=/path/to/wp-cli.phar node test/e2e-moves.mjs [folder for pictures]
import assert from "node:assert/strict";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
const { XAC, WP, WPCLI, PLAYWRIGHT, ADMIN = "admin:adminpass", ONLY, PHP = "php" } = process.env, shots = process.argv[2], SHOP = "http://localhost:8080", OWNER = "owner";
const { chromium } = await import(PLAYWRIGHT ?? "playwright"), { startDev } = await import(`${XAC}/provider-kit/dev/server.mjs`);
const wp = async (...a) => (await promisify(execFile)(PHP, [WPCLI, "--allow-root", `--path=${WP}`, ...a])).stdout.trim();
const php = code => wp("eval", code);
const sleep = ms => new Promise(r => setTimeout(r, ms));
const until = async (what, test, ms = 10_000, every = 250) => { for (const t = Date.now(); ;) { const v = await test(); if (v) return v; assert.ok(Date.now() - t < ms, `waited too long for ${what}`); await sleep(every); } };
const me = '$u = (string) get_user_by("login", "ana")->ID; $k = Xac\\Wp\\Plugin::kit(); $h = $k->connections->ofAccount($u);';
const ALL = { approvalProofs: true, receipts: true, revocationNotices: true, playbook: true, bell: true, messageProofs: true };
let n = 0;

async function run(name, { bell, experimental = ALL }, body) {
  const problems = [], step = s => console.log(`ok [${name}]`, s);
  const dev = await startDev({ port: 4000, shopPort: 8080, onError: (e, w) => problems.push(`provider ${w}: ${e.message}`), experimental });
  const chrome = await chromium.launch();
  try {
    await php('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}xac_records"); delete_metadata("user", 0, "_xac_wc_messages", "", true); delete_metadata("user", 0, "_xac_wc_notice", "", true); delete_option("xac_wc_settings"); as_unschedule_all_actions("", [], "connect-agent");');
    const newOrder = () => php('$o = wc_create_order(["customer_id" => get_user_by("login", "ana")->ID]); $p = new WC_Product_Simple(); $p->set_name("Blue mug"); $p->set_regular_price("12"); $p->save(); $o->add_product($p, 1); $o->calculate_totals(); $o->save(); echo $o->get_id();');
    const picture = async (what, p) => { if (shots) await p.screenshot({ path: `${shots}/${String(++n).padStart(2, "0")}-${name.replace(/\W/g, "")}-${what}.png`, fullPage: true, timeout: 10_000 }).catch(() => console.log("no picture of", what)); };
    const see = (text, p) => p.getByText(text).first().waitFor({ timeout: 15_000 });
    const press = (label, p) => p.getByRole("button", { name: label, exact: true }).first().click();

    // --- the shop owner turns the drafts on, the bell as this run says ---
    const admin = await (await chrome.newContext()).newPage(), [user, pass] = ADMIN.split(":");
    await admin.goto(`${SHOP}/wp-login.php`); await admin.fill("#user_login", user); await admin.fill("#user_pass", pass); await admin.click("#wp-submit");
    await admin.goto(`${SHOP}/wp-admin/admin.php?page=xac-wc`);
    await admin.check('input[name="proofs"][value="required"]'); await admin.check('input[name="sign"][value="sign"]');
    for (const box of ["receipts", "notices", ...(bell ? ["bell"] : []), "playbook[inform]", "playbook[ask]", "playbook[offer]"]) await admin.check(`input[name="${box}"]`);
    await press("Save Changes", admin); await see("Saved.", admin);
    const meta = await (await fetch(`${SHOP}/.well-known/agent-client/client.json`)).json();
    assert.equal((meta.agent_events_accepted ?? []).includes("urn:agent-handle:event:task-updated"), bell); step(`drafts on from the admin screen, the bell ${bell ? "on" : "off"}`);

    // --- the customer connects ---
    const page = await (await chrome.newContext()).newPage(), cdp = await page.context().newCDPSession(page); await cdp.send("WebAuthn.enable");
    await cdp.send("WebAuthn.addVirtualAuthenticator", { options: { protocol: "ctap2", transport: "internal", hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true } });
    await page.goto(`${dev.browserOrigin}/account/setup`); await page.locator("input:visible").first().fill(dev.code); await press("Create a passkey", page); await page.waitForURL(/\/account$/);
    await page.goto(`${SHOP}/my-account/`); await page.fill("#username", "ana"); await page.fill("#password", "anapass"); await page.locator('button[name="login"]').click();
    await page.goto(`${SHOP}/my-account/connect-agent/`);
    await press("Connect Agent", page); await page.getByLabel("Your agent’s address").fill("@you@provider.test"); await press("Continue", page);
    await see("Connect this site to your agent?", page); await press("Connect with passkey", page);
    if (experimental.approvalProofs) { await see("Make the passkey", page); await press("Make the passkey", page); }
    await see("@you@provider.test", page);

    const t = {
      dev, page, admin, step, picture, see, press, newOrder,
      notes: order => php(`echo implode("|", wp_list_pluck(wc_get_order_notes(["order_id" => ${order}]), "content"));`),
      /** Events that the shop took at its one address: each ring it accepted is one. */
      rings: async () => Number(await php('global $wpdb; $n = 0; foreach ($wpdb->get_col("SELECT value FROM {$wpdb->prefix}xac_records WHERE kind = \'rings\'") as $v) { $n += Xac\\Wp\\DbStore::open($v)["n"] ?? 0; } echo $n;')),
      lent: () => php(`${me} echo implode(",", array_map(fn ($x) => $x["name"] . "=" . $x["value"] . "@" . $x["subject"], $k->lent->of($u)));`),
      /** The background work of the shop, as WordPress runs it between page views. */
      work: (...hooks) => wp("action-scheduler", "run", `--hooks=${hooks.join(",")}`),
      news: async (order, status) => { await php(`wc_get_order(${order})->update_status("${status}");`); await wp("action-scheduler", "run", "--hooks=xac_wc_send"); },
      switches: async on => {
        await page.goto(`${dev.browserOrigin}/connections/`); await page.getByRole("link", { name: "What this site may start" }).click();
        if (on) { for (const box of await page.locator('input[name="m"]').all()) await box.check(); await page.locator("button.main").first().click(); await press("Turn on with passkey", page); await page.waitForLoadState("networkidle"); }
        else { await picture("switches", page); await page.getByRole("button", { name: "Turn everything off", exact: true }).click(); await page.waitForLoadState("networkidle"); }
      },
      orderAction: async (order, value) => {
        await admin.goto(`${SHOP}/wp-admin/admin.php?page=wc-orders&action=edit&id=${order}`);
        if (!await admin.locator('select[name="wc_order_action"]').count()) await admin.goto(`${SHOP}/wp-admin/post.php?post=${order}&action=edit`);
        await admin.selectOption('select[name="wc_order_action"]', value); await admin.locator("button.wc-reload").click(); await admin.waitForLoadState("load");
      },
      orderScreen: async order => { await admin.goto(`${SHOP}/wp-admin/admin.php?page=wc-orders&action=edit&id=${order}`); return admin.locator("body").innerText(); },
      /** The question that waits at the provider, opened; or null. */
      question: async () => { const a = (await dev.provider.asks.list(OWNER)).find(x => x.status === "pending"); if (a) await page.goto(`${dev.browserOrigin}/connections/asks/${a.id}`); return a ?? null; },
      /** The looks that the shop has planned and not yet made: [customer, hash of the message's id, end, wait]. */
      looks: async () => JSON.parse(await php('echo json_encode(array_values(array_map(fn ($a) => $a->get_args(), as_get_scheduled_actions(["hook" => "xac_wc_look", "status" => "pending", "per_page" => 50]))));')),
      /** One look, made now, as the scheduler would. Says what it threw, or "quiet". */
      look: ([u, key, end, wait], before = "") => php(`${before} try { Xac\\Wp\\Notifications::look(${u}, "${key}", ${end}, ${wait}); echo "quiet"; } catch (Throwable $e) { echo $e->getMessage(); }`),
      /** The proposals of the site that wait at the provider. */
      proposals: async () => (await dev.provider.actions.list(OWNER)).filter(p => p.from === "site" && p.status === "pending"),
    };
    await body(t);
    assert.deepEqual(problems, []);
  } finally {
    if (problems.length) console.log(problems.join("\n"));
    await chrome.close(); await dev.close();
  }
}

const want = name => !ONLY || ONLY === name;

if (want("off")) await run("bell off", { bell: false }, async t => {
  const { dev, page, admin, step, picture, see, press } = t, a = await t.newOrder(), b = await t.newOrder();
  assert.equal(await php(`${me} echo $h["value"]["version"];`), "0.2");
  await t.switches(true);

  // --- a reply, without a ring: the customer sees it in My account at the shop's next look, as under v0.1 ---
  await t.news(a, "on-hold");
  const [message] = await until("the news at the provider", async () => { const l = await dev.provider.messages.list(OWNER); return l.length ? l : null; });
  await page.goto(`${dev.browserOrigin}/connections/messages/${message.id}`);
  await page.locator("textarea").first().fill("Please leave it with the neighbour."); await press("Review reply", page); await page.getByRole("button", { name: /Send/ }).first().click(); await page.waitForLoadState("networkidle");
  await sleep(4000); assert.equal(await t.rings(), 0); assert.doesNotMatch(await t.notes(a), /neighbour/);
  await until("the reply in My account", async () => { await page.goto(`${SHOP}/my-account/connect-agent/`); return (await page.locator("body").innerText()).includes("Please leave it with the neighbour."); }, 45_000, 5000);
  assert.equal(await t.rings(), 0); step("a reply reaches the shop without a ring, at its own next look");

  // --- a question, without a ring: the phone number reaches the order by the shop's own looks ---
  await t.orderAction(a, "xac_wc_ask_phone"); assert.match(await t.notes(a), /sent to the customer’s agent/);
  const asked = await until("the question at the provider", t.question);
  // Asked a second time about the same order: a newer revision, and only that one waits [0007, 6].
  await t.orderAction(a, "xac_wc_ask_phone");
  const again = await until("the newer question", async () => { const q = await t.question(); return q && q.id !== asked.id ? q : null; });
  assert.deepEqual((await dev.provider.asks.list(OWNER)).map(x => x.status).sort(), ["cancelled", "pending"]); assert.equal((await dev.provider.asks.get(OWNER, again.id)).status, "pending");
  await see("A phone number for the courier", page); step("asked twice about one order: the newer question replaces the one before");
  await page.locator('input[type="tel"], input[name="value"]').first().fill("+34600123456"); await press("Review", page); await press("Lend it with passkey", page); await page.waitForLoadState("networkidle");
  // Nobody opens a page of the shop here: only its background work runs.
  await until("the lent phone in the shop", async () => { await t.work("xac_wc_look").catch(() => {}); return /The customer lent what you asked for/.test(await t.notes(a)); }, 90_000, 5000);
  assert.equal(await t.lent(), `tel=+34600123456@${a}`); assert.equal(await t.rings(), 0);
  assert.match(await t.orderScreen(a), /\+34600123456/); await picture("order-phone", admin); step("a lent phone number reaches the order without a ring, by the shop's own looks");

  // --- the looks end with the answer. Only the question that was replaced is still looked for ---
  const given = await php(`${me} foreach (get_user_meta((int) $u, "_xac_wc_messages", true) as $m) { if (!empty($m["given"])) { echo hash("sha256", $m["id"]); } }`);
  const [left, ...more] = await t.looks(); assert.deepEqual(more, []); assert.match(left[1], /^[0-9a-f]{64}$/); assert.notEqual(left[1], given); assert.match(given, /^[0-9a-f]{64}$/);
  step("answered: no look is planned for that question any more");
  // Something of the shop's own fails during a look: the looks go on, later, and the failure is not swallowed.
  const broken = 'add_filter("update_user_metadata", function ($c, $o, $k) { if ($k === "_xac_wc_messages") { throw new RuntimeException("the database is away"); } return $c; }, 10, 3);';
  assert.equal(await t.look(left, broken), "the database is away");
  const next = [left[0], left[1], left[2], Math.min(left[3] * 2, 3600)];
  assert.deepEqual((await t.looks()).sort((x, y) => x[3] - y[3]), [left, next]); step("a look that fails in the shop plans the next one, after twice as long");
  // A name of any length and with any bytes, as a provider may give a message: the scheduler gets its hash, and a look for a message that is not there plans nothing.
  await php(`Xac\\Wp\\Notifications::watch(${left[0]}, str_repeat("\\xff", 9000), time() + 3600);`);
  const odd = (await t.looks()).find(l => l[1] !== left[1]); assert.match(odd[1], /^[0-9a-f]{64}$/);
  assert.equal(await t.look(odd), "quiet"); assert.equal((await t.looks()).length, 3);
  await php(`as_unschedule_action("xac_wc_look", json_decode('${JSON.stringify(odd)}', true), "connect-agent"); as_unschedule_action("xac_wc_look", json_decode('${JSON.stringify(next)}', true), "connect-agent");`);
  assert.deepEqual(await t.looks(), [left]); step("a message id of 9,000 odd bytes: planned by its hash, and a look for a message the shop does not have plans nothing");

  // --- a proposal, and the customer chooses none: the shop is told nothing ---
  await t.orderAction(a, "xac_wc_offer_delay");
  const [first] = await until("the proposal at the provider", async () => { const l = await t.proposals(); return l.length ? l : null; });
  await page.goto(`${dev.browserOrigin}/connections/proposals/${first.id}`); await see("Approve option 1 with passkey", page); await see("Approve option 2 with passkey", page); await picture("proposal", page);
  const before = await t.notes(a); await press("None of these", page); await page.waitForLoadState("networkidle"); await sleep(4000);
  assert.equal(await t.notes(a), before); assert.deepEqual(await t.proposals(), []); step("none of the options: nothing reaches the shop");

  // --- proposed twice with the same choice: the provider keeps the one that waits, and the shop can take it back ---
  await t.orderAction(b, "xac_wc_offer_delay");
  const [one] = await until("the proposal", async () => { const l = await t.proposals(); return l.length ? l : null; });
  await t.orderAction(b, "xac_wc_offer_delay"); await sleep(2000);
  assert.deepEqual((await t.proposals()).map(p => p.id), [one.id]); step("the same proposal sent twice: one waits at the provider");
  await php(`${me} $k->inbox->withdraw($u, "delay-${b}");`);
  await until("the proposal to be gone", async () => (await t.proposals()).length === 0);
  assert.equal((await dev.provider.actions.get(OWNER, one.id)).status, "cancelled");
  await page.goto(`${dev.browserOrigin}/connections/proposals/${one.id}`); await picture("withdrawn", page);
  assert.doesNotMatch(await t.notes(b), /KEEP|CANCEL/); step("taken back by the shop (from code: the order screen has no button for it)");
});

if (want("on")) await run("bell on", { bell: true }, async t => {
  const { dev, page, admin, step, picture, see, press } = t, a = await t.newOrder(), b = await t.newOrder();
  await t.switches(true);

  // --- the other option: the customer asks to cancel. The shop notes it and decides itself ---
  await t.orderAction(a, "xac_wc_offer_delay");
  const [offer] = await until("the proposal at the provider", async () => { const l = await t.proposals(); return l.length ? l : null; });
  await page.goto(`${dev.browserOrigin}/connections/proposals/${offer.id}`); await press("Approve option 2 with passkey", page); await page.waitForLoadState("networkidle");
  await until("the customer's choice in the shop", async () => /The customer asks to CANCEL this order/.test(await t.notes(a)), 12_000);
  assert.doesNotMatch(await t.notes(a), /KEEP/); assert.notEqual(await php(`echo wc_get_order(${a})->get_status();`), "cancelled");
  const receipts = await dev.provider.actions.receipts(OWNER); assert.equal(receipts.filter(r => r.receipt === "valid" && r.says === "done").length, 1);
  await picture("order-cancel-asked", admin); step("the customer chose to cancel: the shop has the request, signed, and the order is not cancelled by it");

  // --- a question declined: no ring, and the shop is told nothing ---
  await t.orderAction(a, "xac_wc_ask_phone");
  assert.ok(await until("the question at the provider", t.question)); await picture("ask", page);
  const rings = await t.rings(), before = await t.notes(a);
  await press("Do not give it", page); await page.waitForLoadState("networkidle"); await sleep(5000);
  assert.equal(await t.rings(), rings); assert.equal(await t.notes(a), before); assert.equal(await t.lent(), ""); step("declined: no ring, no note, nothing kept");
  // Asked again, for another order: the provider keeps the "no" for 90 days, and the shop cannot tell.
  await t.orderAction(b, "xac_wc_ask_phone"); assert.match(await t.notes(b), /sent to the customer’s agent/); await sleep(1500);
  assert.equal(await t.question(), null); step("asked again after a no: sent, and the provider does not show it");

  // --- a question answered, with the ring: the phone number is on the order at once (as e2e-02), and a ring for nothing new tells nobody ---
  // (the straight path is in e2e-02.mjs)

  // --- the customer turns everything off at the provider: the shop sends as before, and nothing is prepared ---
  await t.switches(false);
  await t.orderAction(b, "xac_wc_offer_delay"); assert.match(await t.notes(b), /sent to the customer’s agent/); await sleep(1500);
  assert.deepEqual(await t.proposals(), []); step("a kind the customer turned off: sent, nothing prepared, and the shop is told the same");

  // --- the customer disconnects at the shop ---
  const planned = await t.looks(); assert.ok(planned.length);
  await page.goto(`${SHOP}/my-account/connect-agent/`); await press("Disconnect", page); await page.waitForLoadState("networkidle");
  assert.equal(await php(`${me} echo $h ? "connected" : "gone";`), "gone");
  await until("the end at the provider", async () => (await dev.provider.connections.list(OWNER)).length === 0);
  const screen = await t.orderScreen(a); assert.match(screen, /This customer has no agent connected\./);
  assert.equal(await admin.locator('select[name="wc_order_action"] option[value^="xac_wc_"]').count(), 0); step("disconnected at the shop: the provider knows, and the order screen offers nothing");
  // The looks that were planned for its questions: each plans no other.
  const still = await t.looks();
  for (const l of planned) assert.equal(await t.look(l), "quiet");
  assert.deepEqual(await t.looks(), still);
  assert.equal(await php(`${me} echo json_encode(get_user_meta((int) $u, "_xac_wc_messages", true));`), '""'); step("after the disconnection a look that was planned plans no other, and what was said to the agent is gone");
});

if (want("0.1")) await run("0.1", { bell: true, experimental: {} }, async t => {
  const { admin, step, picture } = t, a = await t.newOrder();
  assert.equal(await php(`${me} echo $h["value"]["version"] ?? "0.1";`), "0.1");
  const screen = await t.orderScreen(a); await picture("order", admin);
  assert.equal(await admin.locator('select[name="wc_order_action"] option[value^="xac_wc_"]').count(), 0);
  assert.match(screen, /This customer would have to connect their agent again\./); step("a connection of 0.1: the order screen offers no question and no proposal");
  // The button forced, as a stale page would send it: nothing goes out.
  const sent = await php(`${me} wp_set_current_user(get_user_by("login", "admin")->ID); Xac\\Wp\\Orders::ask(wc_get_order(${a})); Xac\\Wp\\Orders::offer(wc_get_order(${a})); $l = get_user_meta((int) $u, "_xac_wc_messages", true); echo is_array($l) ? count($l) : 0;`);
  assert.equal(sent, "0"); assert.match(await t.notes(a), /nothing was sent/); assert.deepEqual(await t.dev.provider.messages.list(OWNER), []); step("forced: nothing is sent on a connection of 0.1");
});
await php('delete_option("xac_wc_settings");'); // the shop as it is when installed
console.log("E2E moves: passed");
