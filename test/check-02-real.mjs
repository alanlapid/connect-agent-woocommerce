// The conformance checker (xac-check) against the plugin with the drafts for v0.2 on, and nothing written by hand into
// the shop: a real connection of 0.2 to the provider starter kit, where the customer makes a passkey for this shop and
// the shop records its public half from the ID token, as it does for anybody [0001, 5]. The checker then signs calls
// with the provider's own signing key, the one the shop pinned, and approvals with that passkey: only a virtual passkey
// device hands out its private half (test/provider.mjs). check-02.mjs is the older run, on a connection of 0.1.
// Needs the same as e2e-02.mjs.   XAC=... WP=... WPCLI=... PLAYWRIGHT=... ORDER=<an order of ana> [PROOFS=required|requested] [REPORT=file] node test/check-02-real.mjs
import assert from "node:assert/strict";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
import { mkdtempSync, rmSync, writeFileSync, readFileSync } from "node:fs";
import { startProvider, passkeyPage, ISSUER } from "./provider.mjs";
const { XAC, WP, WPCLI, PLAYWRIGHT, ORDER, PHP = "php", PROOFS = "required", REPORT } = process.env, SHOP = "http://localhost:8080", SITE = "https://shop.test";
const { chromium } = await import(PLAYWRIGHT ?? "playwright");
const php = async code => (await promisify(execFile)(PHP, ["-d", "memory_limit=512M", WPCLI, "--allow-root", `--path=${WP}`, "eval", code])).stdout.trim();
const dir = mkdtempSync("/tmp/xac-check-"), saved = `${dir}/conn.json`, report = REPORT ?? `${dir}/report.json`;
const dev = await startProvider({ XAC, experimental: { approvalProofs: true, receipts: true, revocationNotices: true, playbook: true, bell: true, messageProofs: true } });
const chrome = await chromium.launch();
try {
  const was = await php('echo base64_encode(serialize(get_option("xac_wc_settings")));');
  await php(`global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}xac_records"); update_option("xac_wc_settings", ["actions" => Xac\\Wp\\ShopActions::ALL, "statuses" => ["processing"], "notes" => true, "providers" => [], "proofs" => "${PROOFS === "requested" ? "requested" : "required"}", "receipts" => true, "notices" => true, "bell" => true, "sign" => "promise", "playbook" => ["inform" => true, "ask" => true, "offer" => true]]);`);
  const { page, keyOf } = await passkeyPage(chrome), press = name => page.getByRole("button", { name, exact: true }).first().click(), see = text => page.getByText(text).first().waitFor({ timeout: 15_000 });
  await page.goto(`${dev.browserOrigin}/account/setup`); await page.locator("input:visible").first().fill(dev.code); await press("Create a passkey"); await page.waitForURL(/\/account$/);
  await page.goto(`${SHOP}/my-account/`); await page.fill("#username", "ana"); await page.fill("#password", "anapass"); await page.locator('button[name="login"]').click(); await page.waitForLoadState("networkidle");
  await page.goto(`${SHOP}/my-account/connect-agent/`); await press("Connect Agent"); await page.getByLabel("Your agent’s address").fill("@you@provider.test"); await press("Continue");
  await see("Connect this site to your agent?"); await press("Connect with passkey"); await see("Make the passkey"); await press("Make the passkey"); await see("@you@provider.test");
  // What the shop itself recorded. Nothing is written to it.
  const c = JSON.parse(await php('$h = Xac\\Wp\\Plugin::kit()->connections->ofAccount((string) get_user_by("login", "ana")->ID)["value"]; echo json_encode(["sub" => $h["sub"], "version" => $h["version"], "scopes" => $h["scopes"], "key" => $h["approvalKey"] ?? null, "pinned" => array_column($h["pinned"], "kid")]);'));
  assert.equal(c.version, "0.2"); assert.ok(c.scopes.includes("agent:act")); assert.ok(c.pinned.includes(dev.privateJwk.kid), "the shop pinned the key that the checker signs with");
  const privateJwk = await keyOf(c.key?.credential_id); assert.ok(privateJwk, "the passkey that the shop recorded is on the test device");
  assert.equal(privateJwk.x, c.key.jwk.x); assert.equal(privateJwk.y, c.key.jwk.y);
  console.log(`A connection of ${c.version}; the shop recorded the passkey ${c.key.credential_id.slice(0, 12)}… for ${c.key.origin} from the ID token.`);
  writeFileSync(saved, JSON.stringify({ iss: ISSUER, sub: c.sub, privateJwk: dev.privateJwk, approvalKey: { credential_id: c.key.credential_id, rp_id: c.key.rp_id, origin: c.key.origin, privateJwk } }), { mode: 0o600 });
  // Not spawnSync: the provider lives in this process, and the shop asks it for its keys while the checker runs.
  const r = await promisify(execFile)(process.execPath, ["conformance/xac-check.mjs", "site", `${SITE}/.well-known/agent-client/client.json`, "--map", `${SITE}=${SHOP}`, "--connection", saved, "--call", "order_status", "--args", JSON.stringify({ order_id: ORDER }), "--report", report], { cwd: XAC, encoding: "utf8" }).catch(e => e);
  console.log(r.stdout, r.stderr, "exit", r.code ?? 0);
  const { counts, verdict } = JSON.parse(readFileSync(report, "utf8")); console.log("CHECK 0.2, real connection:", verdict, JSON.stringify(counts));
  await page.goto(`${SHOP}/my-account/connect-agent/`); await press("Disconnect"); await page.locator("connect-agent").waitFor();
  await php(`$was = unserialize(base64_decode("${was}")); $was === false ? delete_option("xac_wc_settings") : update_option("xac_wc_settings", $was);`);
  process.exitCode = verdict === "pass" ? 0 : 1;
} finally { await chrome.close(); await dev.close(); rmSync(dir, { recursive: true }); }
